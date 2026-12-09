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
 * Adhoc task to delete a document from the Originality API with exponential backoff retry.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise\task;

/**
 * Adhoc task: delete a document from the external Originality service.
 *
 * Custom data expected:
 *   - external_id: string  (the external document ID)
 *   - record_id:   int     (plagiarism_uniwise_files.id, for local cleanup)
 *   - attempt:     int     (current attempt number, starts at 1)
 */
class delete_from_originality extends \core\task\adhoc_task {
    /** @var int Maximum number of retry attempts. */
    private const MAX_ATTEMPTS = 5;

    /**
     * Execute the task.
     */
    public function execute(): void {
        global $DB;

        $data = $this->get_custom_data();
        $externalid = $data->external_id ?? '';
        $recordid = (int) ($data->record_id ?? 0);
        $attempt = (int) ($data->attempt ?? 1);
        // A superseded check document: the local record belongs to the final and is kept.
        $superseded = !empty($data->superseded);

        if ($superseded) {
            $this->delete_superseded((string) $externalid, $recordid, $attempt);
            return;
        }

        if (empty($externalid)) {
            // No external ID — just delete the local record.
            if ($recordid > 0) {
                $DB->delete_records('plagiarism_uniwise_files', ['id' => $recordid]);
            }
            mtrace("Originality delete task: no external ID, local record {$recordid} cleaned up.");
            return;
        }

        try {
            $client = \plagiarism_uniwise\api_client::create();
            $client->delete_document($externalid);

            // Success — delete the local record.
            if ($recordid > 0) {
                $DB->delete_records('plagiarism_uniwise_files', ['id' => $recordid]);
            }

            mtrace("Originality delete task: document {$externalid} deleted on attempt {$attempt}.");
        } catch (\Exception $e) {
            if ($attempt >= self::MAX_ATTEMPTS) {
                // Give up — mark the record as delete_failed so admin can retry.
                if ($recordid > 0 && $DB->record_exists('plagiarism_uniwise_files', ['id' => $recordid])) {
                    $update = new \stdClass();
                    $update->id = $recordid;
                    $update->status = 4; // Delete_failed.
                    $update->errorresponse = $e->getMessage();
                    $update->timemodified = time();
                    $DB->update_record('plagiarism_uniwise_files', $update);
                }
                mtrace("Originality delete task: document {$externalid} failed after {$attempt} attempts: "
                    . $e->getMessage() . ". Record marked as delete_failed.");
            } else {
                // Schedule retry with exponential backoff: 30s, 120s, 480s, 1920s.
                $delay = 30 * pow(4, $attempt - 1);
                $task = new self();
                $task->set_custom_data([
                    'external_id' => $externalid,
                    'record_id' => $recordid,
                    'attempt' => $attempt + 1,
                ]);
                $task->set_next_run_time(time() + $delay);
                \core\task\manager::queue_adhoc_task($task);

                mtrace("Originality delete task: document {$externalid} failed on attempt {$attempt}, "
                    . "retrying in {$delay}s: " . $e->getMessage());
            }
        }
    }

    /**
     * Delete a check document that was replaced by the final, keeping the local record.
     *
     * The document was never indexed, so a slow or failed delete does not affect any report.
     *
     * @param string $externalid The document ID.
     * @param int $recordid The record that referenced it, or 0.
     * @param int $attempt Current attempt number.
     */
    private function delete_superseded(string $externalid, int $recordid, int $attempt): void {
        global $DB;

        if ($externalid === '') {
            return;
        }
        try {
            \plagiarism_uniwise\api_client::create()->delete_document($externalid);
        } catch (\plagiarism_uniwise\api_exception $e) {
            if (!$e->is_not_found()) {
                $this->retry_superseded($externalid, $recordid, $attempt, $e);
                return;
            }
        } catch (\Exception $e) {
            $this->retry_superseded($externalid, $recordid, $attempt, $e);
            return;
        }

        if ($recordid > 0) {
            $DB->set_field_select(
                'plagiarism_uniwise_files',
                'oldexternalid',
                null,
                'id = :id AND oldexternalid = :externalid',
                ['id' => $recordid, 'externalid' => $externalid]
            );
        }
        mtrace("Originality delete task: superseded check document {$externalid} deleted.");
    }

    /**
     * Retry deleting a superseded check document with backoff, or give up after the maximum number of attempts.
     *
     * @param string $externalid The document ID.
     * @param int $recordid The record that referenced it, or 0.
     * @param int $attempt Current attempt number.
     * @param \Exception $e The error.
     */
    private function retry_superseded(string $externalid, int $recordid, int $attempt, \Exception $e): void {
        if ($attempt >= self::MAX_ATTEMPTS) {
            // The record keeps the ID in oldexternalid, so the document can still be found and removed.
            mtrace("Originality delete task: superseded check document {$externalid} could not be deleted: " . $e->getMessage());
            return;
        }
        $delay = 30 * pow(4, $attempt - 1);
        $task = new self();
        $task->set_custom_data([
            'external_id' => $externalid,
            'record_id' => $recordid,
            'attempt' => $attempt + 1,
            'superseded' => true,
        ]);
        $task->set_next_run_time(time() + $delay);
        \core\task\manager::queue_adhoc_task($task);
    }
}
