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
 * Unit tests for the check and final scheduler.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise;

use plagiarism_plugin_uniwise;
use plagiarism_uniwise\local\activity\base as activity;
use plagiarism_uniwise\local\scheduler;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/uniwise/lib.php');
require_once(__DIR__ . '/api_mock_trait.php');
require_once(__DIR__ . '/fixtures/scheduler_test_activity.php');

/**
 * Tests for the scheduler.
 *
 * @covers \plagiarism_uniwise\local\scheduler
 */
#[\PHPUnit\Framework\Attributes\CoversClass(scheduler::class)]
final class scheduler_test extends \advanced_testcase {
    use api_mock_trait;

    /** @var \stdClass The course module. */
    private \stdClass $cm;

    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * Set up an assignment whose rules are controlled by the test.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->configure_api();
        set_config('originality_mod_assign', 1, 'plagiarism_uniwise');

        $course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $this->cm = get_coursemodule_from_id('assign', $assign->cmid, 0, false, MUST_EXIST);
        // Creating the module may already have saved its settings.
        $DB->delete_records('plagiarism_uniwise_settings', ['cm' => $this->cm->id]);
        $DB->insert_record('plagiarism_uniwise_settings', (object) [
            'cm' => $this->cm->id, 'enabled' => 1, 'student_report' => 0, 'submit_on' => 0, 'index_documents' => 1,
        ]);

        activity::override_for_tests('assign', scheduler_test_activity::class);
        scheduler_test_activity::$finaldue = 0;
        scheduler_test_activity::$texts = [];
        scheduler_test_activity::$checks = true;
    }

    /**
     * Restore the activity rules.
     */
    protected function tearDown(): void {
        activity::override_for_tests('assign', null);
        parent::tearDown();
    }

    /**
     * Get the student's item.
     *
     * @return \stdClass
     */
    private function item(): \stdClass {
        global $DB;
        $conditions = ['cm' => $this->cm->id, 'userid' => $this->student->id];
        return $DB->get_record('plagiarism_uniwise_items', $conditions, '*', MUST_EXIST);
    }

    /**
     * Get the record of a text.
     *
     * @param string $text The text.
     * @return \stdClass
     */
    private function record(string $text): \stdClass {
        global $DB;
        return $DB->get_record('plagiarism_uniwise_files', ['cm' => $this->cm->id, 'identifier' => sha1($text)], '*', MUST_EXIST);
    }

    /**
     * Whether a text has a record.
     *
     * @param string $text The text.
     * @return bool
     */
    private function has_record(string $text): bool {
        global $DB;
        return $DB->record_exists('plagiarism_uniwise_files', ['cm' => $this->cm->id, 'identifier' => sha1($text)]);
    }

    /**
     * Count the queued upload tasks.
     *
     * @return int
     */
    private function queued_uploads(): int {
        global $DB;
        return $DB->count_records('task_adhoc', ['classname' => '\\plagiarism_uniwise\\task\\submit_to_originality']);
    }

    /**
     * A change schedules a check 2 hours later and shows the content as scheduled, without uploading anything.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_change_schedules_check_without_uploading(): void {
        $now = time();
        scheduler_test_activity::$finaldue = $now + DAYSECS;
        scheduler_test_activity::$texts = ['Version one'];

        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now);

        $item = $this->item();
        $this->assertEquals($now + scheduler::WAIT, $item->timecheck);
        $this->assertEquals($now + DAYSECS, $item->timefinaldue);
        $this->assertEquals(0, $item->timefinal);
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_SCHEDULED, $this->record('Version one')->status);
        $this->assertEquals(0, $this->queued_uploads());
        $this->assertEquals($now + scheduler::WAIT, scheduler::next_due((int) $item->id));
    }

    /**
     * Changes while a check waits are folded: the check moves back and only the latest content is kept.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_changes_fold_into_one_check(): void {
        $now = time();
        scheduler_test_activity::$finaldue = $now + DAYSECS;
        scheduler_test_activity::$texts = ['Version one'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now - HOURSECS);

        scheduler_test_activity::$texts = ['Version two'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now);

        $this->assertEquals($now + scheduler::WAIT, $this->item()->timecheck);
        $this->assertFalse($this->has_record('Version one'));
        $this->assertTrue($this->has_record('Version two'));

        // Not due yet: nothing happens.
        $this->assertEquals(0, scheduler::process_due($now + scheduler::WAIT - 1));
        $this->assertEquals(0, $this->queued_uploads());

        // Due: one check of the latest version.
        $this->assertEquals(1, scheduler::process_due($now + scheduler::WAIT));
        $record = $this->record('Version two');
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_PENDING, $record->status);
        $this->assertEquals(0, $record->isfinal);
        $this->assertEquals(1, $this->queued_uploads());
        $this->assertEquals(0, $this->item()->timecheck);
    }

    /**
     * The content is read when the check goes out, not when it was scheduled.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_check_reads_content_at_send_time(): void {
        $now = time();
        scheduler_test_activity::$finaldue = $now + DAYSECS;
        scheduler_test_activity::$texts = ['Old text'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now);

        scheduler_test_activity::$texts = ['New text'];
        scheduler::process_due($now + scheduler::WAIT);

        $this->assertFalse($this->has_record('Old text'));
        $this->assertEquals(0, $this->record('New text')->isfinal);
        $this->assertEquals(1, $this->queued_uploads());
    }

    /**
     * The final is sent once, with indexing, and covers a check that was still waiting.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_final_sent_once_and_covers_waiting_check(): void {
        $now = time();
        scheduler_test_activity::$finaldue = $now + HOURSECS;
        scheduler_test_activity::$texts = ['Essay'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now);

        scheduler::process_due($now + HOURSECS);

        $item = $this->item();
        $this->assertEquals($now + HOURSECS, $item->timefinal);
        $this->assertEquals(0, $item->timecheck);
        $record = $this->record('Essay');
        $this->assertEquals(1, $record->isfinal);
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_PENDING, $record->status);
        $this->assertTrue(task\submit_to_originality::index_for($record));
        $this->assertEquals(1, $this->queued_uploads());

        // Nothing is due any more.
        $this->assertEquals(0, scheduler::process_due($now + 2 * DAYSECS));
        $this->assertEquals(1, $this->queued_uploads());
    }

    /**
     * After the final, changes are checks; the final is never sent again (index once).
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_changes_after_final_are_checks(): void {
        global $DB;
        $now = time();
        scheduler_test_activity::$finaldue = $now;
        scheduler_test_activity::$texts = ['Final text'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now - scheduler::WAIT);
        scheduler::process_due($now);
        $DB->set_field('plagiarism_uniwise_files', 'status', plagiarism_plugin_uniwise::STATUS_COMPLETE, []);

        // A reopened attempt after the final.
        scheduler_test_activity::$finaldue = $now + DAYSECS;
        scheduler_test_activity::$texts = ['Reopened text'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now + HOURSECS);
        $item = $this->item();
        $this->assertEquals($now + HOURSECS + scheduler::WAIT, $item->timecheck);
        $this->assertEquals($now, $item->timefinal);

        scheduler::process_due($now + 2 * DAYSECS);
        $record = $this->record('Reopened text');
        $this->assertEquals(0, $record->isfinal);
        $this->assertFalse(task\submit_to_originality::index_for($record));
        $this->assertEquals(1, $this->record('Final text')->isfinal);
        $this->assertEquals($now, $this->item()->timefinal);
    }

    /**
     * Content already checked is uploaded again as the final, and the check document is kept for deletion.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_checked_content_is_promoted_to_final(): void {
        global $DB;
        $now = time();
        scheduler_test_activity::$finaldue = $now + DAYSECS;
        scheduler_test_activity::$texts = ['Same text'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now);
        scheduler::process_due($now + scheduler::WAIT);

        // The check was uploaded and analysed.
        $record = $this->record('Same text');
        $DB->update_record('plagiarism_uniwise_files', (object) [
            'id' => $record->id, 'status' => plagiarism_plugin_uniwise::STATUS_COMPLETE, 'externalid' => '501', 'score' => 12,
        ]);

        scheduler::process_due($now + DAYSECS);

        $record = $this->record('Same text');
        $this->assertEquals(1, $record->isfinal);
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_PENDING, $record->status);
        $this->assertNull($record->externalid);
        $this->assertNull($record->score);
        $this->assertEquals('501', $record->oldexternalid);
        $this->assertEquals(1, $DB->count_records('plagiarism_uniwise_files', ['cm' => $this->cm->id]));
    }

    /**
     * A final is not sent while its record is being uploaded; the item is left for the next run.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_busy_record_is_left_for_next_run(): void {
        global $DB;
        $now = time();
        scheduler_test_activity::$finaldue = $now + DAYSECS;
        scheduler_test_activity::$texts = ['Busy text'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now);
        scheduler::process_due($now + scheduler::WAIT);
        $record = $this->record('Busy text');
        $DB->set_field('plagiarism_uniwise_files', 'status', plagiarism_plugin_uniwise::STATUS_SUBMITTED, ['id' => $record->id]);

        $lock = scheduler::get_lock('file_' . $record->id, 0);
        $this->assertNotFalse($lock);
        try {
            $this->assertFalse(scheduler::process_item((int) $this->item()->id, $now + DAYSECS));
        } finally {
            $lock->release();
        }
        $this->assertEquals(0, $this->item()->timefinal);
        $this->assertEquals(0, $this->record('Busy text')->isfinal);

        // Next run: the record is free.
        $this->assertTrue(scheduler::process_item((int) $this->item()->id, $now + DAYSECS));
        $this->assertEquals(1, $this->record('Busy text')->isfinal);
    }

    /**
     * When the final is due later than scheduled (for example an extension), it waits.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_final_waits_when_due_date_moves_later(): void {
        $now = time();
        scheduler_test_activity::$finaldue = $now;
        scheduler_test_activity::$texts = ['Text'];
        scheduler_test_activity::$checks = false;
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now - scheduler::WAIT);

        scheduler_test_activity::$finaldue = $now + DAYSECS;
        scheduler::process_due($now);

        $this->assertEquals(0, $this->item()->timefinal);
        $this->assertEquals($now + DAYSECS, $this->item()->timefinaldue);
        $this->assertEquals(0, $this->queued_uploads());
    }

    /**
     * Nothing submitted when the final is due (a draft): no final until the next change.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_no_final_without_content(): void {
        $now = time();
        scheduler_test_activity::$finaldue = $now;
        scheduler_test_activity::$checks = false;
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now - scheduler::WAIT);

        scheduler::process_due($now);

        $item = $this->item();
        $this->assertEquals(0, $item->timefinal);
        $this->assertEquals(0, $item->timefinaldue);
        $this->assertEquals(0, $this->queued_uploads());
    }

    /**
     * Without checks before the final (forums), a change only schedules the final.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_no_check_before_final_when_activity_has_none(): void {
        $now = time();
        scheduler_test_activity::$finaldue = $now + scheduler::WAIT;
        scheduler_test_activity::$texts = ['Post'];
        scheduler_test_activity::$checks = false;
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now);

        $this->assertEquals(0, $this->item()->timecheck);
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_SCHEDULED, $this->record('Post')->status);
    }

    /**
     * Items of an activity that is no longer enabled stop being scheduled.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_disabled_activity_stops_scheduling(): void {
        global $DB;
        $now = time();
        scheduler_test_activity::$finaldue = $now;
        scheduler_test_activity::$texts = ['Text'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now - scheduler::WAIT);
        $DB->set_field('plagiarism_uniwise_settings', 'enabled', 0, ['cm' => $this->cm->id]);

        scheduler::process_due($now);

        $item = $this->item();
        $this->assertEquals(0, $item->timecheck);
        $this->assertEquals(0, $item->timefinaldue);
        $this->assertEquals(0, $this->queued_uploads());
    }

    /**
     * Recomputing an activity's final due dates updates items that have no final yet.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_recompute_final_due(): void {
        $now = time();
        scheduler_test_activity::$finaldue = $now + DAYSECS;
        scheduler_test_activity::$texts = ['Text'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now);

        scheduler_test_activity::$finaldue = $now + HOURSECS;
        scheduler::recompute_final_due($this->cm);

        $this->assertEquals($now + HOURSECS, $this->item()->timefinaldue);
    }

    /**
     * Scheduled records are not re-queued as orphans by the scheduled task.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_scheduled_records_are_not_requeued_as_orphans(): void {
        global $DB;
        $now = time();
        scheduler_test_activity::$finaldue = $now + DAYSECS;
        scheduler_test_activity::$texts = ['Waiting text'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now);
        $DB->set_field('plagiarism_uniwise_files', 'timemodified', $now - HOURSECS, []);

        $this->queue_api_responses([]);
        ob_start();
        (new task\submit_files())->execute();
        ob_end_clean();

        $this->assertEquals(0, $this->queued_uploads());
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_SCHEDULED, $this->record('Waiting text')->status);
    }

    /**
     * The upload task waits when the record is locked, and does not upload records that are not pending.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_upload_task_respects_record_lock_and_status(): void {
        global $DB;
        scheduler_test_activity::$finaldue = time() + DAYSECS;
        scheduler_test_activity::$texts = ['Locked text'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, time());
        $record = $this->record('Locked text');

        // Scheduled records are never uploaded by the task.
        $task = new task\submit_to_originality();
        $task->set_custom_data(['record_id' => $record->id, 'attempt' => 1]);
        $this->expectOutputRegex('/not pending.*busy/s');
        $task->execute();

        $DB->set_field('plagiarism_uniwise_files', 'status', plagiarism_plugin_uniwise::STATUS_PENDING, ['id' => $record->id]);
        $lock = scheduler::get_lock('file_' . $record->id, 0);
        $this->assertNotFalse($lock);
        try {
            $task->execute();
        } finally {
            $lock->release();
        }
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_PENDING, $this->record('Locked text')->status);
        $this->assertEquals(1, $this->queued_uploads());
    }

    /**
     * Records sent straight away (the "on marking" path) keep the activity's index setting.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_records_sent_straight_away_are_indexed_per_setting(): void {
        global $DB;
        plagiarism_uniwise_submit_text('Marked text', (int) $this->cm->id, (int) $this->student->id);

        $record = $this->record('Marked text');
        $this->assertEquals(1, $record->isfinal);
        $this->assertEquals(0, $record->itemid);
        $this->assertTrue(task\submit_to_originality::index_for($record));

        $DB->set_field('plagiarism_uniwise_settings', 'index_documents', 0, ['cm' => $this->cm->id]);
        $this->assertFalse(task\submit_to_originality::index_for($record));
    }

    /**
     * A result fetched before the record became the final does not undo the promotion.
     *
     * A grading page reads the record, then searches the API; meanwhile the scheduler turns the check into the final.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_stale_result_does_not_undo_promotion_to_final(): void {
        global $DB;
        $now = time();
        scheduler_test_activity::$finaldue = $now + DAYSECS;
        scheduler_test_activity::$texts = ['Raced text'];
        scheduler::item_changed($this->cm, (int) $this->student->id, 0, $now);
        scheduler::process_due($now + scheduler::WAIT);
        $record = $this->record('Raced text');
        $DB->update_record('plagiarism_uniwise_files', (object) [
            'id' => $record->id, 'status' => plagiarism_plugin_uniwise::STATUS_SUBMITTED, 'externalid' => '801',
        ]);

        // The page reads the record, the scheduler promotes it, then the page saves the result it fetched.
        $stale = $this->record('Raced text');
        scheduler::process_due($now + DAYSECS);
        plagiarism_uniwise_update_from_document($stale, $this->api_document('801', 'complete', 0.5));
        plagiarism_uniwise_mark_document_missing($stale);

        $record = $this->record('Raced text');
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_PENDING, $record->status);
        $this->assertEquals(1, $record->isfinal);
        $this->assertNull($record->externalid);
        $this->assertNull($record->score);
        $this->assertEquals('801', $record->oldexternalid);
    }

    /**
     * Deleting a superseded check document keeps the record and clears its old ID.
     *
     * @covers \plagiarism_uniwise\local\scheduler
     */
    public function test_superseded_check_document_is_deleted_and_record_kept(): void {
        global $DB;
        $recordid = $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $this->cm->id, 'userid' => $this->student->id, 'identifier' => sha1('x'), 'filename' => 'onlinetext',
            'submissiontype' => 'onlinetext', 'externalid' => '702', 'oldexternalid' => '701', 'isfinal' => 1,
            'status' => plagiarism_plugin_uniwise::STATUS_SUBMITTED, 'attempts' => 1, 'timecreated' => time(),
            'timemodified' => time(),
        ]);
        plagiarism_uniwise_queue_external_delete('701', $recordid);

        \curl::mock_response('');
        $tasks = \core\task\manager::get_adhoc_tasks('\\plagiarism_uniwise\\task\\delete_from_originality');
        $this->assertCount(1, $tasks);
        $this->expectOutputRegex('/superseded check document 701 deleted/');
        reset($tasks)->execute();

        $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $recordid], '*', MUST_EXIST);
        $this->assertNull($record->oldexternalid);
        $this->assertEquals('702', $record->externalid);
    }
}
