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
 * Ad hoc task that emails a follow-up report.
 *
 * @package     tool_tutor_follow
 * @category    string
 * @copyright   2024 Jhon Rangel <jrangelardila@gmail.com>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_tutor_follow\adhoc;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . "/filelib.php");

use core\task\adhoc_task;
use core_user;
use Horde\Socket\Client\Exception;

/**
 * Ad hoc task that emails a follow-up report.
 */
class send_report extends adhoc_task
{

    /**
     * @inheritDoc
     * @throws \dml_exception
     */
    public function execute()
    {
        global $DB;
        mtrace("Send report...");
        try {
            $from = core_user::get_user($this->get_userid());
            $user = core_user::get_user($this->get_custom_data()->authorid);
            $subject = $this->get_custom_data()->title;
            $messagehtml = file_rewrite_pluginfile_urls(
                $this->get_custom_data()->description,
                'pluginfile.php',
                \context_system::instance()->id,
                'tool_tutor_follow',
                'description',
                $this->get_custom_data()->id,
            );
            $cc_email = $this->get_custom_data()->cc_email;
            $cco_email = $this->get_custom_data()->cco_email;

            $cc = $this->build_from_data_email($cc_email);
            $bcc = $this->build_from_data_email($cco_email);

            $ststus = self::email_to_user(
                user: $user,
                from: $from,
                subject: $subject,
                messagetext: "",
                messagehtml: $messagehtml,
                cc: $cc,
                bcc: $bcc,
            );
            if (!$ststus) {
                mtrace("Not send message....");
                $task = new \tool_tutor_follow\adhoc\send_report();
                $task->set_custom_data($this->get_custom_data());
                $task->set_userid($this->get_userid());
                \core\task\manager::queue_adhoc_task($task);
            } else {
                $record = new \stdClass();
                $record->id = $this->get_custom_data()->id;
                $record->status = 2;
                $DB->update_record('tool_tutor_follow_report', $record);
                mtrace("Message send....");
            }
        } catch (Exception $exception) {
            mtrace("Not send message....");
            $task = new \tool_tutor_follow\adhoc\send_report();
            $task->set_custom_data($this->get_custom_data());
            $task->set_userid($this->get_userid());
            \core\task\manager::queue_adhoc_task($task, true);
        }

    }

    /**
     * Return data for email
     *
     * @param string|null $userids
     * @return array
     * @throws \coding_exception
     * @throws \dml_exception
     */
    function build_from_data_email(?string $userids): array
    {
        global $DB;

        if (empty($userids)) {
            return [];
        }
        $ids = array_filter(array_map('intval', explode(',', $userids)));

        if (empty($ids)) {
            return [];
        }

        list($sqlids, $params) = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);

        $users = $DB->get_records_select(
            'user',
            "id $sqlids AND deleted = 0 AND suspended = 0",
            $params,
            '',
            'id, firstname, lastname, email'
        );
        $result = [];
        foreach ($users as $user) {
            if (!empty($user->email) && validate_email($user->email)) {
                $result[] = [
                    'email' => $user->email,
                    'name' => fullname($user),
                ];
            }
        }

        return $result;
    }

    /**
     * Overwrite function to the principal
     *
     * @param $user
     * @param $from
     * @param $subject
     * @param $messagetext
     * @param string $messagehtml
     * @param string $attachment
     * @param string $attachname
     * @param bool $usetrueaddress
     * @param string $replyto
     * @param string $replytoname
     * @param int $wordwrapwidth
     * @param array $cc
     * @param array $bcc
     * @return bool
     * @throws \PHPMailer\PHPMailer\Exception
     * @throws \coding_exception
     * @throws \moodle_exception
     */
    public static function email_to_user($user, $from, $subject, $messagetext, $messagehtml = '', $attachment = '', $attachname = '',
        $usetrueaddress = true, $replyto = '', $replytoname = '', $wordwrapwidth = 79,
                                         array $cc = [], array $bcc = [])
    {

        global $CFG, $PAGE, $SITE;

        if (empty($user) or empty($user->id)) {
            debugging('Can not send email to null user', DEBUG_DEVELOPER);
            return false;
        }

        if (empty($user->email)) {
            debugging('Can not send email to user without email: ' . $user->id, DEBUG_DEVELOPER);
            return false;
        }

        if (!empty($user->deleted)) {
            debugging('Can not send email to deleted user: ' . $user->id, DEBUG_DEVELOPER);
            return false;
        }

        if (defined('BEHAT_SITE_RUNNING')) {
            // Fake email sending in behat.
            return true;
        }

        if (!empty($CFG->noemailever)) {
            // Hidden setting for development sites, set in config.php if needed.
            debugging('Not sending email due to $CFG->noemailever config setting', DEBUG_NORMAL);
            return true;
        }

        if (email_should_be_diverted($user->email)) {
            $subject = "[DIVERTED {$user->email}] $subject";
            $user = clone($user);
            $user->email = $CFG->divertallemailsto;
        }

        // Skip mail to suspended users.
        if ((isset($user->auth) && $user->auth == 'nologin') or (isset($user->suspended) && $user->suspended)) {
            return true;
        }

        if (!validate_email($user->email)) {
            // We can not send emails to invalid addresses - it might create security issue or confuse the mailer.
            debugging("email_to_user: User $user->id (" . fullname($user) . ") email ($user->email) is invalid! Not sending.");
            return false;
        }

        if (over_bounce_threshold($user)) {
            debugging("email_to_user: User $user->id (" . fullname($user) . ") is over bounce threshold! Not sending.");
            return false;
        }

        // TLD .invalid  is specifically reserved for invalid domain names.
        // For More information, see {@link http://tools.ietf.org/html/rfc2606#section-2}.
        if (substr($user->email, -8) == '.invalid') {
            debugging("email_to_user: User $user->id (" . fullname($user) . ") email domain ($user->email) is invalid! Not sending.");
            return true; // This is not an error.
        }

        // If the user is a remote mnet user, parse the email text for URL to the
        // wwwroot and modify the url to direct the user's browser to login at their
        // home site (identity provider - idp) before hitting the link itself.
        if (is_mnet_remote_user($user)) {
            require_once($CFG->dirroot . '/mnet/lib.php');

            $jumpurl = mnet_get_idp_jump_url($user);
            $callback = partial('mnet_sso_apply_indirection', $jumpurl);

            $messagetext = preg_replace_callback("%($CFG->wwwroot[^[:space:]]*)%",
                $callback,
                $messagetext);
            $messagehtml = preg_replace_callback("%href=[\"'`]($CFG->wwwroot[\w_:\?=#&@/;.~-]*)[\"'`]%",
                $callback,
                $messagehtml);
        }
        $mail = get_mailer();

        if (!empty($mail->SMTPDebug)) {
            echo '<pre>' . "\n";
        }

        $temprecipients = array();
        $tempreplyto = array();

        // Make sure that we fall back onto some reasonable no-reply address.
        $noreplyaddressdefault = 'noreply@' . get_host_from_url($CFG->wwwroot);
        $noreplyaddress = empty($CFG->noreplyaddress) ? $noreplyaddressdefault : $CFG->noreplyaddress;

        if (!validate_email($noreplyaddress)) {
            debugging('email_to_user: Invalid noreply-email ' . s($noreplyaddress));
            $noreplyaddress = $noreplyaddressdefault;
        }

        // Make up an email address for handling bounces.
        if (!empty($CFG->handlebounces)) {
            $modargs = 'B' . base64_encode(pack('V', $user->id)) . substr(md5($user->email), 0, 16);
            $mail->Sender = generate_email_processing_address(0, $modargs);
        } else {
            $mail->Sender = $noreplyaddress;
        }

        //add cc
        foreach ($cc as $item) {
            if (!empty($item['email']) && validate_email($item['email'])) {
                $mail->addCC($item['email'], $item['name'] ?? '');
            }
        }
        // add bcc
        foreach ($bcc as $item) {
            if (!empty($item['email']) && validate_email($item['email'])) {
                $mail->addBCC($item['email'], $item['name'] ?? '');
            }
        }

        // Make sure that the explicit replyto is valid, fall back to the implicit one.
        if (!empty($replyto) && !validate_email($replyto)) {
            debugging('email_to_user: Invalid replyto-email ' . s($replyto));
            $replyto = $noreplyaddress;
        }

        if (is_string($from)) { // So we can pass whatever we want if there is need.
            $mail->From = $noreplyaddress;
            $mail->FromName = $from;
            // Check if using the true address is true, and the email is in the list of allowed domains for sending email,
            // and that the senders email setting is either displayed to everyone, or display to only other users that are enrolled
            // in a course with the sender.
        } else if ($usetrueaddress && can_send_from_real_email_address($from, $user)) {
            if (!validate_email($from->email)) {
                debugging('email_to_user: Invalid from-email ' . s($from->email) . ' - not sending');
                // Better not to use $noreplyaddress in this case.
                return false;
            }
            $mail->From = $from->email;
            $fromdetails = new \stdClass();
            $fromdetails->name = fullname($from);
            $fromdetails->url = preg_replace('#^https?://#', '', $CFG->wwwroot);
            $fromdetails->siteshortname = format_string($SITE->shortname);
            $fromstring = $fromdetails->name;
            if ($CFG->emailfromvia == EMAIL_VIA_ALWAYS) {
                $fromstring = get_string('emailvia', 'core', $fromdetails);
            }
            $mail->FromName = $fromstring;
            if (empty($replyto)) {
                $tempreplyto[] = array($from->email, fullname($from));
            }
        } else {
            $mail->From = $noreplyaddress;
            $fromdetails = new \stdClass();
            $fromdetails->name = fullname($from);
            $fromdetails->url = preg_replace('#^https?://#', '', $CFG->wwwroot);
            $fromdetails->siteshortname = format_string($SITE->shortname);
            $fromstring = $fromdetails->name;
            if ($CFG->emailfromvia != EMAIL_VIA_NEVER) {
                $fromstring = get_string('emailvia', 'core', $fromdetails);
            }
            $mail->FromName = $fromstring;
            if (empty($replyto)) {
                $tempreplyto[] = array($noreplyaddress, get_string('noreplyname'));
            }
        }

        if (!empty($replyto)) {
            $tempreplyto[] = array($replyto, $replytoname);
        }

        $temprecipients[] = array($user->email, fullname($user));

        // Set word wrap.
        $mail->WordWrap = $wordwrapwidth;

        if (!empty($from->customheaders)) {
            // Add custom headers.
            if (is_array($from->customheaders)) {
                foreach ($from->customheaders as $customheader) {
                    $mail->addCustomHeader($customheader);
                }
            } else {
                $mail->addCustomHeader($from->customheaders);
            }
        }

        // If the X-PHP-Originating-Script email header is on then also add an additional
        // header with details of where exactly in moodle the email was triggered from,
        // either a call to message_send() or to email_to_user().
        if (ini_get('mail.add_x_header')) {

            $stack = debug_backtrace(false);
            $origin = $stack[0];

            foreach ($stack as $depth => $call) {
                if ($call['function'] == 'message_send') {
                    $origin = $call;
                }
            }

            $originheader = $CFG->wwwroot . ' => ' . gethostname() . ':'
                . str_replace($CFG->dirroot . '/', '', $origin['file']) . ':' . $origin['line'];
            $mail->addCustomHeader('X-Moodle-Originating-Script: ' . $originheader);
        }

        if (!empty($CFG->emailheaders)) {
            $headers = array_map('trim', explode("\n", $CFG->emailheaders));
            foreach ($headers as $header) {
                if (!empty($header)) {
                    $mail->addCustomHeader($header);
                }
            }
        }

        if (!empty($from->priority)) {
            $mail->Priority = $from->priority;
        }

        $renderer = $PAGE->get_renderer('core');
        $context = array(
            'sitefullname' => $SITE->fullname,
            'siteshortname' => $SITE->shortname,
            'sitewwwroot' => $CFG->wwwroot,
            'subject' => $subject,
            'prefix' => $CFG->emailsubjectprefix,
            'to' => $user->email,
            'toname' => fullname($user),
            'from' => $mail->From,
            'fromname' => $mail->FromName,
        );
        if (!empty($tempreplyto[0])) {
            $context['replyto'] = $tempreplyto[0][0];
            $context['replytoname'] = $tempreplyto[0][1];
        }
        if ($user->id > 0) {
            $context['touserid'] = $user->id;
            $context['tousername'] = $user->username;
        }

        if (!empty($user->mailformat) && $user->mailformat == 1) {
            // Only process html templates if the user preferences allow html email.

            if (!$messagehtml) {
                // If no html has been given, BUT there is an html wrapping template then
                // auto convert the text to html and then wrap it.
                $messagehtml = trim(text_to_html($messagetext));
            }
            $context['body'] = $messagehtml;
            $messagehtml = $renderer->render_from_template('core/email_html', $context);
        }

        $context['body'] = html_to_text(nl2br($messagetext));
        $mail->Subject = $renderer->render_from_template('core/email_subject', $context);
        $mail->FromName = $renderer->render_from_template('core/email_fromname', $context);
        $messagetext = $renderer->render_from_template('core/email_text', $context);

        // Autogenerate a MessageID if it's missing.
        if (empty($mail->MessageID)) {
            $mail->MessageID = generate_email_messageid();
        }

        if ($messagehtml && !empty($user->mailformat) && $user->mailformat == 1) {
            // Don't ever send HTML to users who don't want it.
            $mail->isHTML(true);
            $mail->Encoding = 'quoted-printable';
            $mail->Body = $messagehtml;
            $mail->AltBody = "\n$messagetext\n";
        } else {
            $mail->IsHTML(false);
            $mail->Body = "\n$messagetext\n";
        }

        if ($attachment && $attachname) {
            if (preg_match("~\\.\\.~", $attachment)) {
                // Security check for ".." in dir path.
                $supportuser = \core_user::get_support_user();
                $temprecipients[] = array($supportuser->email, fullname($supportuser, true));
                $mail->addStringAttachment('Error in attachment.  User attempted to attach a filename with a unsafe name.', 'error.txt', '8bit', 'text/plain');
            } else {
                require_once($CFG->libdir . '/filelib.php');
                $mimetype = mimeinfo('type', $attachname);

                // Before doing the comparison, make sure that the paths are correct (Windows uses slashes in the other direction).
                // The absolute (real) path is also fetched to ensure that comparisons to allowed paths are compared equally.
                $attachpath = str_replace('\\', '/', realpath($attachment));

                // Build an array of all filepaths from which attachments can be added (normalised slashes, absolute/real path).
                $allowedpaths = array_map(function (string $path): string {
                    return str_replace('\\', '/', realpath($path));
                }, [
                    $CFG->cachedir,
                    $CFG->dataroot,
                    $CFG->dirroot,
                    $CFG->localcachedir,
                    $CFG->tempdir,
                    $CFG->localrequestdir,
                ]);

                // Set addpath to true.
                $addpath = true;

                // Check if attachment includes one of the allowed paths.
                foreach (array_filter($allowedpaths) as $allowedpath) {
                    // Set addpath to false if the attachment includes one of the allowed paths.
                    if (strpos($attachpath, $allowedpath) === 0) {
                        $addpath = false;
                        break;
                    }
                }

                // If the attachment is a full path to a file in the multiple allowed paths, use it as is,
                // otherwise assume it is a relative path from the dataroot (for backwards compatibility reasons).
                if ($addpath == true) {
                    $attachment = $CFG->dataroot . '/' . $attachment;
                }

                $mail->addAttachment($attachment, $attachname, 'base64', $mimetype);
            }
        }

        // Check if the email should be sent in an other charset then the default UTF-8.
        if ((!empty($CFG->sitemailcharset) || !empty($CFG->allowusermailcharset))) {

            // Use the defined site mail charset or eventually the one preferred by the recipient.
            $charset = $CFG->sitemailcharset;
            if (!empty($CFG->allowusermailcharset)) {
                if ($useremailcharset = get_user_preferences('mailcharset', '0', $user->id)) {
                    $charset = $useremailcharset;
                }
            }

            // Convert all the necessary strings if the charset is supported.
            $charsets = get_list_of_charsets();
            unset($charsets['UTF-8']);
            if (in_array($charset, $charsets)) {
                $mail->CharSet = $charset;
                $mail->FromName = \core_text::convert($mail->FromName, 'utf-8', strtolower($charset));
                $mail->Subject = \core_text::convert($mail->Subject, 'utf-8', strtolower($charset));
                $mail->Body = \core_text::convert($mail->Body, 'utf-8', strtolower($charset));
                $mail->AltBody = \core_text::convert($mail->AltBody, 'utf-8', strtolower($charset));

                foreach ($temprecipients as $key => $values) {
                    $temprecipients[$key][1] = \core_text::convert($values[1], 'utf-8', strtolower($charset));
                }
                foreach ($tempreplyto as $key => $values) {
                    $tempreplyto[$key][1] = \core_text::convert($values[1], 'utf-8', strtolower($charset));
                }
            }
        }

        foreach ($temprecipients as $values) {
            $mail->addAddress($values[0], $values[1]);
        }
        foreach ($tempreplyto as $values) {
            $mail->addReplyTo($values[0], $values[1]);
        }

        if (!empty($CFG->emaildkimselector)) {
            $domain = substr(strrchr($mail->From, "@"), 1);
            $pempath = "{$CFG->dataroot}/dkim/{$domain}/{$CFG->emaildkimselector}.private";
            if (file_exists($pempath)) {
                $mail->DKIM_domain = $domain;
                $mail->DKIM_private = $pempath;
                $mail->DKIM_selector = $CFG->emaildkimselector;
                $mail->DKIM_identity = $mail->From;
            } else {
                debugging("Email DKIM selector chosen due to {$mail->From} but no certificate found at $pempath", DEBUG_DEVELOPER);
            }
        }

        if ($mail->send()) {
            set_send_count($user);
            if (!empty($mail->SMTPDebug)) {
                echo '</pre>';
            }
            return true;
        } else {
            // Trigger event for failing to send email.
            $event = \core\event\email_failed::create(array(
                'context' => \context_system::instance(),
                'userid' => $from->id,
                'relateduserid' => $user->id,
                'other' => array(
                    'subject' => $subject,
                    'message' => $messagetext,
                    'errorinfo' => $mail->ErrorInfo
                )
            ));
            $event->trigger();
            if (CLI_SCRIPT) {
                mtrace('Error: lib/moodlelib.php email_to_user(): ' . $mail->ErrorInfo);
            }
            if (!empty($mail->SMTPDebug)) {
                echo '</pre>';
            }
            return false;
        }
    }

}