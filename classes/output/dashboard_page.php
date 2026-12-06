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

namespace tool_tutor_follow\output;

use moodle_url;
use renderable;
use renderer_base;
use templatable;
use tool_tutor_follow\local\dashboard;

/**
 * Landing dashboard of the teachers follow-up tool: indicators, charts, tables and export.
 *
 * The indicators are formatted here, in the viewer's language, and rendered by the template, so they
 * can be read even without JavaScript. Charts and interactive tables are drawn by the
 * tool_tutor_follow/dashboard module from the JSON embedded in the page.
 *
 * @package     tool_tutor_follow
 * @copyright   2026 Jhon Rangel <jrangelardila@gmail.com>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dashboard_page implements renderable, templatable {

    /** @var dashboard */
    private dashboard $dashboard;

    /** @var int */
    private int $categoryid;

    /**
     * @param dashboard $dashboard
     * @param int $categoryid
     */
    public function __construct(dashboard $dashboard, int $categoryid) {
        $this->dashboard = $dashboard;
        $this->categoryid = $categoryid;
    }

    /**
     * @param int|float|null $value
     * @param int $decimals
     * @return string
     */
    public static function number($value, int $decimals = 0): string {
        if ($value === null) {
            return '—';
        }
        return number_format((float)$value, $decimals, get_string('decsep', 'langconfig'),
            get_string('thousandssep', 'langconfig'));
    }

    /**
     * @param float|null $rate Fraction between 0 and 1.
     * @return string
     */
    public static function percent(?float $rate): string {
        return $rate === null ? '—' : self::number($rate * 100, 1) . ' %';
    }

    /**
     * Status of an indicator: good, warning or critical (or none when there is no data).
     *
     * @param float|null $value
     * @param float $good Threshold for good.
     * @param float $warning Threshold for warning.
     * @param bool $higherisbetter
     * @return string
     */
    public static function status(?float $value, float $good, float $warning, bool $higherisbetter): string {
        if ($value === null) {
            return 'none';
        }
        if ($higherisbetter) {
            return $value >= $good ? 'good' : ($value >= $warning ? 'warning' : 'critical');
        }
        return $value <= $good ? 'good' : ($value <= $warning ? 'warning' : 'critical');
    }

    /**
     * Indicator tiles.
     *
     * @param array $s Summary.
     * @return array
     */
    private function tiles(array $s): array {
        $str = fn($id, $a = null) => get_string('dash_' . $id, 'tool_tutor_follow', $a);
        $evaluable = $s['graded'] + $s['pending'];
        $tiles = [
            [
                'key' => 'teachers',
                'label' => $str('kpi_teachers'),
                'value' => self::number($s['teachers']),
                'hint' => $str('hint_teachers', ['courses' => self::number($s['courses']),
                    'students' => self::number($s['students'])]),
                'icon' => 'fa-chalkboard-user',
                'status' => 'none',
            ],
            [
                'key' => 'pending',
                'label' => $str('kpi_pending'),
                'value' => self::number($s['pending']),
                'hint' => $str('hint_pending', ['evaluable' => self::number($evaluable),
                    'rate' => self::percent(dashboard::rate($s['pending'], $evaluable))]),
                'icon' => 'fa-hourglass-half',
                'status' => self::status(dashboard::rate($s['pending'], $evaluable), 0.10, 0.25, false),
            ],
            [
                'key' => 'gradingrate',
                'label' => $str('kpi_gradingrate'),
                'value' => self::percent($s['gradingrate']),
                'hint' => $str('hint_gradingrate', self::number($s['graded'])),
                'icon' => 'fa-clipboard-check',
                'status' => self::status($s['gradingrate'], 0.90, 0.75, true),
            ],
            [
                'key' => 'turnaround',
                'label' => $str('kpi_turnaround'),
                'value' => $s['mediandays'] === null ? '—' : $str('days', self::number($s['mediandays'], 1)),
                'hint' => $str('hint_turnaround', ['week' => self::percent($s['withinweek']),
                    'measured' => self::number($s['measuredgrades'])]),
                'icon' => 'fa-stopwatch',
                'status' => self::status($s['mediandays'], 3, 7, false),
            ],
            [
                'key' => 'feedback',
                'label' => $str('kpi_feedback'),
                'value' => self::percent($s['feedbackrate']),
                'hint' => $str('hint_feedback', self::number($s['withoutfeedback'])),
                'icon' => 'fa-comments',
                'status' => self::status($s['feedbackrate'], 0.90, 0.75, true),
            ],
            [
                'key' => 'inactive',
                'label' => $str('kpi_inactive'),
                'value' => self::number($s['inactive']),
                'hint' => $str('hint_inactive', ['days' => $s['inactivitydays'],
                    'rate' => self::percent(dashboard::rate($s['inactive'], $s['teachers']))]),
                'icon' => 'fa-user-clock',
                'status' => self::status(dashboard::rate($s['inactive'], $s['teachers']), 0, 0.2, false),
            ],
        ];
        foreach ($tiles as &$tile) {
            $tile['statuslabel'] = $tile['status'] === 'none' ? '' : $str('status_' . $tile['status']);
            $tile['statusicon'] = ['good' => 'fa-circle-check', 'warning' => 'fa-circle-exclamation',
                'critical' => 'fa-triangle-exclamation', 'none' => ''][$tile['status']];
        }
        return $tiles;
    }

    /**
     * Export links.
     *
     * @return array
     */
    private function exports(): array {
        $formats = [];
        foreach (\core_plugin_manager::instance()->get_plugins_of_type('dataformat') as $plugin) {
            if ($plugin->is_enabled()) {
                $formats[$plugin->name] = $plugin->displayname;
            }
        }
        $base = new moodle_url('/admin/tool/tutor_follow/dashboard_export.php', array_filter([
            'sesskey' => sesskey(),
            'categoryid' => $this->categoryid ?: null,
        ]));
        $datasets = [];
        foreach (\tool_tutor_follow\local\dashboard_exporter::DATASETS as $dataset) {
            $datasets[] = [
                'key' => $dataset,
                'label' => get_string('dash_dataset_' . $dataset, 'tool_tutor_follow'),
                'description' => get_string('dash_dataset_' . $dataset . '_desc', 'tool_tutor_follow'),
            ];
        }
        $formatlist = [];
        foreach ($formats as $name => $label) {
            $formatlist[] = ['key' => $name, 'label' => $label, 'selected' => $name === 'excel'];
        }
        $workbooks = [];
        foreach (\tool_tutor_follow\local\dashboard_exporter::MULTISHEET as $format) {
            if (isset($formats[$format])) {
                $workbooks[] = [
                    'url' => (new moodle_url($base, ['dataset' => 'workbook', 'format' => $format]))->out(false),
                    'label' => get_string('dash_export_workbook', 'tool_tutor_follow', $formats[$format]),
                ];
            }
        }
        return [
            'action' => $base->out_omit_querystring(),
            'params' => array_map(fn($k, $v) => ['name' => $k, 'value' => $v],
                array_keys($base->params()), array_values($base->params())),
            'datasets' => $datasets,
            'formats' => $formatlist,
            'workbooks' => $workbooks,
            'hasworkbooks' => !empty($workbooks),
        ];
    }

    /**
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $categories = [];
        foreach (dashboard::configured_categories() as $id => $name) {
            $categories[] = ['id' => $id, 'name' => $name, 'selected' => $id === $this->categoryid];
        }
        $empty = !$this->dashboard->has_data() || $this->dashboard->summary()['teachers'] === 0;
        $summary = $empty ? null : $this->dashboard->summary();
        $lastrun = tool_tutor_follow_get_lastime_execution_task('\tool_tutor_follow\task\data_user_tutor');

        return [
            'uniqid' => \html_writer::random_id('tfd'),
            'lastrun' => get_string('dash_lastrun', 'tool_tutor_follow', $lastrun),
            'categories' => $categories,
            'hascategories' => !empty($categories),
            'action' => (new moodle_url('/admin/tool/tutor_follow/index.php'))->out(false),
            'reseturl' => (new moodle_url('/admin/tool/tutor_follow/index.php', ['i' => 0]))->out(false),
            'empty' => $empty,
            'nodata' => !$this->dashboard->has_data(),
            'tiles' => $empty ? [] : $this->tiles($summary),
            'export' => $this->exports(),
            'json' => $empty ? '{}' : json_encode($this->payload($summary), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS
                | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE),
            'inactivitydays' => dashboard::inactivity_days(),
        ];
    }

    /**
     * Data for the charts and tables of the JavaScript module.
     *
     * @param array $summary
     * @return array
     */
    private function payload(array $summary): array {
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $dateformat = get_string('strftimedatefullshort', 'langconfig');
        $teachers = $this->dashboard->teacher_rows();
        foreach ($teachers as &$row) {
            $row['url'] = (new moodle_url('/admin/tool/tutor_follow/details.php', ['userid' => $row['id']]))->out(false);
            $row['profileurl'] = (new moodle_url('/user/profile.php', ['id' => $row['id']]))->out(false);
            // The badge shows the date only to keep the table compact; the tooltip keeps the time.
            $row['lastaccess_label'] = $row['lastaccess'] ? userdate($row['lastaccess'], $dateformat) :
                get_string('never');
            $row['lastaccess_title'] = $row['lastaccess'] ? userdate($row['lastaccess'], $format) :
                get_string('never');
            unset($row['email'], $row['idnumber']);
        }
        unset($row);
        $courses = $this->dashboard->course_rows();
        foreach ($courses as &$row) {
            $row['url'] = (new moodle_url('/admin/tool/tutor_follow/details.php', ['courseid' => $row['id']]))->out(false);
            $row['courseurl'] = (new moodle_url('/course/view.php', ['id' => $row['id']]))->out(false);
            $row['updated_label'] = $row['updated'] ? userdate($row['updated'], $format) : '';
        }
        unset($row);
        return [
            'summary' => $summary,
            'teachers' => $teachers,
            'courses' => $courses,
            'turnaround' => ['bounds' => dashboard::TURNAROUND_BUCKETS, 'counts' => $this->dashboard->turnaround_histogram()],
            'access' => ['bounds' => dashboard::ACCESS_BUCKETS] + $this->dashboard->access_histogram(),
            'grades' => ['bounds' => dashboard::GRADE_BUCKETS] + $this->dashboard->grade_distribution(),
            'strings' => self::js_strings(),
            'decsep' => get_string('decsep', 'langconfig'),
            'thousandssep' => get_string('thousandssep', 'langconfig'),
        ];
    }

    /**
     * Strings used by the JavaScript module.
     *
     * @return array
     */
    private static function js_strings(): array {
        $keys = ['graded', 'pending', 'withfeedback', 'withoutfeedback', 'teachers', 'teacher', 'course', 'category',
            'courses', 'students', 'activities', 'submissions', 'gradedbyteacher', 'gradingrate', 'mediandays',
            'lastaccess', 'updated', 'search', 'noresults', 'showing', 'perpage', 'prev', 'next', 'open_details',
            'open_profile', 'open_course', 'show_table', 'show_chart', 'download_png', 'days', 'day_range',
            'day_upto', 'day_over', 'never_accessed', 'grade_range', 'grades_count', 'of_total', 'nodata',
            'summary_pending', 'summary_turnaround', 'summary_access', 'summary_grades', 'status_good',
            'status_warning', 'status_critical', 'inactive_badge', 'active_badge', 'col_range', 'col_count',
            'col_share', 'feedback_title', 'teachers_in_bucket', 'grades_in_bucket', 'pending_in_courses',
            'feedback_in_courses', 'course_one', 'student_one', 'students_count'];
        $strings = [];
        foreach ($keys as $key) {
            $strings[$key] = get_string('dash_' . $key, 'tool_tutor_follow');
        }
        return $strings;
    }
}
