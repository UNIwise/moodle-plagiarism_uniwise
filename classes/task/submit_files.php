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
 * Scheduled task to process pending plagiarism submissions and poll for results.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise\task;

/**
 * Scheduled task to poll the external service for submission results.
 */
class submit_files extends \core\task\scheduled_task {
    /**
     * Return the name of the task.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('submittask', 'plagiarism_uniwise');
    }

    /**
     * Execute the task.
     */
    public function execute(): void {
        global $DB, $CFG;

        $config = get_config('plagiarism_uniwise');
        if (empty($config->originality_use)) {
            return;
        }

        require_once($CFG->dirroot . '/plagiarism/uniwise/lib.php');

        // Queue the checks and finals that are due. The uploads themselves run as adhoc tasks.
        $processed = \plagiarism_uniwise\local\scheduler::process_due();
        if ($processed > 0) {
            mtrace("Originality: Processed {$processed} scheduled item(s).");
        }

        try {
            $client = \plagiarism_uniwise\api_client::create();
        } catch (\Exception $e) {
            mtrace('Originality: Cannot create API client - ' . $e->getMessage());
            return;
        }

        // Poll for results on submitted files (status = 1).
        $this->poll_submitted_results($DB, $client);

        // Re-queue orphaned pending records that have no adhoc task waiting.
        $this->requeue_orphaned_pending($DB);
    }

    /**
     * Re-queue adhoc tasks for pending records (status = 0) that have been
     * stuck for more than 5 minutes and have no queued adhoc task.
     *
     * @param \moodle_database $DB
     */
    private function requeue_orphaned_pending(\moodle_database $DB): void {
        $cutoff = time() - 300; // At least 5 minutes old.

        $records = $DB->get_records_select(
            'plagiarism_uniwise_files',
            "status = :status AND timemodified < :cutoff",
            ['status' => 0, 'cutoff' => $cutoff],
            'timemodified ASC',
            '*',
            0,
            100
        );

        if (empty($records)) {
            return;
        }

        // Get record IDs that already have a queued adhoc task to avoid duplicates.
        $queued = $DB->get_records_select(
            'task_adhoc',
            "classname = :classname",
            ['classname' => '\\plagiarism_uniwise\\task\\submit_to_originality'],
            '',
            'id, customdata'
        );
        $queuedids = [];
        foreach ($queued as $task) {
            $data = json_decode($task->customdata);
            if (!empty($data->record_id)) {
                $queuedids[(int) $data->record_id] = true;
            }
        }

        foreach ($records as $record) {
            if (isset($queuedids[(int) $record->id])) {
                continue;
            }

            $attempt = ((int) ($record->attempts ?? 0)) + 1;
            $task = new submit_to_originality();
            $task->set_custom_data([
                'record_id' => $record->id,
                'attempt' => $attempt,
            ]);
            \core\task\manager::queue_adhoc_task($task);

            mtrace("Originality: Re-queued orphaned record {$record->id} (attempt {$attempt}).");
        }
    }

    /** @var int Seconds between checks of a preliminary result, which can change for 24 hours after analysis. */
    private const PRELIMINARY_POLL_INTERVAL = 6 * HOURSECS;

    /**
     * Poll the external service for results on submitted files and on preliminary results.
     *
     * @param \moodle_database $DB
     * @param \plagiarism_uniwise\api_client $client
     */
    private function poll_submitted_results(\moodle_database $DB, \plagiarism_uniwise\api_client $client): void {
        $records = $DB->get_records_select(
            'plagiarism_uniwise_files',
            "externalid IS NOT NULL AND externalid != ''
             AND (status = :submitted OR (status = :preliminary AND timemodified < :recheck))",
            [
                'submitted' => \plagiarism_plugin_uniwise::STATUS_SUBMITTED,
                'preliminary' => \plagiarism_plugin_uniwise::STATUS_PRELIMINARY,
                'recheck' => time() - self::PRELIMINARY_POLL_INTERVAL,
            ],
            'timemodified ASC',
            '*',
            0,
            200
        );

        foreach ($records as $record) {
            try {
                $result = $client->get_submission_status($record->externalid);
                plagiarism_uniwise_update_from_document($record, $result);

                if ((int) $record->status === \plagiarism_plugin_uniwise::STATUS_COMPLETE) {
                    mtrace("Originality: Result received for {$record->id}, score: {$record->score}%.");
                } else if ((int) $record->status === \plagiarism_plugin_uniwise::STATUS_PRELIMINARY) {
                    mtrace("Originality: Preliminary result for {$record->id}, score: {$record->score}%.");
                } else if ((int) $record->status === \plagiarism_plugin_uniwise::STATUS_ERROR) {
                    mtrace("Originality: External error for {$record->id}: {$record->errorresponse}");
                }
            } catch (\plagiarism_uniwise\api_exception $e) {
                if ($e->is_not_found()) {
                    plagiarism_uniwise_mark_document_missing($record);
                    mtrace("Originality: Document {$record->externalid} for {$record->id} no longer exists.");
                    continue;
                }
                mtrace("Originality: Poll failed for {$record->id}: " . $e->getMessage());
            } catch (\Exception $e) {
                mtrace("Originality: Poll failed for {$record->id}: " . $e->getMessage());
            }

            // Move the record to the back of the queue so records still waiting do not starve the rest.
            $DB->set_field('plagiarism_uniwise_files', 'timemodified', time(), ['id' => $record->id]);
        }
    }
}
