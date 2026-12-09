<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * lib.php - Contains Plagiarism plugin specific functions called by Modules.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/lib.php');

/**
 * Plagiarism plugin class for the UNIwise Originality service.
 */
class plagiarism_plugin_uniwise extends plagiarism_plugin {
    /** @var int Waiting to be uploaded. */
    public const STATUS_PENDING = 0;

    /** @var int Uploaded and being analysed. */
    public const STATUS_SUBMITTED = 1;

    /** @var int Final result available. */
    public const STATUS_COMPLETE = 2;

    /** @var int Upload or analysis failed, or the document no longer exists in Originality. */
    public const STATUS_ERROR = 3;

    /** @var int Deleting the document from Originality failed. */
    public const STATUS_DELETE_FAILED = 4;

    /**
     * @var int Result available but not final: for 24 hours after analysis the score can still change
     * as documents processed at the same time are compared with it. Shown as complete, but polled until final.
     */
    public const STATUS_PRELIMINARY = 5;

    /** @var int Waiting for its check or final to be due; not uploaded yet. */
    public const STATUS_SCHEDULED = 6;

    /** @var int Maximum number of documents missing from a search that are looked up one by one per request. */
    private const MAX_MISSING_LOOKUPS = 5;

    /**
     * @var array<int, array{documents: array<string, array<string, mixed>>, complete: bool}> Search results per course
     * module: 'documents' keyed by ID and whether the search was 'complete'.
     */
    private static $searchcache = [];

    /** @var int Number of documents looked up one by one in this request. */
    private static $missinglookups = 0;

    /**
     * Hook to allow plagiarism specific information to be displayed beside a submission.
     *
     * @param mixed[] $linkarray Contains all relevant information for the plugin to generate a link.
     * @return string
     */
    public function get_links($linkarray) {
        global $DB;

        $cmid = static::get_cmid_from_linkarray($linkarray);
        $userid = (int) ($linkarray['userid'] ?? 0);

        if (empty($cmid) || empty($userid)) {
            return '';
        }

        // Check plugin is enabled for this activity.
        $modsettings = $DB->get_record('plagiarism_uniwise_settings', ['cm' => $cmid]);
        if (empty($modsettings) || empty($modsettings->enabled)) {
            return '';
        }

        // Determine the identifier to look up.
        $identifier = '';
        if (!empty($linkarray['file'])) {
            $identifier = $linkarray['file']->get_contenthash();
        } else if (!empty($linkarray['content'])) {
            $identifier = sha1($linkarray['content']);
        }

        if (empty($identifier)) {
            return '';
        }

        $filerecord = $DB->get_record('plagiarism_uniwise_files', [
            'cm' => $cmid,
            'userid' => $userid,
            'identifier' => $identifier,
        ]);

        if (!$filerecord instanceof stdClass) {
            return '';
        }

        // Refresh the local record from the API. When the API cannot be reached, the stored status is shown.
        if (!empty($filerecord->externalid)) {
            $search = self::search_activity_documents($cmid);
            $document = $search['documents'][$filerecord->externalid] ?? null;
            if ($document === null && $search['complete']) {
                // The search worked but did not return this document, so it may have been deleted from Originality.
                $document = self::lookup_missing_document($filerecord);
            }
            if ($document !== null) {
                plagiarism_uniwise_update_from_document($filerecord, $document);
            }
        }

        if (!static::can_user_view_report($cmid, $userid)) {
            return '';
        }

        return self::render_status($filerecord);
    }

    /**
     * Fetch all documents of a course module from the API, once per request.
     *
     * Grading pages call get_links() for every submission, so the documents are searched once and cached.
     *
     * @param int $cmid Course module ID.
     * @return array{documents: array<string, array<string, mixed>>, complete: bool} 'documents' keyed by document ID,
     *     and 'complete' (false if the search failed or was cut short).
     */
    private static function search_activity_documents(int $cmid): array {
        if (isset(self::$searchcache[$cmid])) {
            return self::$searchcache[$cmid];
        }

        $result = ['documents' => [], 'complete' => false];
        try {
            $response = \plagiarism_uniwise\api_client::create()->search_documents('moodle_cm_id', (string) $cmid);
            foreach ($response['documents'] as $doc) {
                $docid = (string) ($doc['documentId'] ?? $doc['id'] ?? '');
                if ($docid !== '') {
                    $result['documents'][$docid] = $doc;
                }
            }
            $result['complete'] = empty($response['hasMore']);
        } catch (\Exception $e) {
            // The API is unavailable; the stored status of each record is shown instead.
            $result = ['documents' => [], 'complete' => false];
        }

        self::$searchcache[$cmid] = $result;
        return $result;
    }

    /**
     * Look up a document that a successful search did not return.
     *
     * If the API says it does not exist, the record is marked as an error so no dead report link is shown.
     * Only a few documents are looked up per request, so a misbehaving search cannot slow pages down.
     *
     * @param stdClass $filerecord The plagiarism_uniwise_files record (updated in place if the document is missing).
     * @return array<string, mixed>|null The document, or null if it is missing or could not be fetched.
     */
    private static function lookup_missing_document(stdClass $filerecord): ?array {
        $hasresult = [self::STATUS_SUBMITTED, self::STATUS_COMPLETE, self::STATUS_PRELIMINARY];
        if (!in_array((int) $filerecord->status, $hasresult) || self::$missinglookups >= self::MAX_MISSING_LOOKUPS) {
            return null;
        }
        self::$missinglookups++;

        try {
            return \plagiarism_uniwise\api_client::create()->get_submission_status($filerecord->externalid);
        } catch (\plagiarism_uniwise\api_exception $e) {
            if ($e->is_not_found()) {
                plagiarism_uniwise_mark_document_missing($filerecord);
            }
        } catch (\Exception $e) {
            // The API is unavailable; the stored status is shown instead.
            return null;
        }
        return null;
    }

    /**
     * Forget the API results cached for the current request.
     *
     * Unit tests run many requests in one process, so they clear this between tests.
     */
    public static function reset_request_cache(): void {
        self::$searchcache = [];
        self::$missinglookups = 0;
    }

    /**
     * Render the status block shown beside a submission.
     *
     * @param stdClass $filerecord The plagiarism_uniwise_files record.
     * @return string HTML.
     */
    private static function render_status(stdClass $filerecord): string {
        $status = (int) $filerecord->status;
        if ($status === self::STATUS_SCHEDULED) {
            return html_writer::div(
                html_writer::span(self::scheduled_text($filerecord), 'plagiarism-uniwise-status plagiarism-uniwise-scheduled'),
                'plagiarism-uniwise'
            );
        }
        $statuskey = match ($status) {
            self::STATUS_SUBMITTED => 'status_submitted',
            // A preliminary result is shown as complete; it is only tracked separately so its score keeps being refreshed.
            self::STATUS_COMPLETE, self::STATUS_PRELIMINARY => 'status_complete',
            self::STATUS_ERROR => 'status_error',
            self::STATUS_DELETE_FAILED => 'status_delete_failed',
            default => 'status_pending',
        };
        $hasresult = $status === self::STATUS_COMPLETE || $status === self::STATUS_PRELIMINARY;

        $lines = [];
        // The report page fetches a fresh viewer link from the API, so link to it whenever there is a result.
        if ($hasresult && !empty($filerecord->externalid)) {
            $lines[] = html_writer::link(
                new moodle_url('/plagiarism/uniwise/report.php', ['id' => $filerecord->id]),
                get_string('viewreport', 'plagiarism_uniwise'),
                ['target' => '_blank', 'class' => 'plagiarism-uniwise-report']
            );
        }
        $lines[] = html_writer::span(
            get_string('status', 'plagiarism_uniwise', get_string($statuskey, 'plagiarism_uniwise')),
            'plagiarism-uniwise-status plagiarism-uniwise-' . str_replace('status_', '', $statuskey)
        );
        if ($hasresult && $filerecord->score !== null) {
            $lines[] = html_writer::span(
                get_string('similarity', 'plagiarism_uniwise', (int) $filerecord->score),
                'plagiarism-uniwise-score'
            );
        }
        // Scheduled items have checks and one final; say which report this is. Records sent straight away have no label.
        if (!empty($filerecord->itemid)) {
            $type = !empty($filerecord->isfinal) ? 'final' : 'check';
            $lines[] = html_writer::span(
                get_string('reporttype', 'plagiarism_uniwise', get_string('reporttype_' . $type, 'plagiarism_uniwise')),
                'plagiarism-uniwise-type plagiarism-uniwise-type-' . $type,
                ['title' => get_string('reporttype_' . $type . '_help', 'plagiarism_uniwise')]
            );
        }

        // A block element keeps the status off the line of the text it is shown next to.
        return html_writer::div(implode(html_writer::empty_tag('br'), $lines), 'plagiarism-uniwise');
    }

    /**
     * Describe when a scheduled record will be sent.
     *
     * @param stdClass $filerecord The plagiarism_uniwise_files record.
     * @return string
     */
    private static function scheduled_text(stdClass $filerecord): string {
        $due = empty($filerecord->itemid) ? 0 : \plagiarism_uniwise\local\scheduler::next_due((int) $filerecord->itemid);
        if ($due === 0) {
            return get_string('status', 'plagiarism_uniwise', get_string('status_pending', 'plagiarism_uniwise'));
        }
        $time = userdate($due, get_string('strftimedatetimeshort', 'langconfig'));
        return get_string('status_scheduled', 'plagiarism_uniwise', $time);
    }

    /**
     * Save plagiarism specific settings from a module settings page.
     *
     * Not named save_form_elements() as Moodle emits a deprecation notice when that is overridden.
     *
     * @param stdClass $data Data from an mform submission.
     */
    public function save_activity_settings(stdClass $data): void {
        global $DB;
        if (!isset($data->coursemodule)) {
            return;
        }
        $cmid = $data->coursemodule;
        $enabled = isset($data->originality_enabled) ? (int) $data->originality_enabled : 0;
        $studentreport = isset($data->originality_student_report) ? (int) $data->originality_student_report : 0;
        $submiton = isset($data->originality_submit_on) ? (int) $data->originality_submit_on : 0;
        $indexdocuments = isset($data->originality_index_documents) ? (int) $data->originality_index_documents : 0;

        if ($record = $DB->get_record('plagiarism_uniwise_settings', ['cm' => $cmid])) {
            $record->enabled = $enabled;
            $record->student_report = $studentreport;
            $record->submit_on = $submiton;
            $record->index_documents = $indexdocuments;
            $DB->update_record('plagiarism_uniwise_settings', $record);
        } else {
            $record = new stdClass();
            $record->cm = $cmid;
            $record->enabled = $enabled;
            $record->student_report = $studentreport;
            $record->submit_on = $submiton;
            $record->index_documents = $indexdocuments;
            $DB->insert_record('plagiarism_uniwise_settings', $record);
        }
    }

    /**
     * Add the plugin's settings to an activity settings form.
     *
     * @param MoodleQuickForm $mform The activity settings form.
     * @param context $context The current context.
     * @param string $modulename Name of the module, e.g. 'assign' or 'mod_assign'.
     */
    public function get_form_elements_module(MoodleQuickForm $mform, context $context, string $modulename = ''): void {
        global $DB;

        $plagiarismsettings = (array) get_config('plagiarism_uniwise');
        if (empty($plagiarismsettings['originality_use'])) {
            return;
        }

        // Check if originiality is enabled for this activity type.
        if (!static::is_module_supported($modulename, $plagiarismsettings)) {
            return;
        }

        $cmid = optional_param('update', 0, PARAM_INT);

        $mform->addElement('header', 'originalitydesc', get_string('pluginname', 'plagiarism_uniwise'));
        $mform->addElement('checkbox', 'originality_enabled', get_string('originality_enable', 'plagiarism_uniwise'));

        // Only show student report option if it is enabled globally.
        if (!empty($plagiarismsettings['originality_student_report'])) {
            $mform->addElement(
                'checkbox',
                'originality_student_report',
                get_string('allow_student_report_activity', 'plagiarism_uniwise')
            );
            $mform->addHelpButton('originality_student_report', 'allow_student_report_activity', 'plagiarism_uniwise');
            $mform->disabledIf('originality_student_report', 'originality_enabled');
        }

        // Submission timing (only assignments can defer submission until marking).
        if (preg_replace('/^mod_/', '', $modulename) === 'assign') {
            $submitonoptions = [
                0 => get_string('submit_on_upload', 'plagiarism_uniwise'),
                1 => get_string('submit_on_marking', 'plagiarism_uniwise'),
            ];
            $mform->addElement(
                'select',
                'originality_submit_on',
                get_string('submit_on', 'plagiarism_uniwise'),
                $submitonoptions
            );
            $mform->addHelpButton('originality_submit_on', 'submit_on', 'plagiarism_uniwise');
            $mform->setDefault('originality_submit_on', (int) ($plagiarismsettings['originality_submit_on'] ?? 0));
            $mform->disabledIf('originality_submit_on', 'originality_enabled');
        }

        // Indexing (defaults to the global plugin setting, can be overridden per activity).
        $mform->addElement(
            'checkbox',
            'originality_index_documents',
            get_string('index_documents', 'plagiarism_uniwise')
        );
        $mform->addHelpButton('originality_index_documents', 'index_documents', 'plagiarism_uniwise');
        $mform->setDefault('originality_index_documents', (int) ($plagiarismsettings['originality_index_documents'] ?? 0));
        $mform->disabledIf('originality_index_documents', 'originality_enabled');

        if ($cmid && $record = $DB->get_record('plagiarism_uniwise_settings', ['cm' => $cmid])) {
            $mform->setDefault('originality_enabled', $record->enabled);
            if (isset($record->student_report)) {
                $mform->setDefault('originality_student_report', $record->student_report);
            }
            if (isset($record->submit_on)) {
                $mform->setDefault('originality_submit_on', $record->submit_on);
            }
            if (isset($record->index_documents)) {
                $mform->setDefault('originality_index_documents', $record->index_documents);
            }
        }
    }

    /**
     * hook to allow a disclosure to be printed notifying users what will happen with their submission
     * @param int $cmid - course module id
     * @return string
     */
    public function print_disclosure($cmid) {
        global $DB, $OUTPUT;

        $plagiarismsettings = (array) get_config('plagiarism_uniwise');
        if (empty($plagiarismsettings['originality_use'])) {
            return '';
        }

        // Check if originality is enabled for this specific activity.
        $modsettings = $DB->get_record('plagiarism_uniwise_settings', ['cm' => $cmid]);
        if (empty($modsettings) || empty($modsettings->enabled)) {
            return '';
        }

        $output = '';
        if (!empty($plagiarismsettings['originality_student_disclosure'])) {
            $output .= $OUTPUT->box_start('generalbox boxaligncenter', 'intro');
            $formatoptions = new stdClass();
            $formatoptions->noclean = true;
            // FORMAT_MOODLE is defined as a string, but format_text() is documented to take an int.
            $output .= format_text($plagiarismsettings['originality_student_disclosure'], (int) FORMAT_MOODLE, $formatoptions);
            $output .= $OUTPUT->box_end();
        }
        return $output;
    }

    /**
     * Check whether the current user is allowed to view the report for a given course module and file owner.
     *
     * Teachers/managers always see reports (via viewreport capability).
     * Students see reports only if global + per-activity student_report settings are both enabled.
     *
     * @param int $cmid Course module ID.
     * @param int $fileuserid The user who owns the submission.
     * @return bool
     */
    public static function can_user_view_report(int $cmid, int $fileuserid): bool {
        global $DB, $USER;

        $context = \context_module::instance($cmid, IGNORE_MISSING);
        if (!$context) {
            return false;
        }

        // Users with the viewreport capability (teachers/managers) always see reports.
        if (has_capability('plagiarism/uniwise:viewreport', $context)) {
            return true;
        }

        // For the submitting student: check global + per-activity settings.
        if ((int) $USER->id !== (int) $fileuserid) {
            return false;
        }

        $globalsettings = (array) get_config('plagiarism_uniwise');
        if (empty($globalsettings['originality_student_report'])) {
            return false;
        }

        $modsettings = $DB->get_record('plagiarism_uniwise_settings', ['cm' => $cmid]);
        if (empty($modsettings) || empty($modsettings->student_report)) {
            return false;
        }

        return true;
    }

    /**
     * List of activity modules that support plagiarism checking.
     */
    public const SUPPORTED_MODULES = ['assign', 'forum', 'workshop', 'quiz'];

    /**
     * Check if a module type is supported and enabled in global settings.
     *
     * @param string $modulename Module name (e.g. 'assign', 'mod_assign').
     * @param mixed[]|null $settings Global plugin settings (loaded if null).
     * @return bool
     */
    public static function is_module_supported(string $modulename, ?array $settings = null): bool {
        // Normalise: strip 'mod_' prefix if present.
        $modulename = preg_replace('/^mod_/', '', $modulename);

        if (!in_array($modulename, static::SUPPORTED_MODULES)) {
            return false;
        }

        if ($settings === null) {
            $settings = (array) get_config('plagiarism_uniwise');
        }

        $key = 'originality_mod_' . $modulename;
        return !empty($settings[$key]);
    }

    /**
     * Get the course module ID from a plagiarism_get_links() link array.
     *
     * Most activities pass 'cmid', but the essay question renderer only passes 'context' (a context ID).
     *
     * @param mixed[] $linkarray The link array.
     * @return int Course module ID, or 0 if it cannot be determined.
     */
    public static function get_cmid_from_linkarray(array $linkarray): int {
        if (!empty($linkarray['cmid'])) {
            return (int) $linkarray['cmid'];
        }
        if (empty($linkarray['context'])) {
            return 0;
        }

        $context = $linkarray['context'] instanceof \core\context
            ? $linkarray['context']
            : \core\context::instance_by_id((int) $linkarray['context'], IGNORE_MISSING);
        if (!$context instanceof \core\context || $context->contextlevel != CONTEXT_MODULE) {
            return 0;
        }
        return (int) $context->instanceid;
    }

    /**
     * Get the module name (e.g. 'assign') for a given course module ID.
     *
     * @param int $cmid
     * @return string Module name or empty string if not found.
     */
    public static function get_module_name(int $cmid): string {
        global $DB;
        $sql = "SELECT m.name FROM {modules} m
                  JOIN {course_modules} cm ON cm.module = m.id
                 WHERE cm.id = :cmid";
        return $DB->get_field_sql($sql, ['cmid' => $cmid]) ?: '';
    }
}

/**
 * Update a plagiarism_uniwise_files record from a document returned by the Originality API.
 *
 * The record is saved only when its status, score or error changed, so grading pages do not write a row per
 * submission on every view. The viewer link changes on every API call and is only stored when none is stored yet.
 *
 * @param stdClass $record The record to update (changed in place).
 * @param mixed[] $document The document from the API.
 */
function plagiarism_uniwise_update_from_document(stdClass $record, array $document): void {
    $changes = [];
    switch ($document['status'] ?? '') {
        case 'complete':
            $changes['status'] = plagiarism_plugin_uniwise::STATUS_COMPLETE;
            break;
        case 'available':
            $changes['status'] = plagiarism_plugin_uniwise::STATUS_PRELIMINARY;
            break;
        case 'failed':
            $changes['status'] = plagiarism_plugin_uniwise::STATUS_ERROR;
            $changes['errorresponse'] = $document['detail'] ?? get_string('externalprocessingfailed', 'plagiarism_uniwise');
            break;
        case 'in_progress':
            $changes['status'] = plagiarism_plugin_uniwise::STATUS_SUBMITTED;
            break;
    }

    $resultstatuses = [plagiarism_plugin_uniwise::STATUS_COMPLETE, plagiarism_plugin_uniwise::STATUS_PRELIMINARY];
    $hasresult = in_array($changes['status'] ?? null, $resultstatuses, true);
    if ($hasresult) {
        $changes['errorresponse'] = null;
        if (isset($document['result']['score'])) {
            $changes['score'] = (int) round($document['result']['score'] * 100);
        }
    }

    $update = [];
    foreach ($changes as $field => $value) {
        if ($record->$field === null ? $value !== null : (string) $record->$field !== (string) $value) {
            $update[$field] = $value;
        }
    }
    if ($hasresult && empty($record->reporturl) && !empty($document['result']['viewerLink'])) {
        $update['reporturl'] = $document['result']['viewerLink'];
    }

    if ($update) {
        $update['timemodified'] = time();
        plagiarism_uniwise_update_result($record, $update);
    }
}

/**
 * Save result fields of a record, only if it still refers to the same document.
 *
 * The record was read before a slow API call. Meanwhile the scheduler may have turned a check into the final
 * (clearing externalid and queueing a new upload); writing the stale row back would undo that. So only the given
 * fields are written, and only while the record still has the document ID the result belongs to.
 *
 * @param stdClass $record The record as read (changed in place when the update applies).
 * @param mixed[] $fields Fields to set.
 */
function plagiarism_uniwise_update_result(stdClass $record, array $fields): void {
    global $DB;

    if (empty($record->externalid)) {
        return;
    }
    $sets = [];
    $params = [];
    foreach ($fields as $field => $value) {
        $sets[] = "$field = :set_$field";
        $params['set_' . $field] = $value;
    }
    $params['id'] = $record->id;
    $params['externalid'] = $record->externalid;
    $DB->execute(
        'UPDATE {plagiarism_uniwise_files} SET ' . implode(', ', $sets) . ' WHERE id = :id AND externalid = :externalid',
        $params
    );
    // Keep the caller's copy in line with what is stored, if the row was not replaced meanwhile.
    $current = $DB->get_record('plagiarism_uniwise_files', ['id' => $record->id]);
    if ($current) {
        foreach ((array) $current as $field => $value) {
            $record->$field = $value;
        }
    }
}

/**
 * Mark a record whose document no longer exists in Originality, for example because it was deleted there.
 *
 * It is shown as an error and listed on the failed tasks page, where it can be submitted again.
 *
 * @param stdClass $record The plagiarism_uniwise_files record (changed in place).
 */
function plagiarism_uniwise_mark_document_missing(stdClass $record): void {
    plagiarism_uniwise_update_result($record, [
        'status' => plagiarism_plugin_uniwise::STATUS_ERROR,
        'errorresponse' => get_string('documentmissing', 'plagiarism_uniwise'),
        'reporturl' => null,
        'timemodified' => time(),
    ]);
}

/**
 * Submit a stored file to the external plagiarism service and record it in the database.
 *
 * @param \stored_file $file The file to submit.
 * @param int $cmid The course module ID.
 * @param int $userid The user who submitted the file.
 */
function plagiarism_uniwise_submit_file(\stored_file $file, int $cmid, int $userid): void {
    global $DB;

    $identifier = $file->get_contenthash();
    $now = time();

    // Avoid duplicate submissions.
    $existing = $DB->get_record('plagiarism_uniwise_files', [
        'cm' => $cmid,
        'userid' => $userid,
        'identifier' => $identifier,
    ]);
    if ($existing && (int) $existing->status !== 3) {
        // Already submitted or processing — skip unless it was an error.
        return;
    }

    // Create or reuse the database record.
    $record = $existing ?: new \stdClass();
    $record->cm = $cmid;
    $record->userid = $userid;
    $record->identifier = $identifier;
    $record->filename = $file->get_filename();
    $record->submissiontype = 'file';
    // Sent straight away, with the activity's index setting.
    $record->isfinal = 1;
    $record->status = 0; // Pending.
    $record->timemodified = $now;

    if (empty($existing)) {
        $record->timecreated = $now;
        $record->attempts = 0;
        $record->id = $DB->insert_record('plagiarism_uniwise_files', $record);
    } else {
        $DB->update_record('plagiarism_uniwise_files', $record);
    }

    // Queue an adhoc task to submit the file in the background with retry.
    $task = new \plagiarism_uniwise\task\submit_to_originality();
    $task->set_custom_data([
        'record_id' => $record->id,
        'attempt' => 1,
    ]);
    \core\task\manager::queue_adhoc_task($task);
}

/**
 * Submit online text content to the external plagiarism service.
 *
 * @param string $content The text content to submit.
 * @param int $cmid The course module ID.
 * @param int $userid The user who submitted the content.
 */
function plagiarism_uniwise_submit_text(string $content, int $cmid, int $userid): void {
    global $DB;

    $identifier = sha1($content);
    $now = time();

    $existing = $DB->get_record('plagiarism_uniwise_files', [
        'cm' => $cmid,
        'userid' => $userid,
        'identifier' => $identifier,
    ]);
    if ($existing && (int) $existing->status !== 3) {
        return;
    }

    $record = $existing ?: new \stdClass();
    $record->cm = $cmid;
    $record->userid = $userid;
    $record->identifier = $identifier;
    $record->filename = 'onlinetext';
    $record->submissiontype = 'onlinetext';
    // Sent straight away, with the activity's index setting.
    $record->isfinal = 1;
    $record->status = 0;
    $record->timemodified = $now;

    if (empty($existing)) {
        $record->timecreated = $now;
        $record->attempts = 0;
        $record->id = $DB->insert_record('plagiarism_uniwise_files', $record);
    } else {
        $DB->update_record('plagiarism_uniwise_files', $record);
    }

    // Queue an adhoc task to submit the text in the background with retry.
    $task = new \plagiarism_uniwise\task\submit_to_originality();
    $task->set_custom_data([
        'record_id' => $record->id,
        'attempt' => 1,
    ]);
    \core\task\manager::queue_adhoc_task($task);
}

/**
 * Queue deletion of a document from the external service; the local record is removed once it succeeds.
 *
 * @param \stdClass $record The plagiarism_uniwise_files record (needs id and externalid; oldexternalid if set).
 */
function plagiarism_uniwise_queue_delete(\stdClass $record): void {
    // A check document replaced by the final may still exist until its own deletion succeeded.
    if (!empty($record->oldexternalid)) {
        plagiarism_uniwise_queue_external_delete((string) $record->oldexternalid);
    }

    $task = new \plagiarism_uniwise\task\delete_from_originality();
    $task->set_custom_data([
        'external_id' => $record->externalid ?? '',
        'record_id' => $record->id,
        'attempt' => 1,
    ]);
    \core\task\manager::queue_adhoc_task($task);
}

/**
 * Queue deletion of a check document that was replaced by the final. The local record is kept.
 *
 * @param string $externalid The document ID.
 * @param int $recordid The record whose oldexternalid holds the ID, or 0.
 */
function plagiarism_uniwise_queue_external_delete(string $externalid, int $recordid = 0): void {
    $task = new \plagiarism_uniwise\task\delete_from_originality();
    $task->set_custom_data([
        'external_id' => $externalid,
        'record_id' => $recordid,
        'attempt' => 1,
        'superseded' => true,
    ]);
    \core\task\manager::queue_adhoc_task($task);
}

/**
 * Callback to add plagiarism form elements to module settings forms.
 * Used by Moodle 4.2+ plugin callback system.
 *
 * @param moodleform_mod $formwrapper The form wrapper.
 * @param MoodleQuickForm $mform The form.
 */
function plagiarism_uniwise_coursemodule_standard_elements(moodleform_mod $formwrapper, MoodleQuickForm $mform): void {
    $plugin = new plagiarism_plugin_uniwise();
    $context = $formwrapper->get_context();
    $plugin->get_form_elements_module($mform, $context, $formwrapper->get_current()->modulename ?? '');
}

/**
 * Callback to save plagiarism form data after module edit.
 * Used by Moodle 4.2+ plugin callback system.
 *
 * @param stdClass $data The form data.
 * @param stdClass $course The course object.
 * @return stdClass The (possibly modified) data.
 */
function plagiarism_uniwise_coursemodule_edit_post_actions(stdClass $data, stdClass $course): stdClass {
    $plugin = new plagiarism_plugin_uniwise();
    $plugin->save_activity_settings($data);
    return $data;
}
