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
 * Adhoc task to submit a file to the Originality API with exponential backoff retry.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise\task;

/**
 * Adhoc task: submit a file or text to the external Originality service.
 *
 * Custom data expected:
 *   - record_id: int  (plagiarism_uniwise_files.id)
 *   - attempt:   int  (current attempt number, starts at 1)
 */
class submit_to_originality extends \core\task\adhoc_task {
    /** @var int Maximum number of retry attempts. */
    private const MAX_ATTEMPTS = 5;

    /** @var int Seconds to wait when another process holds the record. */
    private const BUSY_DELAY = 60;

    /**
     * Execute the task.
     */
    public function execute(): void {
        global $DB, $CFG;

        require_once($CFG->dirroot . '/plagiarism/uniwise/lib.php');

        $data = $this->get_custom_data();
        $recordid = (int) $data->record_id;
        $attempt = (int) ($data->attempt ?? 1);

        // The scheduler changes a record (for example turns a check into the final) only under this lock,
        // so it is held from reading the record until the result is saved.
        $lock = \plagiarism_uniwise\local\scheduler::get_lock('file_' . $recordid, 0);
        if (!$lock) {
            $this->requeue($recordid, $attempt, self::BUSY_DELAY);
            mtrace("Originality submit task: record {$recordid} is busy, trying again in " . self::BUSY_DELAY . "s.");
            return;
        }

        try {
            $this->submit($recordid, $attempt);
        } finally {
            $lock->release();
        }
    }

    /**
     * Upload a record. The caller holds the record lock.
     *
     * @param int $recordid The plagiarism_uniwise_files ID.
     * @param int $attempt Current attempt number.
     */
    private function submit(int $recordid, int $attempt): void {
        global $DB;

        $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $recordid]);
        if (!$record) {
            mtrace("Originality submit task: record {$recordid} not found, skipping.");
            return;
        }

        // Only pending records are uploaded: anything else was already submitted, is scheduled for later,
        // or is being deleted.
        if ((int) $record->status !== \plagiarism_plugin_uniwise::STATUS_PENDING) {
            mtrace("Originality submit task: record {$recordid} already submitted/complete or not pending, skipping.");
            return;
        }

        try {
            $client = \plagiarism_uniwise\api_client::create();

            $index = self::index_for($record);

            if ($record->submissiontype === 'onlinetext') {
                $response = $this->submit_onlinetext($client, $record, $index);
            } else {
                $response = $this->submit_file_record($DB, $client, $record, $index);
            }

            $update = (object) [
                'id' => $record->id,
                'externalid' => (string) ($response['documentId'] ?? ''),
                'status' => \plagiarism_plugin_uniwise::STATUS_SUBMITTED,
                'attempts' => $attempt,
                'errorresponse' => null,
                'timemodified' => time(),
            ];
            $DB->update_record('plagiarism_uniwise_files', $update);

            // The check document this final replaces was never indexed, so deleting it later is safe.
            if (!empty($record->oldexternalid)) {
                plagiarism_uniwise_queue_external_delete((string) $record->oldexternalid, $recordid);
            }

            mtrace("Originality submit task: record {$recordid} submitted successfully on attempt {$attempt}.");
        } catch (\Exception $e) {
            $update = (object) [
                'id' => $record->id,
                'attempts' => $attempt,
                'errorresponse' => $e->getMessage(),
                'timemodified' => time(),
            ];

            if ($attempt >= self::MAX_ATTEMPTS) {
                $update->status = \plagiarism_plugin_uniwise::STATUS_ERROR;
                $DB->update_record('plagiarism_uniwise_files', $update);
                mtrace("Originality submit task: record {$recordid} failed after {$attempt} attempts: " . $e->getMessage());
            } else {
                // Still pending, will retry with exponential backoff: 30s, 120s, 480s, 1920s.
                $DB->update_record('plagiarism_uniwise_files', $update);
                $delay = 30 * pow(4, $attempt - 1);
                $this->requeue($recordid, $attempt + 1, $delay);
                mtrace("Originality submit task: record {$recordid} failed on attempt {$attempt}, retrying in {$delay}s.");
            }
        }
    }

    /**
     * Queue this task again for a record.
     *
     * @param int $recordid The plagiarism_uniwise_files ID.
     * @param int $attempt The attempt number of the next run.
     * @param int $delay Seconds to wait.
     */
    private function requeue(int $recordid, int $attempt, int $delay): void {
        $task = new self();
        $task->set_custom_data([
            'record_id' => $recordid,
            'attempt' => $attempt,
        ]);
        $task->set_next_run_time(time() + $delay);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Whether a record is uploaded with indexing on.
     *
     * Checks are never indexed, so nothing can match them later. The final follows the activity setting.
     *
     * @param \stdClass $record The plagiarism_uniwise_files record.
     * @return bool
     */
    public static function index_for(\stdClass $record): bool {
        return !empty($record->isfinal) && self::should_index((int) $record->cm);
    }

    /**
     * Determine whether documents for a course module should be indexed.
     *
     * Uses the per-activity setting when available, otherwise falls back to the
     * global plugin default.
     *
     * @param int $cmid The course module ID.
     * @return bool
     */
    private static function should_index(int $cmid): bool {
        global $DB;

        $modsettings = $DB->get_record('plagiarism_uniwise_settings', ['cm' => $cmid]);
        if ($modsettings !== false && isset($modsettings->index_documents)) {
            return (bool) $modsettings->index_documents;
        }

        return (bool) get_config('plagiarism_uniwise', 'originality_index_documents');
    }

    /**
     * Submit a file record to the external service.
     *
     * @param \moodle_database $DB
     * @param \plagiarism_uniwise\api_client $client
     * @param \stdClass $record The plagiarism_uniwise_files record.
     * @param bool $index Whether the document should be indexed by the service.
     * @return array<string, mixed> The API response.
     * @throws \moodle_exception If the file cannot be found or submitted.
     */
    private function submit_file_record(
        \moodle_database $DB,
        \plagiarism_uniwise\api_client $client,
        \stdClass $record,
        bool $index = false
    ): array {
        $fs = get_file_storage();
        $cm = get_coursemodule_from_id('', (int) $record->cm);
        if (!$cm) {
            throw new \moodle_exception(
                'apierror',
                'plagiarism_uniwise',
                '',
                "Course module {$record->cm} not found for record {$record->id}."
            );
        }
        $context = \context_module::instance($cm->id, IGNORE_MISSING);
        if (!$context) {
            throw new \moodle_exception(
                'apierror',
                'plagiarism_uniwise',
                '',
                "Context not found for cm {$record->cm}."
            );
        }

        // Search for the file across all areas within this module context.
        $files = $DB->get_records_select(
            'files',
            'contenthash = :hash AND contextid = :ctx AND filename != :dot',
            ['hash' => $record->identifier, 'ctx' => $context->id, 'dot' => '.'],
            '',
            '*',
            0,
            1
        );

        $filerecord = reset($files);
        if (!$filerecord) {
            throw new \moodle_exception(
                'apierror',
                'plagiarism_uniwise',
                '',
                "Cannot find file with hash {$record->identifier} for record {$record->id}."
            );
        }

        $file = $fs->get_file_by_id($filerecord->id);
        if (!$file || $file->is_directory()) {
            throw new \moodle_exception(
                'apierror',
                'plagiarism_uniwise',
                '',
                "File not valid for record {$record->id}."
            );
        }

        return $client->submit_file($file, (int) $record->cm, (int) $record->userid, $index);
    }

    /**
     * Submit online text content (assignment text, forum post, workshop submission or quiz essay).
     *
     * @param \plagiarism_uniwise\api_client $client
     * @param \stdClass $record The plagiarism_uniwise_files record.
     * @param bool $index Whether the document should be indexed by the service.
     * @return array<string, mixed> The API response.
     * @throws \moodle_exception If the text content cannot be found or submitted.
     */
    private function submit_onlinetext(
        \plagiarism_uniwise\api_client $client,
        \stdClass $record,
        bool $index = false
    ): array {
        $cm = get_coursemodule_from_id('', (int) $record->cm);
        if (!$cm) {
            throw new \moodle_exception(
                'apierror',
                'plagiarism_uniwise',
                '',
                "Course module {$record->cm} not found for record {$record->id}."
            );
        }

        $text = \plagiarism_uniwise\onlinetext_finder::find($cm, (int) $record->userid, $record->identifier);
        if ($text === null || $text === '') {
            throw new \moodle_exception(
                'apierror',
                'plagiarism_uniwise',
                '',
                "Online text not found for record {$record->id}."
            );
        }

        return $client->submit_text($text, (int) $record->cm, (int) $record->userid, $index);
    }
}
