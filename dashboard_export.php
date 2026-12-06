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
 * Export of the landing dashboard data.
 *
 * Same permission and filter as the dashboard. It requires the sesskey: the files contain the teachers'
 * contact details and must not be downloadable from a link on another site.
 *
 * @package     tool_tutor_follow
 * @copyright   2026 Jhon Rangel <jrangelardila@gmail.com>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use tool_tutor_follow\local\dashboard;
use tool_tutor_follow\local\dashboard_exporter;

require_once(__DIR__ . '/../../../config.php');

require_login();
require_sesskey();
$context = context_system::instance();
require_capability('tool/tutor_follow:view', $context);

$dataset = required_param('dataset', PARAM_ALPHA);
$format = required_param('format', PARAM_ALPHA);
$categoryid = optional_param('categoryid', 0, PARAM_INT);
if (!dashboard_exporter::is_valid($dataset, $format)) {
    throw new moodle_exception('dash_invalidexport', 'tool_tutor_follow');
}
if ($categoryid && !array_key_exists($categoryid, dashboard::configured_categories())) {
    $categoryid = 0;
}

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/admin/tool/tutor_follow/dashboard_export.php', ['dataset' => $dataset, 'format' => $format]));

(new dashboard_exporter(new dashboard($categoryid)))->download($dataset, $format);
exit;
