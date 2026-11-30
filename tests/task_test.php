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
 * Unit tests for the plagiarism_uniwise adhoc and scheduled tasks.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/uniwise/lib.php');
require_once(__DIR__ . '/api_mock_trait.php');

/**
 * Tests for the task classes.
 *
 * @covers \plagiarism_uniwise\task\submit_to_originality
 * @covers \plagiarism_uniwise\task\delete_from_originality
 * @covers \plagiarism_uniwise\task\submit_files
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\plagiarism_uniwise\task\submit_to_originality::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\plagiarism_uniwise\task\delete_from_originality::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\plagiarism_uniwise\task\submit_files::class)]
final class task_test extends \advanced_testcase {
    use api_mock_trait;

    // Submit to originality - record not found.

    /**
     * Test that the submit task skips a missing record.
     *
     * @covers \plagiarism_uniwise\task\submit_to_originality::execute
     */
    public function test_submit_task_skips_missing_record(): void {
        $this->resetAfterTest();

        $task = new task\submit_to_originality();
        $task->set_custom_data([
            'record_id' => 999999,
            'attempt' => 1,
        ]);

        $this->expectOutputRegex('/not found/');
        $task->execute();
    }

    /**
     * Test that the submit task skips an already submitted record.
     *
     * @covers \plagiarism_uniwise\task\submit_to_originality::execute
     */
    public function test_submit_task_skips_already_submitted_record(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $recordid = $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => 'testhash',
            'filename' => 'test.txt',
            'submissiontype' => 'file',
            'status' => 1, // Already submitted.
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $task = new task\submit_to_originality();
        $task->set_custom_data([
            'record_id' => $recordid,
            'attempt' => 1,
        ]);

        $this->expectOutputRegex('/already submitted/');
        $task->execute();

        // Record should remain status=1.
        $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $recordid]);
        $this->assertEquals(1, (int) $record->status);
    }

    /**
     * Test that the submit task skips a completed record.
     *
     * @covers \plagiarism_uniwise\task\submit_to_originality::execute
     */
    public function test_submit_task_skips_completed_record(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $recordid = $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => 'testhash',
            'filename' => 'test.txt',
            'submissiontype' => 'file',
            'status' => 2, // Already complete.
            'score' => 25,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $task = new task\submit_to_originality();
        $task->set_custom_data([
            'record_id' => $recordid,
            'attempt' => 1,
        ]);

        $this->expectOutputRegex('/already submitted/');
        $task->execute();

        // Record should remain unchanged.
        $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $recordid]);
        $this->assertEquals(2, (int) $record->status);
        $this->assertEquals(25, (int) $record->score);
    }

    /**
     * Test that the submit task retries onlinetext when submission data is not found.
     *
     * @covers \plagiarism_uniwise\task\submit_to_originality::execute
     */
    public function test_submit_task_retries_onlinetext_when_submission_missing(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('originality_use', 1, 'plagiarism_uniwise');
        set_config('originality_api_url', 'https://api.example.com', 'plagiarism_uniwise');
        set_config('originality_client_id', 'testid', 'plagiarism_uniwise');
        set_config('originality_client_secret', 'testsecret', 'plagiarism_uniwise');

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $recordid = $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => sha1('some text'),
            'filename' => 'onlinetext',
            'submissiontype' => 'onlinetext',
            'status' => 0,
            'attempts' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $task = new task\submit_to_originality();
        $task->set_custom_data([
            'record_id' => $recordid,
            'attempt' => 1,
        ]);

        $this->expectOutputRegex('/failed on attempt/');
        $task->execute();

        // Record should remain status=0 (will retry).
        $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $recordid]);
        $this->assertEquals(0, (int) $record->status);
        $this->assertEquals(1, (int) $record->attempts);
    }

    // Delete from originality.

    /**
     * Test that the delete task cleans up a record without an external ID.
     *
     * @covers \plagiarism_uniwise\task\delete_from_originality::execute
     */
    public function test_delete_task_cleans_up_record_without_external_id(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $recordid = $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => 'testhash',
            'filename' => 'test.txt',
            'submissiontype' => 'file',
            'status' => 1,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $task = new task\delete_from_originality();
        $task->set_custom_data([
            'external_id' => '',
            'record_id' => $recordid,
            'attempt' => 1,
        ]);

        $this->expectOutputRegex('/no external ID/');
        $task->execute();

        // Record should be deleted.
        $exists = $DB->record_exists('plagiarism_uniwise_files', ['id' => $recordid]);
        $this->assertFalse($exists);
    }

    // Submit files scheduled task - gating.

    /**
     * Test that the submit files task exits when the plugin is disabled.
     *
     * @covers \plagiarism_uniwise\task\submit_files::execute
     */
    public function test_submit_files_task_exits_when_plugin_disabled(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('originality_use', 0, 'plagiarism_uniwise');

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => 'testhash',
            'filename' => 'test.txt',
            'submissiontype' => 'file',
            'externalid' => 'ext-123',
            'status' => 1,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $task = new task\submit_files();
        $task->execute();

        // Record should remain unchanged.
        $record = $DB->get_record('plagiarism_uniwise_files', [
            'cm' => $assign->cmid,
            'userid' => $student->id,
        ]);
        $this->assertEquals(1, (int) $record->status);
    }

    /**
     * Test that the submit files task has the correct name.
     *
     * @covers \plagiarism_uniwise\task\submit_files::get_name
     */
    public function test_submit_files_task_has_correct_name(): void {
        $task = new task\submit_files();
        $name = $task->get_name();
        $this->assertNotEmpty($name);
        $this->assertIsString($name);
    }

    // Polling for results.

    /**
     * Test a preliminary result is polled again until the API reports it as complete.
     *
     * @covers \plagiarism_uniwise\task\submit_files::execute
     */
    public function test_submit_files_task_polls_preliminary_result_until_complete(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_api();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $recordid = $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => sha1('Essay text'),
            'submissiontype' => 'onlinetext',
            'externalid' => '601',
            'status' => \plagiarism_plugin_uniwise::STATUS_SUBMITTED,
            'attempts' => 1,
            'timecreated' => time() - DAYSECS,
            'timemodified' => time() - DAYSECS,
        ]);
        $task = new \plagiarism_uniwise\task\submit_files();

        $this->queue_api_responses([$this->api_document('601', 'available', 0.30)]);
        ob_start();
        $task->execute();
        $this->assertStringContainsString('Preliminary result', ob_get_clean());
        $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $recordid]);
        $this->assertEquals(\plagiarism_plugin_uniwise::STATUS_PRELIMINARY, $record->status);
        $this->assertEquals(30, $record->score);

        // Checked 5 hours ago: not polled again yet (no API response is queued, so a request would fail).
        $fivehoursago = time() - 5 * HOURSECS;
        $DB->set_field('plagiarism_uniwise_files', 'timemodified', $fivehoursago, ['id' => $recordid]);
        ob_start();
        $task->execute();
        ob_end_clean();
        $this->assertEquals($fivehoursago, $DB->get_field('plagiarism_uniwise_files', 'timemodified', ['id' => $recordid]));

        // Six hours after the last check the API reports the final result.
        $DB->set_field('plagiarism_uniwise_files', 'timemodified', time() - 6 * HOURSECS - 1, ['id' => $recordid]);
        $this->queue_api_responses([$this->api_document('601', 'complete', 0.35)]);
        ob_start();
        $task->execute();
        $this->assertStringContainsString('Result received', ob_get_clean());
        $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $recordid]);
        $this->assertEquals(\plagiarism_plugin_uniwise::STATUS_COMPLETE, $record->status);
        $this->assertEquals(35, $record->score);
    }
}
