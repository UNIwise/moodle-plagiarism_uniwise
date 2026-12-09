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
 * Unit tests for the plagiarism_uniwise observer.
 *
 * Tests the event handler gating logic (global enable, module support,
 * per-activity settings, submit timing).
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/uniwise/lib.php');
require_once($CFG->dirroot . '/mod/assign/locallib.php');
require_once($CFG->dirroot . '/mod/forum/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/course/lib.php');

/**
 * Tests for the observer class.
 *
 * @covers \plagiarism_uniwise\observer
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\plagiarism_uniwise\observer::class)]
final class observer_test extends \advanced_testcase {
    /**
     * Helper: enable the plugin globally with assign module support.
     */
    private function enable_plugin(): void {
        set_config('originality_use', 1, 'plagiarism_uniwise');
        set_config('originality_mod_assign', 1, 'plagiarism_uniwise');
        set_config('originality_api_url', 'https://api.example.com', 'plagiarism_uniwise');
        set_config('originality_client_id', 'testid', 'plagiarism_uniwise');
        set_config('originality_client_secret', 'testsecret', 'plagiarism_uniwise');
    }

    /**
     * Helper: set or update the per-activity originality settings.
     *
     * @param int $cmid Course module ID.
     * @param int $enabled Whether originality is enabled.
     * @param int $studentreport Whether students can view reports.
     * @param int $submiton 0 = on upload, 1 = on marking.
     */
    private function set_activity_settings(int $cmid, int $enabled = 1, int $studentreport = 0, int $submiton = 0): void {
        $data = new \stdClass();
        $data->coursemodule = $cmid;
        $data->originality_enabled = $enabled;
        $data->originality_student_report = $studentreport;
        $data->originality_submit_on = $submiton;

        $plugin = new \plagiarism_plugin_uniwise();
        $plugin->save_activity_settings($data);
    }

    /**
     * Helper: create a real assign submission with online text for a student.
     * This triggers the proper assessable_submitted event from mod_assign.
     *
     * @param \stdClass $student The student user.
     * @param \stdClass $assign The assign module record.
     * @param string $text The text content.
     */
    private function create_online_text_submission(\stdClass $student, \stdClass $assign, string $text): void {
        global $DB;

        $this->setUser($student);

        $cm = get_coursemodule_from_instance('assign', $assign->id);
        $context = \context_module::instance($cm->id);
        $assignobj = new \assign($context, $cm, null);

        // Add a submission for this student.
        $submission = $assignobj->get_user_submission($student->id, true);
        $data = new \stdClass();
        $data->onlinetext_editor = [
            'text' => $text,
            'format' => FORMAT_HTML,
            'itemid' => file_get_unused_draft_itemid(),
        ];
        $plugin = $assignobj->get_submission_plugin_by_type('onlinetext');
        $plugin->save($submission, $data);

        // Submit the assignment (triggers assessable_submitted).
        $assignobj->submit_for_grading($data, []);
    }

    // Event gating tests (no real submissions needed).

    /**
     * Test observer does nothing when plugin is disabled.
     *
     * @covers \plagiarism_uniwise\observer::assessable_submitted
     */
    public function test_observer_does_nothing_when_plugin_disabled(): void {
        global $DB;
        $this->resetAfterTest();

        // Plugin NOT enabled.
        set_config('originality_use', 0, 'plagiarism_uniwise');
        set_config('originality_mod_assign', 1, 'plagiarism_uniwise');

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', [
            'course' => $course->id,
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0,
        ]);

        $this->set_activity_settings($assign->cmid, 1, 0, 0);

        $this->create_online_text_submission($student, $assign, 'Test content');

        // No originality records should have been created.
        $count = $DB->count_records('plagiarism_uniwise_files');
        $this->assertEquals(0, $count);
    }

    /**
     * Test observer does nothing when module is unsupported.
     *
     * @covers \plagiarism_uniwise\observer::assessable_submitted
     */
    public function test_observer_does_nothing_when_module_unsupported(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('originality_use', 1, 'plagiarism_uniwise');
        set_config('originality_mod_assign', 0, 'plagiarism_uniwise'); // Assign disabled.
        set_config('originality_mod_forum', 1, 'plagiarism_uniwise');

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', [
            'course' => $course->id,
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0,
        ]);

        $this->set_activity_settings($assign->cmid, 1, 0, 0);

        $this->create_online_text_submission($student, $assign, 'Test content');

        $count = $DB->count_records('plagiarism_uniwise_files');
        $this->assertEquals(0, $count);
    }

    /**
     * Test observer does nothing when activity is disabled.
     *
     * @covers \plagiarism_uniwise\observer::assessable_submitted
     */
    public function test_observer_does_nothing_when_activity_disabled(): void {
        global $DB;
        $this->resetAfterTest();

        $this->enable_plugin();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', [
            'course' => $course->id,
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0,
        ]);

        // Activity NOT enabled.
        $this->set_activity_settings($assign->cmid, 0, 0, 0);

        $this->create_online_text_submission($student, $assign, 'Test content');

        $count = $DB->count_records('plagiarism_uniwise_files');
        $this->assertEquals(0, $count);
    }

    /**
     * Test observer skips when submit on marking.
     *
     * @covers \plagiarism_uniwise\observer::assessable_submitted
     */
    public function test_observer_skips_when_submit_on_marking(): void {
        global $DB;
        $this->resetAfterTest();

        $this->enable_plugin();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', [
            'course' => $course->id,
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0,
        ]);

        // Activity enabled with submit_on = 1 (on marking).
        $this->set_activity_settings($assign->cmid, 1, 0, 1);

        $this->create_online_text_submission($student, $assign, 'Test content');

        // Should NOT create records since submit_on is set to marking.
        $count = $DB->count_records('plagiarism_uniwise_files');
        $this->assertEquals(0, $count);
    }

    /**
     * Test observer processes online text on upload.
     *
     * @covers \plagiarism_uniwise\observer::assessable_submitted
     */
    public function test_observer_processes_online_text_on_upload(): void {
        global $DB;
        $this->resetAfterTest();

        $this->enable_plugin();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', [
            'course' => $course->id,
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0,
        ]);

        $this->set_activity_settings($assign->cmid, 1, 0, 0); // Submit on upload.

        $content = 'This is an online text submission for plagiarism checking.';

        $this->create_online_text_submission($student, $assign, $content);

        // The online text is scheduled for its check, not uploaded straight away.
        $records = $DB->get_records('plagiarism_uniwise_files', [
            'cm' => $assign->cmid,
            'userid' => $student->id,
        ]);
        $this->assertNotEmpty($records);

        $record = reset($records);
        $this->assertEquals('onlinetext', $record->submissiontype);
        $this->assertEquals(\plagiarism_plugin_uniwise::STATUS_SCHEDULED, (int) $record->status);
        $uploads = $DB->count_records('task_adhoc', ['classname' => '\\plagiarism_uniwise\\task\\submit_to_originality']);
        $this->assertEquals(0, $uploads);
    }

    // Submission removed.

    /**
     * Test submission removed queues delete tasks.
     *
     * @covers \plagiarism_uniwise\observer::submission_removed
     */
    public function test_submission_removed_queues_delete_tasks(): void {
        global $DB;
        $this->resetAfterTest();

        $this->enable_plugin();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $this->set_activity_settings($assign->cmid, 1, 0, 0);

        // Create file records to be "removed".
        $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => 'hash1',
            'filename' => 'test1.txt',
            'submissiontype' => 'file',
            'externalid' => 'ext-111',
            'status' => 2,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => 'hash2',
            'filename' => 'test2.txt',
            'submissiontype' => 'file',
            'externalid' => 'ext-222',
            'status' => 2,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        // Fire the submission_removed event.
        $context = \context_module::instance($assign->cmid);
        $event = \mod_assign\event\submission_removed::create([
            'context' => $context,
            'objectid' => 1,
            'relateduserid' => $student->id,
            'other' => ['submissionid' => 1, 'submissionattempt' => 0, 'submissionstatus' => 'new'],
        ]);
        $event->trigger();

        // Two delete tasks should be queued.
        $tasks = $DB->get_records('task_adhoc', [
            'classname' => '\\plagiarism_uniwise\\task\\delete_from_originality',
        ]);
        $this->assertCount(2, $tasks);
    }

    /**
     * Test submission removed does nothing when plugin is disabled.
     *
     * @covers \plagiarism_uniwise\observer::submission_removed
     */
    public function test_submission_removed_does_nothing_when_plugin_disabled(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('originality_use', 0, 'plagiarism_uniwise');
        set_config('originality_mod_assign', 1, 'plagiarism_uniwise');

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        // Create a file record.
        $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => 'hash1',
            'filename' => 'test.txt',
            'submissiontype' => 'file',
            'externalid' => 'ext-111',
            'status' => 2,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $context = \context_module::instance($assign->cmid);
        $event = \mod_assign\event\submission_removed::create([
            'context' => $context,
            'objectid' => 1,
            'relateduserid' => $student->id,
            'other' => ['submissionid' => 1, 'submissionattempt' => 0, 'submissionstatus' => 'new'],
        ]);
        $event->trigger();

        // No delete tasks should be queued.
        $tasks = $DB->get_records('task_adhoc', [
            'classname' => '\\plagiarism_uniwise\\task\\delete_from_originality',
        ]);
        $this->assertEmpty($tasks);
    }

    // Forum, workshop and quiz.

    /**
     * Test a forum post edited by a teacher is recorded for the post author, regardless of submission timing.
     *
     * @covers \plagiarism_uniwise\observer::assessable_uploaded
     */
    public function test_forum_post_recorded_for_author(): void {
        global $DB;
        $this->resetAfterTest();

        $this->enable_plugin();
        set_config('originality_mod_forum', 1, 'plagiarism_uniwise');

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id]);

        // Submit on marking only applies to assignments, so the post is still sent.
        $this->set_activity_settings($forum->cmid, 1, 0, 1);

        /** @var \mod_forum_generator $forumgenerator */
        $forumgenerator = $this->getDataGenerator()->get_plugin_generator('mod_forum');
        $discussion = $forumgenerator->create_discussion([
            'course' => $course->id,
            'forum' => $forum->id,
            'userid' => $student->id,
            'message' => 'Student forum post',
        ]);
        $post = $DB->get_record('forum_posts', ['id' => $discussion->firstpost]);

        $this->setUser($teacher);
        forum_trigger_content_uploaded_event($post, get_coursemodule_from_id('forum', $forum->cmid, 0, false, MUST_EXIST), 'test');

        $record = $DB->get_record('plagiarism_uniwise_files', ['cm' => $forum->cmid], '*', MUST_EXIST);
        $this->assertEquals($student->id, $record->userid);
        $this->assertEquals('onlinetext', $record->submissiontype);
        $this->assertEquals(sha1('Student forum post'), $record->identifier);
    }

    /**
     * Test a workshop submission is recorded for its author.
     *
     * @covers \plagiarism_uniwise\observer::assessable_uploaded
     */
    public function test_workshop_submission_recorded_for_author(): void {
        global $DB;
        $this->resetAfterTest();

        $this->enable_plugin();
        set_config('originality_mod_workshop', 1, 'plagiarism_uniwise');

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setAdminUser();
        $workshop = $this->getDataGenerator()->create_module('workshop', ['course' => $course->id]);
        $this->set_activity_settings($workshop->cmid, 1, 0, 0);

        /** @var \mod_workshop_generator $workshopgenerator */
        $workshopgenerator = $this->getDataGenerator()->get_plugin_generator('mod_workshop');
        $submissionid = $workshopgenerator->create_submission(
            $workshop->id,
            $student->id,
            ['content' => 'Student workshop submission']
        );

        $event = \mod_workshop\event\assessable_uploaded::create([
            'context' => \context_module::instance($workshop->cmid),
            'objectid' => $submissionid,
            'other' => [
                'content' => 'Student workshop submission',
                'pathnamehashes' => [],
            ],
        ]);
        $event->trigger();

        $record = $DB->get_record('plagiarism_uniwise_files', ['cm' => $workshop->cmid], '*', MUST_EXIST);
        $this->assertEquals($student->id, $record->userid);
        $this->assertEquals(sha1('Student workshop submission'), $record->identifier);
    }

    /**
     * Test submitting a quiz attempt records the essay answer, identified by its response summary.
     *
     * @covers \plagiarism_uniwise\observer::attempt_submitted
     */
    public function test_quiz_attempt_submitted_records_essay(): void {
        global $DB;
        $this->resetAfterTest();

        $this->enable_plugin();
        set_config('originality_mod_quiz', 1, 'plagiarism_uniwise');

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        /** @var \mod_quiz_generator $quizgenerator */
        $quizgenerator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $quiz = $quizgenerator->create_instance(['course' => $course->id, 'questionsperpage' => 0, 'sumgrades' => 2]);
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        $essay = $questiongenerator->create_question('essay', 'plain', ['category' => $category->id]);
        $shortanswer = $questiongenerator->create_question('shortanswer', null, ['category' => $category->id]);
        quiz_add_quiz_question($essay->id, $quiz);
        quiz_add_quiz_question($shortanswer->id, $quiz);

        $this->set_activity_settings($quiz->cmid, 1, 0, 0);

        $this->setUser($student);
        $attempt = $quizgenerator->create_attempt($quiz->id, $student->id);
        $quizgenerator->submit_responses($attempt->id, [1 => 'My essay answer', 2 => 'frog'], false, true);

        $summary = \mod_quiz\quiz_attempt::create($attempt->id)->get_question_attempt(1)->get_response_summary();
        $this->assertNotNull($summary);

        // Only the essay is recorded.
        $records = $DB->get_records('plagiarism_uniwise_files', ['cm' => $quiz->cmid]);
        $this->assertCount(1, $records);
        $record = reset($records);
        $this->assertEquals($student->id, $record->userid);
        $this->assertEquals('onlinetext', $record->submissiontype);
        $this->assertEquals(sha1($summary), $record->identifier);
    }

    /**
     * Test quiz attempts are ignored when quizzes are not enabled globally.
     *
     * @covers \plagiarism_uniwise\observer::attempt_submitted
     */
    public function test_quiz_attempt_ignored_when_quiz_unsupported(): void {
        global $DB;
        $this->resetAfterTest();

        $this->enable_plugin();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        /** @var \mod_quiz_generator $quizgenerator */
        $quizgenerator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $quiz = $quizgenerator->create_instance(['course' => $course->id, 'sumgrades' => 1]);
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        $essay = $questiongenerator->create_question('essay', 'plain', ['category' => $category->id]);
        quiz_add_quiz_question($essay->id, $quiz);

        $this->set_activity_settings($quiz->cmid, 1, 0, 0);

        $this->setUser($student);
        $attempt = $quizgenerator->create_attempt($quiz->id, $student->id);
        $quizgenerator->submit_responses($attempt->id, [1 => 'My essay answer'], false, true);

        $this->assertEquals(0, $DB->count_records('plagiarism_uniwise_files'));
    }

    // Activity and course deletion.

    /**
     * Helper: insert a submitted file record.
     *
     * @param int $cmid Course module ID.
     * @param int $userid User ID.
     * @param string $externalid External document ID.
     * @return int The record ID.
     */
    private function insert_submitted_record(int $cmid, int $userid, string $externalid): int {
        global $DB;

        return $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $cmid,
            'userid' => $userid,
            'identifier' => sha1($externalid),
            'filename' => 'test.txt',
            'submissiontype' => 'file',
            'externalid' => $externalid,
            'status' => 2,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Test deleting an activity removes its settings and queues deletion of its documents.
     *
     * @covers \plagiarism_uniwise\observer::course_module_deleted
     */
    public function test_course_module_deleted_cleans_up(): void {
        global $DB;
        $this->resetAfterTest();

        $this->enable_plugin();
        set_config('coursebinenable', 0, 'tool_recyclebin');

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $other = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $this->set_activity_settings($assign->cmid, 1, 0, 0);
        $this->set_activity_settings($other->cmid, 1, 0, 0);
        $recordid = $this->insert_submitted_record($assign->cmid, $student->id, 'ext-deleted');
        $this->insert_submitted_record($other->cmid, $student->id, 'ext-kept');

        course_delete_module($assign->cmid);

        $this->assertFalse($DB->record_exists('plagiarism_uniwise_settings', ['cm' => $assign->cmid]));
        $this->assertTrue($DB->record_exists('plagiarism_uniwise_settings', ['cm' => $other->cmid]));

        $tasks = $DB->get_records('task_adhoc', [
            'classname' => '\\plagiarism_uniwise\\task\\delete_from_originality',
        ]);
        $this->assertCount(1, $tasks);
        $data = json_decode(reset($tasks)->customdata);
        $this->assertEquals('ext-deleted', $data->external_id);
        $this->assertEquals($recordid, $data->record_id);
    }

    /**
     * Test deleting a course cleans up the settings and documents of its activities.
     *
     * @covers \plagiarism_uniwise\observer::course_content_deleted
     */
    public function test_course_deleted_cleans_up(): void {
        global $DB;
        $this->resetAfterTest();

        $this->enable_plugin();
        set_config('categorybinenable', 0, 'tool_recyclebin');

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $this->set_activity_settings($assign->cmid, 1, 0, 0);
        $this->insert_submitted_record($assign->cmid, $student->id, 'ext-course');

        $othercourse = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_module('assign', ['course' => $othercourse->id]);
        $this->set_activity_settings($other->cmid, 1, 0, 0);
        $this->insert_submitted_record($other->cmid, $student->id, 'ext-other');

        delete_course($course, false);

        $this->assertFalse($DB->record_exists('plagiarism_uniwise_settings', ['cm' => $assign->cmid]));
        $this->assertTrue($DB->record_exists('plagiarism_uniwise_settings', ['cm' => $other->cmid]));

        $tasks = $DB->get_records('task_adhoc', [
            'classname' => '\\plagiarism_uniwise\\task\\delete_from_originality',
        ]);
        $this->assertCount(1, $tasks);
        $this->assertEquals('ext-course', json_decode(reset($tasks)->customdata)->external_id);
    }
}
