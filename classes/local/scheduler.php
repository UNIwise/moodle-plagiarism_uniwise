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
 * Schedules checks and finals per item and sends them when they are due.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise\local;

use plagiarism_plugin_uniwise;
use plagiarism_uniwise\local\activity\base as activity;

/**
 * Schedules checks and finals per item and sends them when they are due.
 *
 * - A check is uploaded with index=false: it gets a report but nothing can match it later.
 * - The final is uploaded with the activity's index setting, at most once per item.
 * - Nothing is uploaded earlier than WAIT after the change that produced it.
 * - Content is read from Moodle when the upload goes out, so changes made while waiting are folded in.
 *
 * Item rows are only changed under an item lock, and a record is only changed under its record lock, which the
 * upload task also holds while uploading. So an event, the scheduler and an upload never overwrite each other.
 */
class scheduler {
    /** @var int Minimum time between a change and the upload it produces. */
    public const WAIT = 2 * HOURSECS;

    /** @var int Seconds an event waits for an item lock held by the scheduler. */
    private const EVENT_LOCK_TIMEOUT = 10;

    /** @var int Maximum number of items processed per scheduled task run. */
    private const BATCH = 200;

    /**
     * Record a change to an item: schedule a check and (re)compute when its final is due.
     *
     * @param \stdClass $cm The course module (with modname and instance).
     * @param int $userid The author.
     * @param int $objectid Forum post ID, or 0 when the item is the student's work in the activity.
     * @param int|null $time Time of the change (defaults to now).
     */
    public static function item_changed(\stdClass $cm, int $userid, int $objectid = 0, ?int $time = null): void {
        global $DB;

        $activity = activity::for_cm($cm);
        if ($activity === null || $userid <= 0) {
            return;
        }
        $time = $time ?? time();

        $lock = self::get_lock(self::item_resource((int) $cm->id, $userid, $objectid), self::EVENT_LOCK_TIMEOUT);
        try {
            $item = self::get_or_create_item((int) $cm->id, $userid, $objectid, $time);
            $item->timechanged = max((int) $item->timechanged, $time);
            if (!empty($item->timefinal) || $activity->checks_before_final()) {
                // A later change pushes a waiting check back, so changes in quick succession fold into one.
                $item->timecheck = $time + self::WAIT;
            }
            if (empty($item->timefinal)) {
                $item->timefinaldue = $activity->final_due($item);
            }
            $item->timemodified = time();
            $DB->update_record('plagiarism_uniwise_items', $item);

            self::mark_scheduled($item, $activity->content($item));
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
        self::defer_refresh((int) $item->id);
    }

    /** @var array<int, bool> Items whose scheduled records are refreshed at the end of the request. */
    private static array $deferred = [];

    /**
     * Refresh an item's scheduled records again at the end of the request.
     *
     * Some activities trigger their event before saving the new content (the assignment online text does), so the
     * records shown as scheduled are checked again once the request is done. What is uploaded is not affected:
     * the content is always read again when the upload goes out.
     *
     * @param int $itemid The item ID.
     */
    private static function defer_refresh(int $itemid): void {
        if (empty(self::$deferred)) {
            \core_shutdown_manager::register_function([self::class, 'refresh_deferred']);
        }
        self::$deferred[$itemid] = true;
    }

    /**
     * Refresh the scheduled records of the items changed in this request.
     */
    public static function refresh_deferred(): void {
        global $DB;

        $itemids = array_keys(self::$deferred);
        self::$deferred = [];
        foreach ($itemids as $itemid) {
            $item = $DB->get_record('plagiarism_uniwise_items', ['id' => $itemid]);
            $cm = $item ? get_coursemodule_from_id('', (int) $item->cm) : false;
            $activity = $cm ? activity::for_cm($cm) : null;
            if (!$item || $activity === null) {
                continue;
            }
            $lock = self::get_lock(self::item_resource((int) $item->cm, (int) $item->userid, (int) $item->objectid), 0);
            if (!$lock) {
                continue; // Being processed; the scheduler reads the content itself.
            }
            try {
                $item = $DB->get_record('plagiarism_uniwise_items', ['id' => $itemid]);
                if ($item) {
                    self::mark_scheduled($item, $activity->content($item));
                }
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * Recompute when the finals of an activity's items are due, for example after its dates changed.
     *
     * @param \stdClass $cm The course module (with modname and instance).
     */
    public static function recompute_final_due(\stdClass $cm): void {
        global $DB;

        $activity = activity::for_cm($cm);
        if ($activity === null) {
            return;
        }
        $conditions = ['cm' => $cm->id, 'timefinal' => 0];
        $items = $DB->get_records('plagiarism_uniwise_items', $conditions, 'id', 'id, cm, userid, objectid');
        foreach ($items as $item) {
            $lock = self::get_lock(self::item_resource((int) $item->cm, (int) $item->userid, (int) $item->objectid), 0);
            if (!$lock) {
                continue; // The scheduler is processing the item and recomputes it itself.
            }
            try {
                $item = $DB->get_record('plagiarism_uniwise_items', ['id' => $item->id]);
                if ($item && empty($item->timefinal)) {
                    $DB->update_record('plagiarism_uniwise_items', (object) [
                        'id' => $item->id,
                        'timefinaldue' => $activity->final_due($item),
                        'timemodified' => time(),
                    ]);
                }
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * The submission period of an activity ended now, earlier than its dates said (a workshop phase switch):
     * finals not sent yet are due 2 hours from now at the latest.
     *
     * @param \stdClass $cm The course module.
     * @param int|null $time When the period ended (defaults to now).
     */
    public static function period_ended(\stdClass $cm, ?int $time = null): void {
        global $DB;

        $due = ($time ?? time()) + self::WAIT;
        $conditions = ['cm' => $cm->id, 'timefinal' => 0];
        $items = $DB->get_records('plagiarism_uniwise_items', $conditions, 'id', 'id, cm, userid, objectid');
        foreach ($items as $item) {
            $lock = self::get_lock(self::item_resource((int) $item->cm, (int) $item->userid, (int) $item->objectid), 0);
            if (!$lock) {
                continue;
            }
            try {
                $item = $DB->get_record('plagiarism_uniwise_items', ['id' => $item->id]);
                if ($item && empty($item->timefinal) && (empty($item->timefinaldue) || $item->timefinaldue > $due)) {
                    self::update_item($item, ['timefinaldue' => $due]);
                }
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * Send the checks and finals that are due. Called by the scheduled task.
     *
     * @param int|null $now Current time (defaults to now).
     * @return int Number of items processed.
     */
    public static function process_due(?int $now = null): int {
        global $DB;

        $now = $now ?? time();
        $ids = $DB->get_fieldset_sql(
            "SELECT id
               FROM {plagiarism_uniwise_items}
              WHERE (timecheck > 0 AND timecheck <= :now1)
                 OR (timefinal = 0 AND timefinaldue > 0 AND timefinaldue <= :now2)
           ORDER BY id",
            ['now1' => $now, 'now2' => $now],
            0,
            self::BATCH
        );

        $processed = 0;
        foreach ($ids as $id) {
            if (self::process_item((int) $id, $now)) {
                $processed++;
            }
        }
        return $processed;
    }

    /**
     * Send what is due for one item.
     *
     * @param int $itemid The plagiarism_uniwise_items ID.
     * @param int $now Current time.
     * @return bool False if the item was busy and is left for the next run.
     */
    public static function process_item(int $itemid, int $now): bool {
        global $DB;

        $item = $DB->get_record('plagiarism_uniwise_items', ['id' => $itemid]);
        if (!$item) {
            return false;
        }
        $lock = self::get_lock(self::item_resource((int) $item->cm, (int) $item->userid, (int) $item->objectid), 0);
        if (!$lock) {
            return false;
        }

        try {
            // Read again under the lock: an event may have changed the item since.
            $item = $DB->get_record('plagiarism_uniwise_items', ['id' => $itemid]);
            if (!$item) {
                return false;
            }
            $cm = get_coursemodule_from_id('', (int) $item->cm);
            $activity = $cm ? activity::for_cm($cm) : null;
            if (!$cm || $activity === null || !self::is_enabled($cm)) {
                // Nothing can be sent for this activity any more; stop scheduling it.
                self::update_item($item, ['timecheck' => 0, 'timefinaldue' => 0]);
                return true;
            }

            $finalpending = empty($item->timefinal) && $item->timefinaldue > 0 && $item->timefinaldue <= $now;
            if ($finalpending) {
                // Dates can change after the item was scheduled, for example an extension granted later.
                $due = $activity->final_due($item);
                if ($due === 0 || $due > $now) {
                    self::update_item($item, ['timefinaldue' => $due]);
                    $finalpending = false;
                }
            }

            if ($finalpending) {
                $content = $activity->content($item);
                if (empty($content)) {
                    // Nothing submitted (for example a draft): no final until the next change schedules one.
                    self::update_item($item, ['timefinaldue' => 0]);
                } else {
                    if (!self::send($item, $content, true)) {
                        return false;
                    }
                    // The final reads the current content, so a check that was waiting is covered by it.
                    self::update_item($item, ['timefinal' => $now, 'timecheck' => 0]);
                }
                self::delete_stale_scheduled($item, $content);
                return true;
            }

            if ($item->timecheck > 0 && $item->timecheck <= $now) {
                $content = $activity->content($item);
                if (!empty($content) && !self::send($item, $content, false)) {
                    return false;
                }
                self::update_item($item, ['timecheck' => 0]);
                self::delete_stale_scheduled($item, $content);
            }
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Delete the items of an activity, optionally only those of one user.
     *
     * @param int $cmid Course module ID.
     * @param int|null $userid User ID, or null for all users.
     */
    public static function delete_items(int $cmid, ?int $userid = null): void {
        global $DB;

        $conditions = ['cm' => $cmid];
        if ($userid !== null) {
            $conditions['userid'] = $userid;
        }
        $DB->delete_records('plagiarism_uniwise_items', $conditions);
    }

    /**
     * When the next upload of an item is due, for display.
     *
     * @param int $itemid The plagiarism_uniwise_items ID.
     * @return int Timestamp, or 0 if nothing is scheduled.
     */
    public static function next_due(int $itemid): int {
        global $DB;

        $item = $DB->get_record('plagiarism_uniwise_items', ['id' => $itemid], 'id, timecheck, timefinaldue, timefinal');
        if (!$item) {
            return 0;
        }
        $times = [];
        if ($item->timecheck > 0) {
            $times[] = (int) $item->timecheck;
        }
        if (empty($item->timefinal) && $item->timefinaldue > 0) {
            $times[] = (int) $item->timefinaldue;
        }
        return $times ? min($times) : 0;
    }

    /**
     * Queue uploads for an item's content.
     *
     * A text or file already sent as a check is sent again as the final; the check document is deleted afterwards.
     * Content already uploaded in the same mode is not sent again.
     *
     * @param \stdClass $item The item.
     * @param string[][] $content The content to send.
     * @param bool $final True for the final, false for a check.
     * @return bool False if a record is being uploaded right now; nothing is changed then.
     */
    private static function send(\stdClass $item, array $content, bool $final): bool {
        global $DB;

        // Lock every existing record first, so the content is either sent completely or not at all.
        $records = [];
        $locks = [];
        try {
            foreach ($content as $piece) {
                $record = self::find_record($item, $piece['identifier']);
                if ($record) {
                    $lock = self::get_lock('file_' . $record->id, 0);
                    if (!$lock) {
                        return false;
                    }
                    $locks[] = $lock;
                    // Read again under the lock: an upload may have finished since.
                    $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $record->id]);
                }
                $records[] = [$piece, $record ?: null];
            }

            foreach ($records as [$piece, $record]) {
                self::send_piece($item, $piece, $record, $final);
            }
            return true;
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * Queue the upload of one text or file. The caller holds the record lock.
     *
     * @param \stdClass $item The item.
     * @param string[] $piece The text or file.
     * @param \stdClass|null $record Its existing record.
     * @param bool $final True for the final, false for a check.
     */
    private static function send_piece(\stdClass $item, array $piece, ?\stdClass $record, bool $final): void {
        global $DB;

        $now = time();
        if ($record === null) {
            $record = self::new_record($item, $piece, plagiarism_plugin_uniwise::STATUS_PENDING, $final);
            $record->id = $DB->insert_record('plagiarism_uniwise_files', $record);
            self::queue_upload((int) $record->id);
            return;
        }

        $status = (int) $record->status;
        $uploaded = in_array($status, [
            plagiarism_plugin_uniwise::STATUS_PENDING,
            plagiarism_plugin_uniwise::STATUS_SUBMITTED,
            plagiarism_plugin_uniwise::STATUS_COMPLETE,
            plagiarism_plugin_uniwise::STATUS_PRELIMINARY,
        ], true);

        if ($status === plagiarism_plugin_uniwise::STATUS_DELETE_FAILED) {
            return; // Being removed; never upload it again.
        }
        if ($uploaded && (!$final || !empty($record->isfinal))) {
            return; // This content was already sent in this mode (or as the final, which supersedes a check).
        }

        $update = (object) [
            'id' => $record->id,
            'itemid' => $item->id,
            'isfinal' => $final ? 1 : 0,
            'status' => plagiarism_plugin_uniwise::STATUS_PENDING,
            'attempts' => 0,
            'errorresponse' => null,
            'timemodified' => $now,
        ];
        if ($uploaded && !empty($record->externalid)) {
            // A check becomes the final: upload it again and delete the check document once the final is in.
            if (!empty($record->oldexternalid)) {
                plagiarism_uniwise_queue_external_delete((string) $record->externalid);
            } else {
                $update->oldexternalid = $record->externalid;
            }
            $update->externalid = null;
            $update->score = null;
            $update->reporturl = null;
        }
        $DB->update_record('plagiarism_uniwise_files', $update);
        self::queue_upload((int) $record->id);
    }

    /**
     * Create scheduled records for content that has none yet, so the status can be shown while waiting.
     *
     * @param \stdClass $item The item.
     * @param string[][] $content Its current content.
     */
    private static function mark_scheduled(\stdClass $item, array $content): void {
        global $DB;

        if (empty($item->timecheck) && (!empty($item->timefinal) || empty($item->timefinaldue))) {
            return; // Nothing is going to be sent.
        }
        foreach ($content as $piece) {
            if (!self::find_record($item, $piece['identifier'])) {
                $DB->insert_record(
                    'plagiarism_uniwise_files',
                    self::new_record($item, $piece, plagiarism_plugin_uniwise::STATUS_SCHEDULED, false)
                );
            }
        }
        self::delete_stale_scheduled($item, $content);
    }

    /**
     * Delete scheduled records of an item whose content is no longer current. They were never uploaded.
     *
     * @param \stdClass $item The item.
     * @param string[][] $content Its current content.
     */
    private static function delete_stale_scheduled(\stdClass $item, array $content): void {
        global $DB;

        $params = ['itemid' => $item->id, 'status' => plagiarism_plugin_uniwise::STATUS_SCHEDULED];
        $where = 'itemid = :itemid AND status = :status';
        $current = array_column($content, 'identifier');
        if ($current) {
            [$notin, $inparams] = $DB->get_in_or_equal($current, SQL_PARAMS_NAMED, 'ident', false);
            $where .= ' AND identifier ' . $notin;
            $params += $inparams;
        }
        $DB->delete_records_select('plagiarism_uniwise_files', $where, $params);
    }

    /**
     * Find the record of a text or file, as get_links() would.
     *
     * @param \stdClass $item The item.
     * @param string $identifier Content identifier.
     * @return \stdClass|null
     */
    private static function find_record(\stdClass $item, string $identifier): ?\stdClass {
        global $DB;

        $records = $DB->get_records(
            'plagiarism_uniwise_files',
            ['cm' => $item->cm, 'userid' => $item->userid, 'identifier' => $identifier],
            'id DESC',
            '*',
            0,
            1
        );
        return reset($records) ?: null;
    }

    /**
     * Build a new record for a text or file of an item.
     *
     * @param \stdClass $item The item.
     * @param string[] $piece The text or file.
     * @param int $status Initial status.
     * @param bool $final True for the final, false for a check.
     * @return \stdClass
     */
    private static function new_record(\stdClass $item, array $piece, int $status, bool $final): \stdClass {
        $now = time();
        return (object) [
            'cm' => $item->cm,
            'userid' => $item->userid,
            'identifier' => $piece['identifier'],
            'filename' => $piece['filename'],
            'submissiontype' => $piece['type'],
            'status' => $status,
            'attempts' => 0,
            'itemid' => $item->id,
            'isfinal' => $final ? 1 : 0,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
    }

    /**
     * Queue the adhoc task that uploads a record.
     *
     * @param int $recordid The plagiarism_uniwise_files ID.
     */
    private static function queue_upload(int $recordid): void {
        $task = new \plagiarism_uniwise\task\submit_to_originality();
        $task->set_custom_data(['record_id' => $recordid, 'attempt' => 1]);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Get an item, creating it if it does not exist yet.
     *
     * @param int $cmid Course module ID.
     * @param int $userid The author.
     * @param int $objectid Forum post ID or 0.
     * @param int $time Time of the change.
     * @return \stdClass
     */
    private static function get_or_create_item(int $cmid, int $userid, int $objectid, int $time): \stdClass {
        global $DB;

        $conditions = ['cm' => $cmid, 'userid' => $userid, 'objectid' => $objectid];
        $item = $DB->get_record('plagiarism_uniwise_items', $conditions);
        if ($item) {
            return $item;
        }
        $item = (object) ($conditions + [
            'timechanged' => $time,
            'timecheck' => 0,
            'timefinaldue' => 0,
            'timefinal' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        try {
            $item->id = $DB->insert_record('plagiarism_uniwise_items', $item);
        } catch (\dml_write_exception $e) {
            // Created at the same moment by another request (unique index); use that one.
            $item = $DB->get_record('plagiarism_uniwise_items', $conditions, '*', MUST_EXIST);
        }
        return $item;
    }

    /**
     * Update fields of an item (in place and in the database).
     *
     * @param \stdClass $item The item.
     * @param int[] $fields Fields to set.
     */
    private static function update_item(\stdClass $item, array $fields): void {
        global $DB;

        foreach ($fields as $field => $value) {
            $item->$field = $value;
        }
        $DB->update_record('plagiarism_uniwise_items', (object) (['id' => $item->id, 'timemodified' => time()] + $fields));
    }

    /**
     * Whether the plugin is in use and enabled for the activity.
     *
     * @param \stdClass $cm The course module.
     * @return bool
     */
    private static function is_enabled(\stdClass $cm): bool {
        global $DB;

        if (empty(get_config('plagiarism_uniwise', 'originality_use'))) {
            return false;
        }
        if (!plagiarism_plugin_uniwise::is_module_supported($cm->modname)) {
            return false;
        }
        $settings = $DB->get_record('plagiarism_uniwise_settings', ['cm' => $cm->id], 'enabled, submit_on');
        if (!$settings || empty($settings->enabled)) {
            return false;
        }
        // Assignments set to "On student marking" are sent when graded, not scheduled.
        return !($cm->modname === 'assign' && !empty($settings->submit_on));
    }

    /**
     * Lock resource name of an item.
     *
     * @param int $cmid Course module ID.
     * @param int $userid The author.
     * @param int $objectid Forum post ID or 0.
     * @return string
     */
    private static function item_resource(int $cmid, int $userid, int $objectid): string {
        return "item_{$cmid}_{$userid}_{$objectid}";
    }

    /**
     * Get a plugin lock.
     *
     * @param string $resource Resource name.
     * @param int $timeout Seconds to wait.
     * @return \core\lock\lock|false
     */
    public static function get_lock(string $resource, int $timeout) {
        // One factory per process: a lock held by this process is then also refused to it, as to any other.
        static $factory = null;
        $factory = $factory ?? \core\lock\lock_config::get_lock_factory('plagiarism_uniwise');
        return $factory->get_lock($resource, $timeout, 10 * MINSECS);
    }
}
