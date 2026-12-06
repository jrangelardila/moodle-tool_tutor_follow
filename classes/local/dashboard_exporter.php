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

use core\dataformat;

/**
 * Export of the landing dashboard with Moodle's data formats.
 *
 * Rates are exported as a numeric percentage (12.5 = 12.5 %) so spreadsheets can work with them, and dates
 * as YYYY-MM-DD HH:MM in the exporting user's timezone. The workbook puts every dataset in its own sheet,
 * in the formats that support several sheets.
 *
 * @package     tool_tutor_follow
 * @copyright   2026 Jhon Rangel <jrangelardila@gmail.com>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dashboard_exporter {

    /** Datasets, in the order of the workbook sheets. */
    public const DATASETS = ['summary', 'teachers', 'courses'];

    /** Formats that support several sheets. */
    public const MULTISHEET = ['excel', 'ods'];

    /** @var dashboard */
    private dashboard $dashboard;

    /**
     * @param dashboard $dashboard
     */
    public function __construct(dashboard $dashboard) {
        $this->dashboard = $dashboard;
    }

    /**
     * Enabled data formats.
     *
     * @return array name => label
     */
    public static function formats(): array {
        $formats = [];
        foreach (\core_plugin_manager::instance()->get_plugins_of_type('dataformat') as $plugin) {
            if ($plugin->is_enabled()) {
                $formats[$plugin->name] = $plugin->displayname;
            }
        }
        return $formats;
    }

    /**
     * Whether a dataset can be exported in a format.
     *
     * @param string $dataset
     * @param string $format
     * @return bool
     */
    public static function is_valid(string $dataset, string $format): bool {
        if (!array_key_exists($format, self::formats())) {
            return false;
        }
        if ($dataset === 'workbook') {
            return in_array($format, self::MULTISHEET, true);
        }
        return in_array($dataset, self::DATASETS, true);
    }

    /**
     * Sends a dataset to the browser.
     *
     * @param string $dataset
     * @param string $format
     */
    public function download(string $dataset, string $format): void {
        $writer = dataformat::get_format_instance($format);
        $writer->set_filename(clean_filename('tutor_follow_' . $dataset . '_' . userdate(time(), '%Y-%m-%d', 99, false)));
        \core_php_time_limit::raise();
        \core\session\manager::write_close();
        $writer->send_http_headers();
        $writer->start_output();
        $this->write_sheets($writer, $dataset);
        $writer->close_output();
    }

    /**
     * Writes a dataset to a file (used by the tests).
     *
     * @param string $dataset
     * @param string $format
     * @param string $filepath Path without extension.
     * @return string Full path of the written file.
     */
    public function write_to_file(string $dataset, string $format, string $filepath): string {
        $writer = dataformat::get_format_instance($format);
        $path = $filepath . $writer->get_extension();
        $writer->set_filepath($path);
        $writer->start_output_to_file();
        $this->write_sheets($writer, $dataset);
        $writer->close_output_to_file();
        return $path;
    }

    /**
     * @param \core\dataformat\base $writer
     * @param string $dataset
     */
    private function write_sheets(\core\dataformat\base $writer, string $dataset): void {
        foreach ($dataset === 'workbook' ? self::DATASETS : [$dataset] as $name) {
            [$columns, $rows] = $this->dataset($name);
            $html = $writer->supports_html();
            $writer->set_sheettitle(get_string('dash_dataset_' . $name, 'tool_tutor_follow'));
            $writer->start_sheet(array_values($columns));
            $rownum = 0;
            foreach ($rows as $row) {
                $record = [];
                foreach (array_keys($columns) as $key) {
                    $value = $row[$key] ?? '';
                    // Data is plain text; the formats that render HTML (html, pdf) need it escaped.
                    $record[] = ($html && is_string($value)) ? s($value) : $value;
                }
                $writer->write_record($record, $rownum++);
            }
            $writer->close_sheet(array_values($columns));
        }
    }

    /**
     * Columns and rows of a dataset.
     *
     * @param string $name
     * @return array [columns: key => label, rows: list of key => value]
     */
    public function dataset(string $name): array {
        return match ($name) {
            'summary' => $this->summary_dataset(),
            'teachers' => $this->teachers_dataset(),
            'courses' => $this->courses_dataset(),
            default => throw new \coding_exception('Unknown dataset: ' . $name),
        };
    }

    /**
     * @param string ...$keys
     * @return array key => label
     */
    private static function columns(string ...$keys): array {
        $columns = [];
        foreach ($keys as $key) {
            $columns[$key] = get_string('dash_col_' . $key, 'tool_tutor_follow');
        }
        return $columns;
    }

    /**
     * @param float|null $rate
     * @return float|string
     */
    private static function percent(?float $rate) {
        return $rate === null ? '' : round($rate * 100, 1);
    }

    /**
     * @param int $time
     * @return string
     */
    private static function datetime(int $time): string {
        return $time ? userdate($time, '%Y-%m-%d %H:%M', 99, false) : '';
    }

    /**
     * @return array
     */
    private function summary_dataset(): array {
        $s = $this->dashboard->summary();
        $values = [
            'teachers' => $s['teachers'],
            'courses' => $s['courses'],
            'students' => $s['students'],
            'submissions' => $s['submissions'],
            'posts' => $s['posts'],
            'graded' => $s['graded'],
            'pending' => $s['pending'],
            'gradingrate' => self::percent($s['gradingrate']),
            'withoutfeedback' => $s['withoutfeedback'],
            'feedbackrate' => self::percent($s['feedbackrate']),
            'mediandays' => $s['mediandays'] ?? '',
            'withinweek' => self::percent($s['withinweek']),
            'measuredgrades' => $s['measuredgrades'],
            'inactive' => $s['inactive'],
        ];
        $rows = [];
        foreach ($values as $key => $value) {
            $rows[] = ['indicator' => get_string('dash_ind_' . $key, 'tool_tutor_follow', $s['inactivitydays']),
                'value' => $value];
        }
        return [self::columns('indicator', 'value'), $rows];
    }

    /**
     * @return array
     */
    private function teachers_dataset(): array {
        $rows = [];
        foreach ($this->dashboard->teacher_rows() as $r) {
            $rows[] = [
                'teacher' => $r['name'],
                'email' => $r['email'],
                'idnumber' => $r['idnumber'],
                'courses' => $r['courses'],
                'students' => $r['students'],
                'submissions' => $r['submissions'],
                'gradedbyteacher' => $r['gradedbyteacher'],
                'graded' => $r['graded'],
                'pending' => $r['pending'],
                'gradingrate' => self::percent($r['gradingrate']),
                'withoutfeedback' => $r['withoutfeedback'],
                'mediandays' => $r['mediandays'] ?? '',
                'lastaccess' => self::datetime($r['lastaccess']),
                'dayssinceaccess' => $r['dayssinceaccess'] ?? '',
                'inactive' => get_string($r['inactive'] ? 'yes' : 'no'),
            ];
        }
        return [self::columns('teacher', 'email', 'idnumber', 'courses', 'students', 'submissions', 'gradedbyteacher',
            'graded', 'pending', 'gradingrate', 'withoutfeedback', 'mediandays', 'lastaccess', 'dayssinceaccess',
            'inactive'), $rows];
    }

    /**
     * @return array
     */
    private function courses_dataset(): array {
        $rows = [];
        foreach ($this->dashboard->course_rows() as $r) {
            $rows[] = [
                'courseid' => $r['id'],
                'shortname' => $r['shortname'],
                'course' => $r['fullname'],
                'category' => $r['category'],
                'teachers' => $r['teachers'],
                'students' => $r['students'],
                'activities' => $r['activities'],
                'submissions' => $r['submissions'],
                'graded' => $r['graded'],
                'pending' => $r['pending'],
                'gradingrate' => self::percent($r['gradingrate']),
                'withoutfeedback' => $r['withoutfeedback'],
                'mediandays' => $r['mediandays'] ?? '',
                'updated' => self::datetime($r['updated']),
            ];
        }
        return [self::columns('courseid', 'shortname', 'course', 'category', 'teachers', 'students', 'activities',
            'submissions', 'graded', 'pending', 'gradingrate', 'withoutfeedback', 'mediandays', 'updated'), $rows];
    }
}
