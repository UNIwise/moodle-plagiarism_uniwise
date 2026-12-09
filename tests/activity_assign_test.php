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
 * Unit tests for the assignment timing rules.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise;

use plagiarism_plugin_uniwise;
use plagiarism_uniwise\local\activity\assign as assign_rules;
use plagiarism_uniwise\local\scheduler;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/uniwise/lib.php');
require_once($CFG->dirroot . '/mod/assign/locallib.php');

/**
 * Tests for assignments: checks after each submission, one final after the submission period.
 *
 * @covers \plagiarism_uniwise\local\activity\assign
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\plagiarism_uniwise\local\activity\assign::class)]
final class activity_assign_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * Enable the plugin for assignments.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('originality_use', 1, 'plagiarism_uniwise');
        set_config('originality_mod_assign', 1, 'plagiarism_uniwise');
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
    }

    /**
     * Create an assignment with online text and the plugin enabled.
     *
     * @param mixed[] $settings Assignment settings.
     * @param int $submiton 0 = scheduled, 1 = on marking.
     * @return \assign
     */
    private function create_assign(array $settings, int $submiton = 0): \assign {
        global $DB;
        $instance = $this->getDataGenerator()->create_module('assign', $settings + [
            'course' => $this->course->id,
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 1,
            'duedate' => 0,
            'cutoffdate' => 0,
            'allowsubmissionsfromdate' => 0,
        ]);
        $DB->delete_records('plagiarism_uniwise_settings', ['cm' => $instance->cmid]);
        $DB->insert_record('plagiarism_uniwise_settings', (object) [
            'cm' => $instance->cmid, 'enabled' => 1, 'student_report' => 0, 'submit_on' => $submiton, 'index_documents' => 1,
        ]);
        $cm = get_coursemodule_from_id('assign', $instance->cmid, 0, false, MUST_EXIST);
        return new \assign(\context_module::instance($cm->id), $cm, $this->course);
    }

    /**
     * Get the assignment's course module record.
     *
     * @param \assign $assign The assignment.
     * @return \stdClass
     */
    private function cm(\assign $assign): \stdClass {
        $cmid = (int) $assign->get_context()->instanceid;
        return get_coursemodule_from_id('assign', $cmid, 0, false, MUST_EXIST);
    }

    /**
     * Save the student's online text, as the student does on the submission page.
     *
     * @param \assign $assign The assignment.
     * @param string $text The text.
     */
    private function save(\assign $assign, string $text): void {
        $this->setUser($this->student);
        $data = (object) [
            'onlinetext_editor' => ['text' => $text, 'format' => FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()],
        ];
        $notices = [];
        $this->assertTrue($assign->save_submission($data, $notices), implode(', ', $notices));
    }

    /**
     * Click "Submit assignment".
     *
     * @param \assign $assign The assignment.
     */
    private function submit(\assign $assign): void {
        $this->setUser($this->student);
        $notices = [];
        $this->assertTrue($assign->submit_for_grading((object) ['userid' => $this->student->id], $notices));
    }

    /**
     * Get the student's item.
     *
     * @param \assign $assign The assignment.
     * @return \stdClass|false
     */
    private function item(\assign $assign) {
        global $DB;
        return $DB->get_record('plagiarism_uniwise_items', [
            'cm' => $this->cm($assign)->id, 'userid' => $this->student->id,
        ]);
    }

    /**
     * Get the records of the assignment, oldest first.
     *
     * @param \assign $assign The assignment.
     * @return \stdClass[]
     */
    private function records(\assign $assign): array {
        global $DB;
        return array_values($DB->get_records('plagiarism_uniwise_files', ['cm' => $this->cm($assign)->id], 'id'));
    }

    /**
     * A draft that is never submitted is not sent (submit button required).
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_draft_is_never_sent(): void {
        $now = time();
        $assign = $this->create_assign(['duedate' => $now + DAYSECS]);
        $this->save($assign, 'Draft one');
        $this->save($assign, 'Draft two');

        $this->assertEquals([], $this->records($assign));
        scheduler::process_due($now + 2 * DAYSECS);
        $this->assertEquals([], $this->records($assign));
        $item = $this->item($assign);
        $this->assertNotFalse($item);
        $this->assertEquals(0, $item->timefinal);
        $this->assertEquals(0, $item->timefinaldue);
    }

    /**
     * Submitting gives a check 2 hours later and an indexed final 2 hours after the due date.
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_submit_gives_check_then_final_after_due_date(): void {
        global $DB;
        $now = time();
        $due = $now + 3 * DAYSECS;
        $assign = $this->create_assign(['duedate' => $due]);
        $this->save($assign, 'Version one');
        $this->submit($assign);

        $item = $this->item($assign);
        $this->assertNotFalse($item);
        $this->assertGreaterThanOrEqual($now + scheduler::WAIT, $item->timecheck);
        $this->assertEquals($due + scheduler::WAIT, $item->timefinaldue);
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_SCHEDULED, $this->records($assign)[0]->status);

        scheduler::process_due((int) $item->timecheck);
        $records = $this->records($assign);
        $this->assertCount(1, $records);
        $this->assertEquals(0, $records[0]->isfinal);
        $this->assertEquals(sha1('Version one'), $records[0]->identifier);

        // The check was analysed; at the final it is uploaded again with indexing.
        $DB->update_record('plagiarism_uniwise_files', (object) [
            'id' => $records[0]->id, 'status' => plagiarism_plugin_uniwise::STATUS_COMPLETE, 'externalid' => '11',
        ]);
        scheduler::process_due($due + scheduler::WAIT);
        $records = $this->records($assign);
        $this->assertCount(1, $records);
        $this->assertEquals(1, $records[0]->isfinal);
        $this->assertEquals('11', $records[0]->oldexternalid);
        $this->assertTrue(task\submit_to_originality::index_for($records[0]));
    }

    /**
     * The cut-off date ends the period when it is set.
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_cutoff_date_ends_the_period(): void {
        $now = time();
        $assign = $this->create_assign(['duedate' => $now + DAYSECS, 'cutoffdate' => $now + 2 * DAYSECS]);
        $this->save($assign, 'Text');
        $this->submit($assign);

        $item = $this->item($assign);
        $this->assertNotFalse($item);
        $this->assertEquals($now + 2 * DAYSECS + scheduler::WAIT, $item->timefinaldue);
    }

    /**
     * An extension moves the student's final, also when it is granted after the submission was scheduled.
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_extension_moves_the_final(): void {
        $now = time();
        $due = $now + DAYSECS;
        $assign = $this->create_assign(['duedate' => $due]);
        $this->save($assign, 'Text');
        $this->submit($assign);

        $this->setAdminUser();
        $assign->save_user_extension((int) $this->student->id, $due + 2 * DAYSECS);

        $item = $this->item($assign);
        $this->assertNotFalse($item);
        $this->assertEquals($due + 2 * DAYSECS + scheduler::WAIT, $item->timefinaldue);

        // Not sent at the original time.
        scheduler::process_due($due + scheduler::WAIT);
        $item = $this->item($assign);
        $this->assertNotFalse($item);
        $this->assertEquals(0, $item->timefinal);
    }

    /**
     * A user override with a later due date moves that student's final.
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_user_override_moves_the_final(): void {
        global $DB;
        $now = time();
        $assign = $this->create_assign(['duedate' => $now + DAYSECS]);
        $DB->insert_record('assign_overrides', (object) [
            'assignid' => $assign->get_instance()->id, 'userid' => $this->student->id, 'duedate' => $now + 5 * DAYSECS,
        ]);
        $this->save($assign, 'Text');
        $this->submit($assign);

        $item = $this->item($assign);
        $this->assertNotFalse($item);
        $this->assertEquals($now + 5 * DAYSECS + scheduler::WAIT, $item->timefinaldue);
    }

    /**
     * Without dates the final goes 2 hours after the submission, and no separate check is sent.
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_no_dates_final_two_hours_after_submission(): void {
        $assign = $this->create_assign([]);
        $this->save($assign, 'Undated text');
        $this->submit($assign);

        $item = $this->item($assign);
        $this->assertNotFalse($item);
        $this->assertEquals((int) $item->timechanged + scheduler::WAIT, $item->timefinaldue);

        scheduler::process_due((int) $item->timechanged + scheduler::WAIT);
        $records = $this->records($assign);
        $this->assertCount(1, $records);
        $this->assertEquals(1, $records[0]->isfinal);
        $item = $this->item($assign);
        $this->assertNotFalse($item);
        $this->assertEquals(0, $item->timecheck);
    }

    /**
     * Without the submit button every save counts; saves inside the 2 hours fold into one final.
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_saves_without_submit_button_fold_into_final(): void {
        $assign = $this->create_assign(['submissiondrafts' => 0]);
        $this->save($assign, 'First save');
        $this->save($assign, 'Second save');
        // The online text is saved after its event; the end of the request shows the latest version.
        scheduler::refresh_deferred();

        $records = $this->records($assign);
        $this->assertCount(1, $records);
        $this->assertEquals(sha1('Second save'), $records[0]->identifier);

        $item = $this->item($assign);
        $this->assertNotFalse($item);
        scheduler::process_due((int) $item->timechanged + scheduler::WAIT);
        $records = $this->records($assign);
        $this->assertCount(1, $records);
        $this->assertEquals(1, $records[0]->isfinal);
    }

    /**
     * A first submission after the period ended (late submissions) becomes the final, 2 hours later.
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_late_first_submission_becomes_final(): void {
        $now = time();
        $assign = $this->create_assign(['duedate' => $now - DAYSECS]);
        $this->save($assign, 'Late text');
        $this->submit($assign);

        $item = $this->item($assign);
        $this->assertNotFalse($item);
        $this->assertEquals((int) $item->timechanged + scheduler::WAIT, $item->timefinaldue);
    }

    /**
     * A resubmission after the final (the teacher reverted it to draft) is a check and is never indexed.
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_resubmission_after_final_is_a_check(): void {
        global $DB;
        $assign = $this->create_assign([]);
        $this->save($assign, 'Attempt one');
        $this->submit($assign);
        $item = $this->item($assign);
        $this->assertNotFalse($item);
        scheduler::process_due((int) $item->timechanged + scheduler::WAIT);

        // The teacher allows another attempt and the student submits it.
        $this->setAdminUser();
        $assign->revert_to_draft((int) $this->student->id);
        $this->save($assign, 'Attempt two');
        $this->submit($assign);

        $item = $this->item($assign);
        $this->assertNotFalse($item);
        $this->assertGreaterThan(0, $item->timecheck);
        scheduler::process_due((int) $item->timecheck);

        $records = $this->records($assign);
        $this->assertCount(2, $records);
        $this->assertEquals([1, 0], array_map('intval', array_column($records, 'isfinal')));
        $this->assertEquals(sha1('Attempt two'), $records[1]->identifier);
        $this->assertEquals(1, $DB->count_records('plagiarism_uniwise_files', ['isfinal' => 1]));
    }

    /**
     * A changed due date is picked up for students waiting for their final.
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_due_date_change_recomputes_final(): void {
        global $DB;
        $now = time();
        $assign = $this->create_assign(['duedate' => $now + 5 * DAYSECS]);
        $this->save($assign, 'Text');
        $this->submit($assign);

        $instance = $assign->get_instance();
        $DB->set_field('assign', 'duedate', $now + DAYSECS, ['id' => $instance->id]);
        \core\event\course_module_updated::create_from_cm($this->cm($assign))->trigger();

        $item = $this->item($assign);
        $this->assertNotFalse($item);
        $this->assertEquals($now + DAYSECS + scheduler::WAIT, $item->timefinaldue);
    }

    /**
     * "On student marking" is unchanged: nothing is scheduled, and grading sends the submission straight away.
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_on_marking_is_unchanged(): void {
        global $DB;
        $assign = $this->create_assign(['duedate' => time() + DAYSECS], 1);
        $this->save($assign, 'Marked text');
        $this->submit($assign);

        $this->assertFalse($this->item($assign));
        $this->assertEquals([], $this->records($assign));

        $this->setAdminUser();
        $grade = $assign->get_user_grade((int) $this->student->id, true);
        $grade->grade = 50;
        $assign->update_grade($grade);
        \mod_assign\event\submission_graded::create_from_grade($assign, $grade)->trigger();

        $records = $this->records($assign);
        $this->assertCount(1, $records);
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_PENDING, $records[0]->status);
        $this->assertEquals(1, $records[0]->isfinal);
        $this->assertEquals(0, $records[0]->itemid);
        $this->assertEquals(0, $DB->count_records('plagiarism_uniwise_items'));
    }

    /**
     * A file submission: the draft upload is not sent, the submitted file gets a check and then the indexed final.
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_file_submission_check_then_final(): void {
        global $USER;
        $now = time();
        $due = $now + DAYSECS;
        $assign = $this->create_assign([
            'duedate' => $due, 'assignsubmission_onlinetext_enabled' => 0, 'assignsubmission_file_enabled' => 1,
            'assignsubmission_file_maxfiles' => 1, 'assignsubmission_file_maxsizebytes' => 1024 * 1024,
        ]);

        $this->setUser($this->student);
        $draftid = file_get_unused_draft_itemid();
        $usercontext = \context_user::instance((int) $USER->id);
        $this->assertNotFalse($usercontext);
        $file = get_file_storage()->create_file_from_string([
            'contextid' => $usercontext->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draftid, 'filepath' => '/', 'filename' => 'essay.txt',
        ], 'My essay as a file');
        $notices = [];
        $this->assertTrue($assign->save_submission((object) ['files_filemanager' => $draftid], $notices));
        scheduler::refresh_deferred();
        $this->assertEquals([], $this->records($assign));

        $this->submit($assign);
        $records = $this->records($assign);
        $this->assertCount(1, $records);
        $this->assertEquals('file', $records[0]->submissiontype);
        $this->assertEquals($file->get_contenthash(), $records[0]->identifier);
        $this->assertEquals('essay.txt', $records[0]->filename);

        $item = $this->item($assign);
        $this->assertNotFalse($item);
        scheduler::process_due((int) $item->timecheck);
        $this->assertEquals(0, $this->records($assign)[0]->isfinal);

        scheduler::process_due($due + scheduler::WAIT);
        $records = $this->records($assign);
        $this->assertCount(1, $records);
        $this->assertEquals(1, $records[0]->isfinal);
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_PENDING, $records[0]->status);
    }

    /**
     * The rules class reads the submitted text as the online text plugin shows it.
     *
     * @covers \plagiarism_uniwise\local\activity\assign
     */
    public function test_content_matches_plagiarism_links_identifier(): void {
        $assign = $this->create_assign([]);
        $this->save($assign, "  Text with spaces  \n");
        $this->submit($assign);

        $item = $this->item($assign);
        $this->assertNotFalse($item);
        $content = (new assign_rules($this->cm($assign)))->content($item);
        $this->assertEquals([sha1('Text with spaces')], array_column($content, 'identifier'));
    }
}
