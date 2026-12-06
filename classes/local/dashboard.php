<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace tool_tutor_follow\local;

use tool_tutor_follow\task\data_user_tutor;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/admin/tool/tutor_follow/lib.php');

/**
 * Metrics for the landing dashboard of the teachers follow-up tool.
 *
 * Everything is computed from the data the plugin already gathers: the teachers JSON written by the
 * data_user_tutor scheduled task and the per-course summaries written by the execute_data_course adhoc
 * task. Course totals are always added up per course (a course shared by several teachers counts once),
 * while each teacher row adds up the courses of that teacher. The teachers' last access is read live from
 * the user table, so it is current even if the scheduled task has not run for a while.
 *
 * @package     tool_tutor_follow
 * @copyright   2026 Jhon Rangel <jrangelardila@gmail.com>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dashboard {

    /** Upper bounds, in days, of the grading turnaround buckets (the last bucket is open). */
    public const TURNAROUND_BUCKETS = [1, 3, 7, 14];

    /** Upper bounds, in days, of the teachers' last access buckets (the last bucket is open). */
    public const ACCESS_BUCKETS = [1, 3, 7, 14, 30];

    /** Lower bounds of the grade distribution buckets, as a percentage of the maximum grade. */
    public const GRADE_BUCKETS = [0, 20, 40, 60, 80];

    /** Maximum values per IN clause. */
    private const CHUNK = 1000;

    /** @var int Category filter (0 = every configured category). */
    private int $categoryid;

    /** @var int Reference time. */
    private int $now;

    /** @var array Teachers keyed by id, each with its course ids. */
    private array $teachers = [];

    /** @var array Courses keyed by id, each with its teacher ids. */
    private array $courses = [];

    /** @var array Decoded course summaries keyed by course id. */
    private array $summaries = [];

    /** @var array Live user records (lastaccess) keyed by id. */
    private array $live = [];

    /** @var array|null Every graded item of the courses in scope, computed once. */
    private ?array $grades = null;

    /** @var bool Whether the teachers JSON exists. */
    private bool $hasdata = false;

    /**
     * @param int $categoryid 0 for every configured category.
     * @param int|null $now Reference time (for tests).
     */
    public function __construct(int $categoryid = 0, ?int $now = null) {
        $this->categoryid = max(0, $categoryid);
        $this->now = $now ?? time();
        $this->load();
    }

    /**
     * Categories configured in the plugin, with their full path.
     *
     * @return array id => name
     */
    public static function configured_categories(): array {
        $ids = array_map('intval', (array)json_decode((string)get_config('tool_tutor_follow', 'categories'), true));
        $names = \core_course_category::make_categories_list();
        $out = [];
        foreach ($ids as $id) {
            if (isset($names[$id])) {
                $out[$id] = html_entity_decode($names[$id], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        \core_collator::asort($out);
        return $out;
    }

    /**
     * Days without access after which a teacher is flagged (plugin setting days_limit).
     *
     * @return int
     */
    public static function inactivity_days(): int {
        $days = (int)get_config('tool_tutor_follow', 'days_limit');
        return $days > 0 ? $days : 8;
    }

    /**
     * Loads the teachers JSON, the course summaries and the live last access.
     */
    private function load(): void {
        global $DB;

        $raw = tool_tutor_follow_get_data('json_user_data', 'data_user');
        $data = $raw ? json_decode($raw, true) : null;
        if (!is_array($data) || empty($data['users'])) {
            return;
        }
        $this->hasdata = true;

        foreach ($data['users'] as $user) {
            $courseids = [];
            foreach ($user['cursos'] ?? [] as $course) {
                $courseid = (int)($course['id'] ?? 0);
                if (!$courseid || ($this->categoryid && (int)($course['category'] ?? 0) !== $this->categoryid)) {
                    continue;
                }
                $courseids[] = $courseid;
                if (!isset($this->courses[$courseid])) {
                    $this->courses[$courseid] = [
                        'id' => $courseid,
                        'fullname' => (string)($course['fullname'] ?? ''),
                        'shortname' => (string)($course['shortname'] ?? ''),
                        'category' => (int)($course['category'] ?? 0),
                        'students' => (int)($course['students'] ?? 0),
                        'teachers' => [],
                    ];
                }
                $this->courses[$courseid]['teachers'][] = (int)$user['id'];
            }
            if (!$courseids) {
                continue;
            }
            $this->teachers[(int)$user['id']] = [
                'id' => (int)$user['id'],
                'firstname' => (string)($user['firstname'] ?? ''),
                'lastname' => (string)($user['lastname'] ?? ''),
                'email' => (string)($user['email'] ?? ''),
                'idnumber' => (string)($user['idnumber'] ?? ''),
                'picture' => (string)($user['picture'] ?? ''),
                'courses' => array_values(array_unique($courseids)),
            ];
        }

        $courseids = array_keys($this->courses);
        $type = $DB->sql_compare_text('type');
        foreach (array_chunk($courseids, self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $params['type'] = (string)data_user_tutor::DATA_TYPE['COURSE'];
            // Newest first: if a course had more than one row, the most recent one wins.
            $rs = $DB->get_recordset_select('tool_tutor_follow',
                "instance_id {$insql} AND {$type} = " . $DB->sql_compare_text(':type'), $params, 'id DESC', 'id, instance_id, datajson');
            foreach ($rs as $row) {
                $courseid = (int)$row->instance_id;
                if (isset($this->summaries[$courseid])) {
                    continue;
                }
                $summary = json_decode((string)base64_decode((string)$row->datajson), true);
                if (is_array($summary)) {
                    $this->summaries[$courseid] = $summary;
                }
            }
            $rs->close();
        }

        foreach (array_chunk(array_keys($this->teachers), self::CHUNK) as $chunk) {
            $this->live += $DB->get_records_list('user', 'id', $chunk, '', 'id, lastaccess, deleted, suspended');
        }
    }

    /**
     * @return bool Whether the scheduled task has produced the teachers JSON.
     */
    public function has_data(): bool {
        return $this->hasdata;
    }

    /**
     * Course totals of a course summary (0 when the course has no summary yet).
     *
     * @param int $courseid
     * @return array
     */
    private function course_totals(int $courseid): array {
        $c = $this->summaries[$courseid]['course'] ?? [];
        $withoutfeedback = 0;
        foreach (['forums', 'assigns'] as $kind) {
            foreach ($this->summaries[$courseid][$kind] ?? [] as $module) {
                $withoutfeedback += (int)($module['count_without_feedback'] ?? 0);
            }
        }
        return [
            'hassummary' => isset($this->summaries[$courseid]),
            'students' => isset($c['students']) ? (int)$c['students'] : (int)($this->courses[$courseid]['students'] ?? 0),
            'assigns' => (int)($c['total_assign'] ?? 0),
            'forums' => (int)($c['total_forum'] ?? 0),
            'submissions' => (int)($c['total_assignments'] ?? 0),
            'posts' => (int)($c['total_posts'] ?? 0),
            'graded' => (int)($c['total_grades'] ?? 0),
            'pending' => (int)($c['total_pending_grades'] ?? 0),
            'withoutfeedback' => $withoutfeedback,
            'updated' => (int)($this->summaries[$courseid]['timemodified'] ?? 0),
        ];
    }

    /**
     * Every graded item of the courses in scope, with its grader and turnaround.
     *
     * @return array List of {courseid, graderid, days (float|null)}.
     */
    private function graded_items(): array {
        if ($this->grades !== null) {
            return $this->grades;
        }
        $this->grades = [];
        foreach ($this->summaries as $courseid => $summary) {
            foreach (['forums' => 'time_created_forum', 'assigns' => 'time_created_assign'] as $kind => $createdfield) {
                foreach ($summary[$kind] ?? [] as $module) {
                    foreach ($module['grades_process'] ?? [] as $item) {
                        $created = (int)($item[$createdfield] ?? 0);
                        $graded = (int)($item['timemodified'] ?? 0);
                        $graderid = 0;
                        if (preg_match('/[?&]id=(\d+)/', (string)($item['usermodified_url'] ?? ''), $m)) {
                            $graderid = (int)$m[1];
                        }
                        $this->grades[] = [
                            'courseid' => (int)$courseid,
                            'graderid' => $graderid,
                            // Only when both dates exist and the grade is not older than the submission.
                            'days' => ($created > 0 && $graded >= $created) ? ($graded - $created) / DAYSECS : null,
                        ];
                    }
                }
            }
        }
        return $this->grades;
    }

    /**
     * Median of a list of numbers, or null if it is empty.
     *
     * @param float[] $values
     * @return float|null
     */
    public static function median(array $values): ?float {
        if (!$values) {
            return null;
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);
        return $n % 2 ? (float)$values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }

    /**
     * @param int|float $part
     * @param int|float $whole
     * @return float|null Fraction between 0 and 1, or null when there is no base.
     */
    public static function rate($part, $whole): ?float {
        return $whole > 0 ? round(min(1, max(0, $part / $whole)), 4) : null;
    }

    /**
     * Days since the last access, or null if the user never accessed.
     *
     * @param int $teacherid
     * @return float|null
     */
    private function days_since_access(int $teacherid): ?float {
        $lastaccess = (int)($this->live[$teacherid]->lastaccess ?? 0);
        return $lastaccess ? max(0, ($this->now - $lastaccess) / DAYSECS) : null;
    }

    /**
     * Headline indicators.
     *
     * @return array
     */
    public function summary(): array {
        $totals = array_fill_keys(['students', 'assigns', 'forums', 'submissions', 'posts', 'graded', 'pending',
            'withoutfeedback'], 0);
        $withsummary = 0;
        $updated = [];
        foreach (array_keys($this->courses) as $courseid) {
            $t = $this->course_totals($courseid);
            foreach ($totals as $key => $value) {
                $totals[$key] = $value + $t[$key];
            }
            if ($t['hassummary']) {
                $withsummary++;
                $updated[] = $t['updated'];
            }
        }
        $days = array_values(array_filter(array_column($this->graded_items(), 'days'), fn($d) => $d !== null));
        $limit = self::inactivity_days();
        $inactive = 0;
        foreach (array_keys($this->teachers) as $teacherid) {
            $since = $this->days_since_access($teacherid);
            if ($since === null || $since > $limit) {
                $inactive++;
            }
        }
        $median = self::median($days);
        return $totals + [
            'teachers' => count($this->teachers),
            'courses' => count($this->courses),
            'courseswithsummary' => $withsummary,
            'gradingrate' => self::rate($totals['graded'], $totals['graded'] + $totals['pending']),
            'feedbackrate' => $totals['graded'] ? self::rate($totals['graded'] - min($totals['withoutfeedback'], $totals['graded']),
                $totals['graded']) : null,
            'mediandays' => $median === null ? null : round($median, 2),
            'measuredgrades' => count($days),
            'withinweek' => self::rate(count(array_filter($days, fn($d) => $d <= 7)), count($days)),
            'inactive' => $inactive,
            'inactivitydays' => $limit,
            'oldestupdate' => $updated ? min($updated) : 0,
            'newestupdate' => $updated ? max($updated) : 0,
        ];
    }

    /**
     * One row per teacher, sorted by pending grades (highest first).
     *
     * @return array
     */
    public function teacher_rows(): array {
        $bygrader = [];
        foreach ($this->graded_items() as $item) {
            if (!$item['graderid'] || !isset($this->teachers[$item['graderid']])
                    || !in_array($item['courseid'], $this->teachers[$item['graderid']]['courses'], true)) {
                continue;
            }
            $bygrader[$item['graderid']]['count'] = ($bygrader[$item['graderid']]['count'] ?? 0) + 1;
            if ($item['days'] !== null) {
                $bygrader[$item['graderid']]['days'][] = $item['days'];
            }
        }
        $limit = self::inactivity_days();
        $rows = [];
        foreach ($this->teachers as $id => $teacher) {
            $sum = array_fill_keys(['students', 'submissions', 'posts', 'graded', 'pending', 'withoutfeedback'], 0);
            foreach ($teacher['courses'] as $courseid) {
                $t = $this->course_totals($courseid);
                foreach ($sum as $key => $value) {
                    $sum[$key] = $value + $t[$key];
                }
            }
            $since = $this->days_since_access($id);
            $median = self::median($bygrader[$id]['days'] ?? []);
            $rows[] = [
                'id' => $id,
                'name' => trim($teacher['firstname'] . ' ' . $teacher['lastname']),
                'email' => $teacher['email'],
                'idnumber' => $teacher['idnumber'],
                'picture' => $teacher['picture'],
                'courses' => count($teacher['courses']),
                'students' => $sum['students'],
                'submissions' => $sum['submissions'] + $sum['posts'],
                'gradedbyteacher' => (int)($bygrader[$id]['count'] ?? 0),
                'graded' => $sum['graded'],
                'pending' => $sum['pending'],
                'gradingrate' => self::rate($sum['graded'], $sum['graded'] + $sum['pending']),
                'withoutfeedback' => $sum['withoutfeedback'],
                'mediandays' => $median === null ? null : round($median, 2),
                'lastaccess' => (int)($this->live[$id]->lastaccess ?? 0),
                'dayssinceaccess' => $since === null ? null : round($since, 1),
                'inactive' => $since === null || $since > $limit,
            ];
        }
        usort($rows, fn($a, $b) => [$b['pending'], $a['name']] <=> [$a['pending'], $b['name']]);
        return $rows;
    }

    /**
     * One row per course, sorted by pending grades (highest first).
     *
     * @return array
     */
    public function course_rows(): array {
        $bycourse = [];
        foreach ($this->graded_items() as $item) {
            if ($item['days'] !== null) {
                $bycourse[$item['courseid']][] = $item['days'];
            }
        }
        $categories = self::category_names(array_unique(array_column($this->courses, 'category')));
        $rows = [];
        foreach ($this->courses as $id => $course) {
            $t = $this->course_totals($id);
            $teachers = [];
            foreach ($course['teachers'] as $teacherid) {
                if (isset($this->teachers[$teacherid])) {
                    $teachers[] = trim($this->teachers[$teacherid]['firstname'] . ' ' . $this->teachers[$teacherid]['lastname']);
                }
            }
            $median = self::median($bycourse[$id] ?? []);
            $rows[] = [
                'id' => $id,
                'fullname' => $course['fullname'],
                'shortname' => $course['shortname'],
                'category' => $categories[$course['category']] ?? '',
                'teachers' => implode(', ', array_unique($teachers)),
                'students' => $t['students'],
                'activities' => $t['assigns'] + $t['forums'],
                'submissions' => $t['submissions'] + $t['posts'],
                'graded' => $t['graded'],
                'pending' => $t['pending'],
                'gradingrate' => self::rate($t['graded'], $t['graded'] + $t['pending']),
                'withoutfeedback' => $t['withoutfeedback'],
                'mediandays' => $median === null ? null : round($median, 2),
                'hassummary' => $t['hassummary'],
                'updated' => $t['updated'],
            ];
        }
        usort($rows, fn($a, $b) => [$b['pending'], $a['fullname']] <=> [$a['pending'], $b['fullname']]);
        return $rows;
    }

    /**
     * Graded items by grading turnaround bucket.
     *
     * @return array List of counts, one per bucket (TURNAROUND_BUCKETS plus the open one).
     */
    public function turnaround_histogram(): array {
        $counts = array_fill(0, count(self::TURNAROUND_BUCKETS) + 1, 0);
        foreach ($this->graded_items() as $item) {
            if ($item['days'] === null) {
                continue;
            }
            $counts[self::bucket($item['days'], self::TURNAROUND_BUCKETS)]++;
        }
        return $counts;
    }

    /**
     * Teachers by days since their last access.
     *
     * @return array {buckets: counts per ACCESS_BUCKETS plus the open one, never: count}
     */
    public function access_histogram(): array {
        $counts = array_fill(0, count(self::ACCESS_BUCKETS) + 1, 0);
        $never = 0;
        foreach (array_keys($this->teachers) as $teacherid) {
            $since = $this->days_since_access($teacherid);
            if ($since === null) {
                $never++;
                continue;
            }
            $counts[self::bucket($since, self::ACCESS_BUCKETS)]++;
        }
        return ['buckets' => $counts, 'never' => $never];
    }

    /**
     * Index of the first bucket whose upper bound is >= value (the open bucket otherwise).
     *
     * @param float $value
     * @param array $bounds
     * @return int
     */
    private static function bucket(float $value, array $bounds): int {
        foreach ($bounds as $i => $bound) {
            if ($value <= $bound) {
                return $i;
            }
        }
        return count($bounds);
    }

    /**
     * Grade distribution as a percentage of the maximum grade.
     *
     * Only modules with a single, point based maximum are included: assignments graded out of a positive
     * number of points, and forums with exactly one active point based grading method. Scales and forums
     * graded both by ratings and as a whole are left out, because there is no single maximum to compare to.
     *
     * @return array {buckets: counts per GRADE_BUCKETS, included: grades counted, excluded: modules left out}
     */
    public function grade_distribution(): array {
        $counts = array_fill(0, count(self::GRADE_BUCKETS), 0);
        $included = 0;
        $excluded = 0;
        foreach ($this->summaries as $summary) {
            foreach (['assigns', 'forums'] as $kind) {
                foreach ($summary[$kind] ?? [] as $module) {
                    $max = $kind === 'assigns' ? self::assign_max($module) : self::forum_max($module);
                    if ($max === null) {
                        $excluded++;
                        continue;
                    }
                    foreach ($module['stadistics_grades'] ?? [] as $stat) {
                        $pct = (float)$stat['grade'] / $max * 100;
                        $index = 0;
                        foreach (self::GRADE_BUCKETS as $i => $lower) {
                            if ($pct >= $lower) {
                                $index = $i;
                            }
                        }
                        $counts[$index] += (int)$stat['count'];
                        $included += (int)$stat['count'];
                    }
                }
            }
        }
        return ['buckets' => $counts, 'included' => $included, 'excluded' => $excluded];
    }

    /**
     * @param array $assign
     * @return float|null Maximum points, or null for scales.
     */
    public static function assign_max(array $assign): ?float {
        $grade = (float)($assign['grade'] ?? 0);
        return $grade > 0 ? $grade : null;
    }

    /**
     * @param array $forum
     * @return float|null Maximum points when exactly one point based method is active, null otherwise.
     */
    public static function forum_max(array $forum): ?float {
        $methods = [];
        if ((int)($forum['assessed'] ?? 0) > 0) {
            $methods[] = (float)($forum['scale'] ?? 0);
        }
        if ((int)($forum['grade_forum'] ?? 0) !== 0) {
            $methods[] = (float)$forum['grade_forum'];
        }
        return (count($methods) === 1 && $methods[0] > 0) ? $methods[0] : null;
    }

    /**
     * @param int[] $ids
     * @return array id => category path
     */
    private static function category_names(array $ids): array {
        $names = \core_course_category::make_categories_list();
        $out = [];
        foreach ($ids as $id) {
            if (isset($names[$id])) {
                $out[$id] = html_entity_decode($names[$id], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return $out;
    }
}
