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

/**
 * Form to send the reports of a week, optionally filtered by course category.
 *
 * @package     tool_tutor_follow
 * @category    string
 * @copyright   2024 Jhon Rangel <jrangelardila@gmail.com>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_tutor_follow\form;

/**
 * Form to send the reports of a week, optionally filtered by course category.
 */
class send_report_weekly extends \moodleform
{

    /**
     * Definition
     *
     * @return void
     * @throws \coding_exception
     */
    protected function definition()
    {
        $mform = $this->_form;

        $mform->addElement('header', 'filterheader', get_string('filter', 'tool_tutor_follow'));

        $weeks = $this->get_available_weeks();
        $mform->addElement('autocomplete', 'week', get_string('selectweek', 'tool_tutor_follow'), $weeks, [
            'multiple' => false,
            'noselectionstring' => get_string('selectweek', 'tool_tutor_follow'),
        ]);
        $mform->setType('week', PARAM_INT);
        $mform->setDefault('week', $this->get_current_week_timestamp());
        $mform->addRule('week', get_string('required'), 'required', null, 'client');

        // Course categories (the ones configured in the tool). None selected: every report of the week.
        $mform->addElement('autocomplete', 'categories', get_string('sendreport_categories', 'tool_tutor_follow'),
            \tool_tutor_follow\local\dashboard::configured_categories(), [
                'multiple' => true,
                'noselectionstring' => get_string('sendreport_allcategories', 'tool_tutor_follow'),
            ]);
        $mform->setType('categories', PARAM_INT);
        $mform->addHelpButton('categories', 'sendreport_categories', 'tool_tutor_follow');

        $alerthtml = \html_writer::div(
            \html_writer::tag('i', '', ['class' => 'fa fa-exclamation-triangle mr-2']) .
            get_string('sendreport_warning', 'tool_tutor_follow'),
            'alert alert-warning'
        );
        $mform->addElement('html', $alerthtml);

        $this->add_action_buttons(false, get_string('sendreport', 'tool_tutor_follow'));
    }

    /**
     * Return weeks
     *
     * @return array
     * @throws \coding_exception
     */
    private function get_available_weeks()
    {
        $weeks = [];

        $currentweekstart = $this->get_sunday_of_week(time());

        for ($i = -12; $i <= 4; $i++) {
            $weekstart = strtotime("{$i} weeks", $currentweekstart);
            $weekend = strtotime('+6 days 23:59:59', $weekstart);

            $label = userdate($weekstart, '%a %d/%m/%Y') . ' - ' . userdate($weekend, '%a %d/%m/%Y');

            if ($i === 0) {
                $label .= ' (' . get_string('currentweek', 'tool_tutor_follow') . ')';
            }

            $weeks[$weekstart] = $label;
        }

        return $weeks;
    }

    /**
     * Return sunday
     *
     * @param $timestamp
     * @return false|int
     */
    private function get_sunday_of_week($timestamp)
    {
        $dayofweek = date('w', $timestamp);

        if ($dayofweek == 0) {
            return strtotime('today', $timestamp);
        }

        return strtotime("-{$dayofweek} days", strtotime('today', $timestamp));
    }

    /**
     * Get actualy week
     *
     * @return false|int
     */
    private function get_current_week_timestamp()
    {
        return $this->get_sunday_of_week(time());
    }

    /**
     * Return validation
     *
     * @param $data
     * @param $files
     * @return array
     * @throws \coding_exception
     */
    public function validation($data, $files)
    {
        $errors = parent::validation($data, $files);

        if (isset($data['week']) && $data['week'] < 0) {
            $errors['week'] = get_string('invalidweek', 'tool_tutor_follow');
        }
        // The submitted value, not the exported one: the autocomplete drops unknown options, and a category
        // dropped that way would leave the filter empty and send the reports of every category.
        $configured = \tool_tutor_follow\local\dashboard::configured_categories();
        $submitted = (array)($this->_form->getSubmitValue('categories') ?? []);
        foreach ($submitted as $categoryid) {
            if ((int)$categoryid === 0) {
                continue; // The hidden "_qf__force_multiselect_submission" value, cleaned as PARAM_INT.
            }
            if (!array_key_exists((int)$categoryid, $configured)) {
                $errors['categories'] = get_string('sendreport_invalidcategory', 'tool_tutor_follow');
                break;
            }
        }

        return $errors;
    }

    /**
     * Queue the sending of the pending reports of a week.
     *
     * @param int $weekstart
     * @param int $weekend
     * @param int[] $categoryids Course categories to send (empty: every report, with or without category).
     *     Reports without category (created by hand or before the field existed) are only sent without this filter.
     * @return void
     */
    public function create_adhocs_notified($weekstart, $weekend, array $categoryids = [])
    {
        global $DB;

        $sql = "SELECT * FROM {tool_tutor_follow_report}
            WHERE lasupdated >= :weekstart
            AND lasupdated <= :weekend
            AND status=0";

        $params = [
            'weekstart' => $weekstart,
            'weekend' => $weekend
        ];

        $categoryids = array_values(array_unique(array_filter(array_map('intval', $categoryids))));
        if ($categoryids) {
            [$insql, $inparams] = $DB->get_in_or_equal($categoryids, SQL_PARAMS_NAMED, 'cat');
            $sql .= " AND categoryid {$insql}";
            $params += $inparams;
        }

        $records = $DB->get_records_sql($sql, $params);
        foreach ($records as $record) {
            $task = new \tool_tutor_follow\adhoc\send_report();
            $task->set_custom_data($record);
            \core\task\manager::queue_adhoc_task($task, true);
        }
        $count = count($records);

        if ($count > 0) {
            \core\notification::success(get_string('adhocs_created_success', 'tool_tutor_follow', $count));
        } else {
            \core\notification::warning(get_string('adhocs_created_empty', 'tool_tutor_follow'));
        }
    }
}