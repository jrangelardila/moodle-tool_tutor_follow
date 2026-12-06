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
 * Dynamic form to edit a generated report.
 *
 * @package     tool_tutor_follow
 * @category    string
 * @copyright   2024 Jhon Rangel <jrangelardila@gmail.com>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_tutor_follow\local;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../lib.php');

use context;
use context_system;
use core_form\dynamic_form;
use moodle_url;
use stdClass;

/**
 * Dynamic form to edit a generated report.
 */
class report_teacher extends dynamic_form
{
    /**
     * @var mixed|string
     */
    public mixed $type = self::TYPES['created'];

    /**
     * Types de forms
     */
    const TYPES = [
        'created' => 1,
        'edit' => 2,
        'delete' => 3,
    ];
    public array $statusoptions = [];
    //Elements for the db table
    private $id;
    private $status;
    private $authorid;
    private $title;
    private $description;
    private $cc_email;
    private $cco_email;
    private $timecreated;
    private $lasupdated;

    /**
     * Options of the status drop-down.
     *
     * They used to be built in a custom __construct(), but Moodle 5.2 declared
     * core_form\dynamic_form::__construct() as final: overriding it meant the class could
     * not even be loaded ("Cannot override final method"). The parent constructor calls
     * definition(), so initialising them there covers the same thing.
     *
     * The ninth parameter $type of that constructor was not needed either: the form is
     * always opened as a ModalForm from JS, with the eight standard arguments, and
     * definition() already reads the type from optional_param('type').
     *
     * @return void
     * @throws \coding_exception
     */
    protected function cargar_opciones_de_estado(): void {
        $this->statusoptions = [
            0 => get_string('status_report_inprocess', 'tool_tutor_follow'),
            1 => get_string('status_report_sended', 'tool_tutor_follow'),
            2 => get_string('status_report_complete', 'tool_tutor_follow'),
        ];
    }

    /**
     * Return context
     *
     * @return context
     * @throws \dml_exception
     */
    protected function get_context_for_dynamic_submission(): context
    {
        return \context_system::instance();
    }

    /**
     * Only users who can use the tool may load, create, edit or delete reports.
     *
     * The form is reachable by any logged in user through the core_form_dynamic_form web service,
     * so this check is the only barrier: it runs before the form definition, which lists teachers.
     *
     * @return void
     * @throws \required_capability_exception
     */
    protected function check_access_for_dynamic_submission(): void
    {
        require_capability('tool/tutor_follow:view', $this->get_context_for_dynamic_submission());
    }

    /**
     * @throws \dml_exception
     * @throws \moodle_exception
     */
    public function process_dynamic_submission()
    {
        global $DB;
        $data = $this->get_data();
        switch (self::TYPES[$data->type]) {
            case self::TYPES['created']:
            case self::TYPES['edit']:
                $this->status = $data->status;
                $this->authorid = $data->authorid;
                $this->title = $data->title;
                $this->description = '';
                $this->cc_email = !empty($data->cc_email) ? implode(',', $data->cc_email) : '';
                $this->cco_email = !empty($data->cco_email) ? implode(',', $data->cco_email) : '';

                $itemid = $this->save();

                //Process files
                $context = context_system::instance();
                $data = file_postupdate_standard_editor(
                    $data,
                    'description',
                    [
                        'trusttext' => true,
                        'subdirs' => true,
                        'maxfiles' => 20,
                        'context' => \context_system::instance()
                    ],
                    $context,
                    'tool_tutor_follow',
                    'description',
                    $itemid
                );
                $record = $DB->get_record('tool_tutor_follow_report', ['id' => $itemid]);
                $record->description = $data->description;
                $DB->update_record('tool_tutor_follow_report', $record);
                break;
            case self::TYPES['delete']:
                $DB->delete_records('tool_tutor_follow_report', ['id' => $data->id]);
                $DB->delete_records('tool_tutor_follow_issue', ['reportid' => $data->id]);
                $fs = get_file_storage();
                $fs->delete_area_files(context_system::instance()->id, 'tool_tutor_follow', 'description', $data->id);
                break;
        }
    }

    public function set_data_for_dynamic_submission(): void
    {
        // TODO: Implement set_data_for_dynamic_submission() method.
    }

    /**
     * Return url
     *
     * @return moodle_url
     */
    protected function get_page_url_for_dynamic_submission(): moodle_url
    {
        return new moodle_url('/admin/tool/tutor_follow/index.php', ['i' => 3]);
    }

    /**
     * Form elements
     *
     * @return void
     * @throws \coding_exception
     * @throws \dml_exception
     */
    protected function definition()
    {
        global $DB;
        $mform = $this->_form;
        $this->cargar_opciones_de_estado();
        //Modifiy the type, when the petition is origin in js
        if ($this->optional_param('type', 'created', PARAM_TEXT)) {
            $this->type = self::TYPES[$this->optional_param('type', 'created', PARAM_TEXT)];
        }
        $mform->addElement('hidden', 'type', get_string('core', 'type'));
        $mform->setType('type', PARAM_TEXT);
        $mform->setDefault('type', $this->optional_param('type', 'created', PARAM_TEXT));
        switch ($this->type) {
            case self::TYPES['created']:
                $this->get_field_for_edit_created($mform);
                break;
            case self::TYPES['edit']:
                $recordid = $this->optional_param('id', 0, PARAM_TEXT);
                $record = $DB->get_record('tool_tutor_follow_report', array('id' => $recordid));
                $record->cco_email = !empty($record->cco_email) ? explode(',', $record->cco_email) : null;

                $this->get_field_for_edit_created($mform, ccochoices: $record->cco_email,
                    ccchoices: explode(',', $record->cc_email), id: $recordid,
                    timecreated: $record->timecreated);

                $context = context_system::instance();
                $options = [
                    'trusttext' => true,
                    'subdirs' => true,
                    'maxfiles' => 20,
                    'context' => $context
                ];
                $edata = new stdClass();
                $edata->description = $record->description;
                $edata->descriptionformat = FORMAT_HTML;
                $edata = file_prepare_standard_editor(
                    $edata,
                    'description',
                    $options,
                    $context,
                    'tool_tutor_follow',
                    'description',
                    $record->id
                );
                $this->set_data([
                    'status' => $record->status,
                    'authorid' => $record->authorid,
                    'title' => $record->title,
                    'description_editor' => $edata->description_editor,
                ]);
                break;
            case self::TYPES['delete']:
                $mform->addElement('static', 'deletemsg', '',
                    get_string('confirm_delete_text', 'tool_tutor_follow')
                );
                $mform->addElement("hidden", 'id', get_string('id', 'core'));
                $mform->setDefault('id', $this->optional_param('id', 0, PARAM_TEXT));
                break;
        }
    }

    /**
     * Get field for edit and created
     *
     * @param $mform
     * @param null $ccochoices
     * @param null $ccchoices
     * @param null $id
     * @param null $timecreated
     * @return void
     * @throws \coding_exception
     * @throws \dml_exception
     */
    public function get_field_for_edit_created($mform, $ccochoices = null, $ccchoices = null, $id = null, $timecreated = null)
    {
        $mform->addElement('autocomplete', 'status', get_string('status', 'tool_tutor_follow'), $this->statusoptions, [
            'multiple' => false,
            'noselectionstring' => get_string('choosedots'),
        ]);
        $mform->setDefault('status', 0);
        $mform->setType('status', PARAM_INT);

        $data = json_decode(tool_tutor_follow_get_data('json_user_data', 'data_user'));
        $values = [];
        // Without the teachers JSON (before the task first runs) the list stays empty.
        foreach ($data->users ?? [] as $user) {
            $values[$user->id] = $user->firstname . " " . $user->lastname . " " . $user->idnumber . " " . $user->email;
        }
        $values[0] = "";
        $mform->addElement('autocomplete', 'authorid', get_string('author', 'tool_tutor_follow'), $values, [
            'multiple' => false,
            'noselectionstring' => get_string('choosedots'),
        ]);
        $mform->setDefault('authorid', 0);
        $mform->setType('authorid', PARAM_INT);

        $mform->addElement('text', 'title', get_string('title', 'tool_tutor_follow'), 'size="64"');
        $mform->setType('title', PARAM_TEXT);

        $mform->addElement('editor', 'description_editor', get_string('description', 'tool_tutor_follow'), null, [
            'trusttext' => true,
            'subdirs' => true,
            'maxfiles' => 20,
            'context' => \context_system::instance()
        ]);
        $mform->setType('description_editor', PARAM_RAW);

        $attributes = [
            'multiple' => true,
            'ajax' => 'core_user/form_user_selector',
            'noselectionstring' => get_string('seachuser', 'tool_tutor_follow'),
            'valuehtmlcallback' => function ($userid) {
                global $DB, $OUTPUT;
                $context = \context_system::instance();
                $fields = \core_user\fields::for_name()->with_identity($context, false);
                $record = \core_user::get_user($userid, 'id' . $fields->get_sql()->selects, MUST_EXIST);
                $user = (object)[
                    'id' => $record->id,
                    'fullname' => fullname($record, has_capability('moodle/site:viewfullnames', $context)),
                    'extrafields' => [],
                ];
                foreach ($fields->get_required_fields([\core_user\fields::PURPOSE_IDENTITY]) as $extrafield) {
                    $user->extrafields[] = (object)[
                        'name' => $extrafield,
                        'value' => s($record->$extrafield)
                    ];
                }
                return $OUTPUT->render_from_template('core_user/form_user_selector_suggestion', $user);
            },
        ];

        $mform->addElement('autocomplete', 'cc_email', get_string('cc_email', 'tool_tutor_follow'), [], $attributes);
        $mform->setType('cc_email', PARAM_SEQUENCE);
        $mform->setDefault('cc_email', $ccchoices);

        $mform->addElement('autocomplete', 'cco_email', get_string('cco_email', 'tool_tutor_follow'), [], $attributes);
        $mform->setType('cco_email', PARAM_SEQUENCE);
        if ($ccchoices != null) {
            $mform->setDefault('cco_email', $ccochoices);
        }

        $mform->addRule('status', get_string('required'), 'required', null, 'client');
        $mform->addRule('title', get_string('required'), 'required', null, 'client');
        $mform->addRule('description_editor', get_string('required'), 'required', null, 'client');
        $mform->addRule('title', get_string('required'), 'required', null, 'client');
        $mform->addRule('cc_email', get_string('required'), 'required', null, 'client');
        $mform->addRule('authorid', get_string('required'), 'required', null, 'client');

        if ($this->optional_param('id', 0, PARAM_INT)) {
            $mform->addElement("hidden", 'id', get_string('id', 'core'));
            $mform->setDefault('id', $id);
            $mform->addElement("hidden", 'timecreated', get_string('timecreated', 'core'));
            $mform->setDefault('timecreated', $timecreated);
        }
    }

    /**
     * Save record
     *
     * @throws \dml_exception
     * @throws \moodle_exception
     */
    protected function save()
    {
        global $DB;

        $record = $this->to_stdclass();
        $record->lasupdated = time();
        if ($this->get_data()->id) {
            $record->id = $this->get_data()->id;
            $record->timecreated = $this->get_data()->timecreated;
            $DB->update_record('tool_tutor_follow_report', $record);
            $itemid = $record->id;
        } else {
            unset($record->id);
            $record->timecreated = time();
            $itemid = $DB->insert_record('tool_tutor_follow_report', $record);
        }

        return $itemid;
    }

    /**
     * Return stdclass
     *
     * @return \stdClass
     */
    public function to_stdclass(): \stdClass
    {
        return (object)[
            'id' => $this->id,
            'status' => $this->status,
            'authorid' => $this->authorid,
            'title' => $this->title,
            'description' => $this->description,
            'cc_email' => $this->cc_email,
            'cco_email' => $this->cco_email,
            'timecreated' => $this->timecreated,
        ];
    }
}
