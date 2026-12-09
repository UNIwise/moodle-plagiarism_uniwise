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
 * Unit tests for the forum timing rules.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise;

use plagiarism_plugin_uniwise;
use plagiarism_uniwise\local\scheduler;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/uniwise/lib.php');
require_once($CFG->dirroot . '/mod/forum/lib.php');

/**
 * Tests for forum posts: one final per post, edits inside the edit window folded in.
 *
 * @covers \plagiarism_uniwise\local\activity\forum
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\plagiarism_uniwise\local\activity\forum::class)]
final class activity_forum_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The forum course module. */
    private \stdClass $cm;

    /** @var \stdClass The forum. */
    private \stdClass $forum;

    /** @var \stdClass The student. */
    private \stdClass $student;

    /** @var \stdClass The teacher. */
    private \stdClass $teacher;

    /**
     * Set up a forum with the plugin enabled.
     */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        $this->resetAfterTest();

        set_config('originality_use', 1, 'plagiarism_uniwise');
        set_config('originality_mod_forum', 1, 'plagiarism_uniwise');
        $CFG->maxeditingtime = 30 * MINSECS;

        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->forum = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id]);
        $this->cm = get_coursemodule_from_id('forum', $this->forum->cmid, 0, false, MUST_EXIST);
        $DB->delete_records('plagiarism_uniwise_settings', ['cm' => $this->cm->id]);
        $DB->insert_record('plagiarism_uniwise_settings', (object) [
            'cm' => $this->cm->id, 'enabled' => 1, 'student_report' => 0, 'submit_on' => 0, 'index_documents' => 1,
        ]);
    }

    /**
     * Create a post by the student, as Moodle does when posting.
     *
     * @param string $message The message.
     * @return \stdClass The post.
     */
    private function post(string $message): \stdClass {
        global $DB;
        /** @var \mod_forum_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_forum');
        $discussion = $generator->create_discussion([
            'course' => $this->course->id, 'forum' => $this->forum->id, 'userid' => $this->student->id, 'message' => $message,
        ]);
        $post = $DB->get_record('forum_posts', ['id' => $discussion->firstpost], '*', MUST_EXIST);
        $this->setUser($this->student);
        forum_trigger_content_uploaded_event($post, $this->cm, 'test');
        return $post;
    }

    /**
     * Edit a post, as Moodle does when a post is updated.
     *
     * @param \stdClass $post The post.
     * @param string $message The new message.
     * @param \stdClass $editor The user editing.
     */
    private function edit(\stdClass $post, string $message, \stdClass $editor): void {
        global $DB;
        $DB->set_field('forum_posts', 'message', $message, ['id' => $post->id]);
        $post->message = $message;
        $this->setUser($editor);
        forum_trigger_content_uploaded_event($post, $this->cm, 'test');
    }

    /**
     * Get the item of a post.
     *
     * @param \stdClass $post The post.
     * @return \stdClass
     */
    private function item(\stdClass $post): \stdClass {
        global $DB;
        return $DB->get_record('plagiarism_uniwise_items', ['cm' => $this->cm->id, 'objectid' => $post->id], '*', MUST_EXIST);
    }

    /**
     * Get the records of the forum.
     *
     * @return \stdClass[]
     */
    private function records(): array {
        global $DB;
        return array_values($DB->get_records('plagiarism_uniwise_files', ['cm' => $this->cm->id], 'id'));
    }

    /**
     * A post is scheduled, not uploaded: its final is due 2 hours after posting, with no check before.
     *
     * @covers \plagiarism_uniwise\local\activity\forum
     */
    public function test_post_schedules_final_two_hours_after_posting(): void {
        global $DB;
        $post = $this->post('My reflection');

        $item = $this->item($post);
        $this->assertEquals($this->student->id, $item->userid);
        $this->assertEquals((int) $post->created + scheduler::WAIT, $item->timefinaldue);
        $this->assertEquals(0, $item->timecheck);

        $records = $this->records();
        $this->assertCount(1, $records);
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_SCHEDULED, $records[0]->status);
        $this->assertEquals(sha1('My reflection'), $records[0]->identifier);
        $uploads = $DB->count_records('task_adhoc', ['classname' => '\\plagiarism_uniwise\\task\\submit_to_originality']);
        $this->assertEquals(0, $uploads);
    }

    /**
     * Edits inside the edit window fold into one indexed final with the latest text.
     *
     * @covers \plagiarism_uniwise\local\activity\forum
     */
    public function test_edits_fold_into_one_indexed_final(): void {
        $post = $this->post('First version');
        $this->edit($post, 'Second version', $this->student);
        $this->edit($post, 'Third version', $this->student);

        $records = $this->records();
        $this->assertCount(1, $records);
        $this->assertEquals(sha1('Third version'), $records[0]->identifier);

        // Nothing goes out before 2 hours after posting.
        $this->assertEquals(0, scheduler::process_due((int) $post->created + scheduler::WAIT - 1));
        scheduler::process_due((int) $post->created + scheduler::WAIT);

        $records = $this->records();
        $this->assertCount(1, $records);
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_PENDING, $records[0]->status);
        $this->assertEquals(1, $records[0]->isfinal);
        $this->assertTrue(task\submit_to_originality::index_for($records[0]));
        $this->assertEquals((int) $post->created + scheduler::WAIT, $this->item($post)->timefinal);
    }

    /**
     * A longer edit window delays the final until the post can no longer be edited.
     *
     * @covers \plagiarism_uniwise\local\activity\forum
     */
    public function test_longer_edit_window_delays_final(): void {
        global $CFG;
        $CFG->maxeditingtime = 3 * HOURSECS;
        $post = $this->post('Long window');

        $this->assertEquals((int) $post->created + 3 * HOURSECS, $this->item($post)->timefinaldue);
    }

    /**
     * A teacher editing the post after the final produces a check that is not indexed.
     *
     * @covers \plagiarism_uniwise\local\activity\forum
     */
    public function test_teacher_edit_after_final_is_a_check(): void {
        $post = $this->post('Student text');
        scheduler::process_due((int) $post->created + scheduler::WAIT);

        $this->edit($post, 'Student text, corrected by the teacher', $this->teacher);
        $item = $this->item($post);
        $this->assertEquals($this->student->id, $item->userid);
        $this->assertGreaterThan(0, $item->timecheck);

        scheduler::process_due((int) $item->timecheck);
        $records = $this->records();
        $this->assertCount(2, $records);
        $this->assertEquals(1, $records[0]->isfinal);
        $this->assertEquals(sha1('Student text, corrected by the teacher'), $records[1]->identifier);
        $this->assertEquals(0, $records[1]->isfinal);
        $this->assertFalse(task\submit_to_originality::index_for($records[1]));
    }

    /**
     * Attachments are sent with the post.
     *
     * @covers \plagiarism_uniwise\local\activity\forum
     */
    public function test_attachments_are_part_of_the_post(): void {
        $post = $this->post('With attachment');
        get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($this->cm->id)->id, 'component' => 'mod_forum',
            'filearea' => 'attachment', 'itemid' => $post->id, 'filepath' => '/', 'filename' => 'essay.txt',
            'userid' => $this->student->id,
        ], 'Attached essay');
        forum_trigger_content_uploaded_event($post, $this->cm, 'test');

        scheduler::process_due((int) $post->created + scheduler::WAIT);

        $records = $this->records();
        $this->assertCount(2, $records);
        $this->assertEquals(['onlinetext', 'file'], array_column($records, 'submissiontype'));
        $this->assertEquals([1, 1], array_map('intval', array_column($records, 'isfinal')));
    }

    /**
     * Two posts by the same student are separate items with their own final.
     *
     * @covers \plagiarism_uniwise\local\activity\forum
     */
    public function test_each_post_is_its_own_item(): void {
        $first = $this->post('First post');
        $second = $this->post('Second post');

        $this->assertNotEquals($this->item($first)->id, $this->item($second)->id);
    }
}
