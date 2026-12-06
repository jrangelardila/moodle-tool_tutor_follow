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
 * Main page of the teachers follow-up tool.
 *
 * @package     tool_tutor_follow
 * @category    string
 * @copyright   2024 Jhon Rangel <jrangelardila@gmail.com>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../config.php');
require_once(__DIR__ . '/lib.php');

require_login();

$PAGE->set_url(new moodle_url('/admin/tool/tutor_follow/index.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('pluginname', 'tool_tutor_follow'));
$PAGE->set_heading(get_string('pluginname', 'tool_tutor_follow'));

require_capability('tool/tutor_follow:view', context_system::instance());


$PAGE->requires->jquery();
$PAGE->requires->js_call_amd('tool_tutor_follow/div4', 'init');
$PAGE->requires->js_call_amd('tool_tutor_follow/reports', 'add_report');
$PAGE->requires->js_call_amd('tool_tutor_follow/select_reports', 'init');

$option = optional_param('i', 0, PARAM_INT);

if ($option === 0) {
    // The dashboard stylesheet is static: the plugin version in the URL avoids a stale copy after updates.
    $PAGE->requires->css(new moodle_url('/admin/tool/tutor_follow/dashboard.css',
        ['v' => get_config('tool_tutor_follow', 'version') . '-' . filemtime(__DIR__ . '/dashboard.css')]));
}

if ($option === 3) {
    $PAGE->requires->js_call_amd('tool_tutor_follow/hide_footer', 'init');
}

echo $OUTPUT->header();

echo '
<style>
.dtl-hero{background:#000;border-radius:16px;padding:1.75rem 2rem;color:#fff;margin-bottom:1.5rem;position:relative;overflow:hidden}
.dtl-hero::before{content:"";position:absolute;inset:0;background:rgba(0,0,0,.18);pointer-events:none}
.dtl-hero>*{position:relative}
.dtl-hero-meta{font-size:.78rem;color:rgba(255,255,255,.5);margin-bottom:.6rem}
.dtl-hero-meta strong{color:rgba(255,255,255,.8)}
.dtl-hero-title{font-size:1.35rem;font-weight:800;color:#fff;display:inline-flex;align-items:center;gap:.5rem}
</style>';

echo html_writer::tag('img', "", [
    "src" => new moodle_url('/admin/tool/tutor_follow/img.png'),
    'class' => 'w-100'
]);
echo html_writer::tag('hr', '');
echo html_writer::tag('h2', get_string('hi', 'tool_tutor_follow') . " " . fullname($USER), [
    'class' => 'text-left text-primary',
]);
echo html_writer::tag('hr', '');

tool_tutor_follow_print_bar($OUTPUT, $option, [
    get_string('dash_tab', 'tool_tutor_follow'),
    get_string('grades', 'tool_tutor_follow'),
    get_string('send_reports', 'tool_tutor_follow'),
    get_string('reports', 'tool_tutor_follow'),
    get_string('studentsdistribution', 'tool_tutor_follow'),
    get_string('settings', 'tool_tutor_follow'),
]);

// The other tabs keep their spacing; the dashboard starts right below the tabs.
if ($option !== 0) {
    echo "<br><br><hr>";
}
echo html_writer::start_div("data-body");
echo html_writer::end_div();
if ($option !== 0) {
    echo "<hr>";
} else {
    echo html_writer::div('', 'mb-3');
}

switch ($option) {
    case 0:
        $categoryid = optional_param('categoryid', 0, PARAM_INT);
        if ($categoryid && !array_key_exists($categoryid, \tool_tutor_follow\local\dashboard::configured_categories())) {
            $categoryid = 0;
        }
        $dashboard = new \tool_tutor_follow\local\dashboard($categoryid);
        $page = new \tool_tutor_follow\output\dashboard_page($dashboard, $categoryid);
        $templatecontext = $page->export_for_template($OUTPUT);
        echo $OUTPUT->render_from_template('tool_tutor_follow/dashboard', $templatecontext);
        $PAGE->requires->js_call_amd('tool_tutor_follow/dashboard', $templatecontext['empty'] ? 'initChrome' : 'init',
            [$templatecontext['uniqid']]);
        break;
    case 1:
        tool_tutor_follow_option1();
        break;
    case 2:
        tool_tutor_follow_option2();
        break;
    case 3:
        $bulkaction = optional_param('action', '', PARAM_ALPHA);
        if (in_array($bulkaction, ['sendselected', 'deleteselected'], true) && confirm_sesskey()) {
            $reportids = optional_param_array('reportids', [], PARAM_INT);
            $reportids = array_filter(array_map('intval', $reportids));

            if (!empty($reportids)) {
                if ($bulkaction === 'sendselected') {
                    $records = $DB->get_records_list('tool_tutor_follow_report', 'id', $reportids);
                    $queued = 0;
                    foreach ($records as $record) {
                        $task = new \tool_tutor_follow\adhoc\send_report();
                        $task->set_custom_data($record);
                        \core\task\manager::queue_adhoc_task($task, true);
                        $queued++;
                    }
                    \core\notification::success(get_string('adhocs_created_success', 'tool_tutor_follow', $queued));
                } else {
                    $DB->delete_records_list('tool_tutor_follow_report', 'id', $reportids);
                    \core\notification::success(get_string('delete_reports_success', 'tool_tutor_follow', count($reportids)));
                }
            } else {
                \core\notification::warning(get_string('select_reports_none_selected', 'tool_tutor_follow'));
            }

            redirect(new moodle_url('/admin/tool/tutor_follow/index.php', ['i' => 3]));
        }

        if (optional_param("reportid", null, PARAM_TEXT)) {
            $report = new \tool_tutor_follow\report\report_base();
            $report->print_report(optional_param("reportid", null, PARAM_TEXT));
        } else {
            tool_tutor_follow_option3();
        }

        break;
    case 4:
        tool_tutor_follow_option4();
        break;
    case 5:
        if (optional_param('action', '', PARAM_ALPHA) === 'regenerate' && confirm_sesskey()) {
            $settingsurl = new moodle_url('/admin/tool/tutor_follow/index.php', ['i' => 5]);

            if (!optional_param('confirm', 0, PARAM_BOOL)) {
                $continueurl = new moodle_url('/admin/tool/tutor_follow/index.php', [
                    'i' => 5,
                    'action' => 'regenerate',
                    'confirm' => 1,
                    'sesskey' => sesskey(),
                ]);
                echo $OUTPUT->confirm(
                    get_string(
                        'regenerate_confirm',
                        'tool_tutor_follow',
                        $DB->count_records('tool_tutor_follow_report')
                    ),
                    new \core\output\single_button($continueurl, get_string('regenerate_button', 'tool_tutor_follow'), 'post'),
                    $settingsurl
                );
                echo $OUTPUT->footer();
                exit;
            }

            $regenerated = tool_tutor_follow_regenerate_reports();
            \core\notification::success(get_string('regenerate_success', 'tool_tutor_follow', $regenerated));
            redirect($settingsurl);
        }

        $form = new \tool_tutor_follow\form\form_configuration(
            action: new moodle_url('/admin/tool/tutor_follow/index.php?i=5')
        );
        if ($form->get_data()) {
            $form->update_configurations();
        }
        $form->display();
        break;
}

echo $OUTPUT->footer();
