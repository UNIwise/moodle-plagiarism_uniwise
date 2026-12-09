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
 * Unit tests for the plagiarism_uniwise main lib.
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
 * Tests for the plagiarism_plugin_uniwise class and helper functions.
 *
 * @covers \plagiarism_plugin_uniwise
 * @covers ::plagiarism_uniwise_submit_text
 * @covers ::plagiarism_uniwise_submit_file
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\plagiarism_plugin_uniwise::class)]
final class lib_test extends \advanced_testcase {
    use api_mock_trait;

    /**
     * Clear the API results cached by get_links(), since tests reuse course module IDs.
     */
    protected function setUp(): void {
        parent::setUp();
        \plagiarism_plugin_uniwise::reset_request_cache();
    }

    /**
     * Helper: set or update the per-activity originality settings.
     *
     * Uses the plugin's own save_activity_settings() to avoid duplicate-key
     * violations from the coursemodule_edit_post_actions callback.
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

    // Tests for is_module_supported().

    /**
     * Test is_module_supported returns true for an enabled module.
     *
     * @covers \plagiarism_plugin_uniwise::is_module_supported
     */
    public function test_is_module_supported_returns_true_for_enabled_module(): void {
        $this->resetAfterTest();

        set_config('originality_mod_assign', 1, 'plagiarism_uniwise');

        $this->assertTrue(\plagiarism_plugin_uniwise::is_module_supported('assign'));
    }

    /**
     * Test is_module_supported strips the mod_ prefix.
     *
     * @covers \plagiarism_plugin_uniwise::is_module_supported
     */
    public function test_is_module_supported_strips_mod_prefix(): void {
        $this->resetAfterTest();

        set_config('originality_mod_forum', 1, 'plagiarism_uniwise');

        $this->assertTrue(\plagiarism_plugin_uniwise::is_module_supported('mod_forum'));
    }

    /**
     * Test is_module_supported returns false for a disabled module.
     *
     * @covers \plagiarism_plugin_uniwise::is_module_supported
     */
    public function test_is_module_supported_returns_false_for_disabled_module(): void {
        $this->resetAfterTest();

        set_config('originality_mod_assign', 0, 'plagiarism_uniwise');

        $this->assertFalse(\plagiarism_plugin_uniwise::is_module_supported('assign'));
    }

    /**
     * Test is_module_supported returns false for an unknown module.
     *
     * @covers \plagiarism_plugin_uniwise::is_module_supported
     */
    public function test_is_module_supported_returns_false_for_unknown_module(): void {
        $this->resetAfterTest();

        $this->assertFalse(\plagiarism_plugin_uniwise::is_module_supported('chat'));
        $this->assertFalse(\plagiarism_plugin_uniwise::is_module_supported('mod_chat'));
    }

    /**
     * Test is_module_supported uses explicitly passed settings.
     *
     * @covers \plagiarism_plugin_uniwise::is_module_supported
     */
    public function test_is_module_supported_uses_passed_settings(): void {
        $this->resetAfterTest();

        $settings = ['originality_mod_workshop' => 1];
        $this->assertTrue(\plagiarism_plugin_uniwise::is_module_supported('workshop', $settings));

        $settings = ['originality_mod_workshop' => 0];
        $this->assertFalse(\plagiarism_plugin_uniwise::is_module_supported('workshop', $settings));
    }

    /**
     * Test is_module_supported for all supported modules.
     *
     * @covers \plagiarism_plugin_uniwise::is_module_supported
     */
    public function test_is_module_supported_all_supported_modules(): void {
        $this->resetAfterTest();

        $settings = [
            'originality_mod_assign' => 1,
            'originality_mod_forum' => 1,
            'originality_mod_workshop' => 1,
            'originality_mod_quiz' => 1,
        ];

        foreach (\plagiarism_plugin_uniwise::SUPPORTED_MODULES as $mod) {
            $this->assertTrue(
                \plagiarism_plugin_uniwise::is_module_supported($mod, $settings),
                "Module '$mod' should be supported."
            );
        }
    }

    // Tests for save_activity_settings().

    /**
     * Test save_activity_settings inserts a new record.
     *
     * @covers \plagiarism_plugin_uniwise::save_activity_settings
     */
    public function test_save_activity_settings_inserts_new_record(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $this->set_activity_settings($assign->cmid, 1, 1, 0);

        $record = $DB->get_record('plagiarism_uniwise_settings', ['cm' => $assign->cmid]);
        $this->assertNotEmpty($record);
        $this->assertEquals(1, (int) $record->enabled);
        $this->assertEquals(1, (int) $record->student_report);
        $this->assertEquals(0, (int) $record->submit_on);
    }

    /**
     * Test save_activity_settings updates an existing record.
     *
     * @covers \plagiarism_plugin_uniwise::save_activity_settings
     */
    public function test_save_activity_settings_updates_existing_record(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        // First save: disabled.
        $this->set_activity_settings($assign->cmid, 0, 0, 0);

        // Second save: enabled with all options.
        $this->set_activity_settings($assign->cmid, 1, 1, 1);

        $record = $DB->get_record('plagiarism_uniwise_settings', ['cm' => $assign->cmid]);
        $this->assertEquals(1, (int) $record->enabled);
        $this->assertEquals(1, (int) $record->student_report);
        $this->assertEquals(1, (int) $record->submit_on);
    }

    /**
     * Test save_activity_settings defaults unchecked checkboxes to 0.
     *
     * @covers \plagiarism_plugin_uniwise::save_activity_settings
     */
    public function test_save_activity_settings_defaults_unchecked_checkboxes(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        // Submit with no checkbox fields (simulates unchecked).
        $data = new \stdClass();
        $data->coursemodule = $assign->cmid;

        $plugin = new \plagiarism_plugin_uniwise();
        $plugin->save_activity_settings($data);

        $record = $DB->get_record('plagiarism_uniwise_settings', ['cm' => $assign->cmid]);
        $this->assertNotEmpty($record);
        $this->assertEquals(0, (int) $record->enabled);
        $this->assertEquals(0, (int) $record->student_report);
        $this->assertEquals(0, (int) $record->submit_on);
    }

    /**
     * Test save_activity_settings does nothing when no coursemodule is set.
     *
     * @covers \plagiarism_plugin_uniwise::save_activity_settings
     */
    public function test_save_activity_settings_no_coursemodule_does_nothing(): void {
        global $DB;
        $this->resetAfterTest();

        $countbefore = $DB->count_records('plagiarism_uniwise_settings');

        $data = new \stdClass();
        $data->originality_enabled = 1;

        $plugin = new \plagiarism_plugin_uniwise();
        $plugin->save_activity_settings($data);

        $countafter = $DB->count_records('plagiarism_uniwise_settings');
        $this->assertEquals($countbefore, $countafter);
    }

    // Tests for can_user_view_report().

    /**
     * Test can_user_view_report allows teachers.
     *
     * @covers \plagiarism_plugin_uniwise::can_user_view_report
     */
    public function test_can_user_view_report_teacher_always_allowed(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $this->setUser($teacher);

        $this->assertTrue(
            \plagiarism_plugin_uniwise::can_user_view_report($assign->cmid, $student->id)
        );
    }

    /**
     * Test can_user_view_report denies students by default.
     *
     * @covers \plagiarism_plugin_uniwise::can_user_view_report
     */
    public function test_can_user_view_report_student_denied_by_default(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $this->setUser($student);

        $this->assertFalse(
            \plagiarism_plugin_uniwise::can_user_view_report($assign->cmid, $student->id)
        );
    }

    /**
     * Test can_user_view_report allows students with both settings enabled.
     *
     * @covers \plagiarism_plugin_uniwise::can_user_view_report
     */
    public function test_can_user_view_report_student_allowed_with_both_settings(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        set_config('originality_student_report', 1, 'plagiarism_uniwise');
        $this->set_activity_settings($assign->cmid, 1, 1, 0);

        $this->setUser($student);

        $this->assertTrue(
            \plagiarism_plugin_uniwise::can_user_view_report($assign->cmid, $student->id)
        );
    }

    /**
     * Test can_user_view_report denies students without the global setting.
     *
     * @covers \plagiarism_plugin_uniwise::can_user_view_report
     */
    public function test_can_user_view_report_student_denied_without_global_setting(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        set_config('originality_student_report', 0, 'plagiarism_uniwise');
        $this->set_activity_settings($assign->cmid, 1, 1, 0);

        $this->setUser($student);

        $this->assertFalse(
            \plagiarism_plugin_uniwise::can_user_view_report($assign->cmid, $student->id)
        );
    }

    /**
     * Test can_user_view_report denies students without the activity setting.
     *
     * @covers \plagiarism_plugin_uniwise::can_user_view_report
     */
    public function test_can_user_view_report_student_denied_without_activity_setting(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        set_config('originality_student_report', 1, 'plagiarism_uniwise');
        $this->set_activity_settings($assign->cmid, 1, 0, 0);

        $this->setUser($student);

        $this->assertFalse(
            \plagiarism_plugin_uniwise::can_user_view_report($assign->cmid, $student->id)
        );
    }

    /**
     * Test can_user_view_report denies another student.
     *
     * @covers \plagiarism_plugin_uniwise::can_user_view_report
     */
    public function test_can_user_view_report_other_student_denied(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student1 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        set_config('originality_student_report', 1, 'plagiarism_uniwise');
        $this->set_activity_settings($assign->cmid, 1, 1, 0);

        $this->setUser($student2);

        $this->assertFalse(
            \plagiarism_plugin_uniwise::can_user_view_report($assign->cmid, $student1->id)
        );
    }

    // Tests for get_module_name().

    /**
     * Test get_module_name returns the correct name.
     *
     * @covers \plagiarism_plugin_uniwise::get_module_name
     */
    public function test_get_module_name_returns_correct_name(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $name = \plagiarism_plugin_uniwise::get_module_name($assign->cmid);
        $this->assertEquals('assign', $name);
    }

    /**
     * Test get_module_name returns empty for an invalid cmid.
     *
     * @covers \plagiarism_plugin_uniwise::get_module_name
     */
    public function test_get_module_name_returns_empty_for_invalid_cmid(): void {
        $this->resetAfterTest();

        $name = \plagiarism_plugin_uniwise::get_module_name(999999);
        $this->assertEquals('', $name);
    }

    // Tests for get_links().

    /**
     * Test get_links returns empty when the plugin is disabled.
     *
     * @covers \plagiarism_plugin_uniwise::get_links
     */
    public function test_get_links_returns_empty_when_plugin_disabled(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $plugin = new \plagiarism_plugin_uniwise();
        $output = $plugin->get_links([
            'cmid' => $assign->cmid,
            'userid' => $student->id,
            'file' => null,
            'content' => '',
        ]);

        $this->assertEquals('', $output);
    }

    /**
     * Test get_links returns empty when there is no identifier.
     *
     * @covers \plagiarism_plugin_uniwise::get_links
     */
    public function test_get_links_returns_empty_when_no_identifier(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $this->set_activity_settings($assign->cmid, 1, 0, 0);

        $plugin = new \plagiarism_plugin_uniwise();
        $output = $plugin->get_links([
            'cmid' => $assign->cmid,
            'userid' => $student->id,
        ]);

        $this->assertEquals('', $output);
    }

    /**
     * Test get_links returns empty when there is no file record.
     *
     * @covers \plagiarism_plugin_uniwise::get_links
     */
    public function test_get_links_returns_empty_when_no_file_record(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $this->set_activity_settings($assign->cmid, 1, 0, 0);

        $plugin = new \plagiarism_plugin_uniwise();
        $output = $plugin->get_links([
            'cmid' => $assign->cmid,
            'userid' => $student->id,
            'content' => 'some text that has no matching record',
        ]);

        $this->assertEquals('', $output);
    }

    /**
     * Test get_links shows status from a local record.
     *
     * @covers \plagiarism_plugin_uniwise::get_links
     */
    public function test_get_links_shows_status_from_local_record(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $this->set_activity_settings($assign->cmid, 1, 0, 0);

        $content = 'Test online text submission';
        $identifier = sha1($content);

        $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => $identifier,
            'filename' => 'onlinetext',
            'submissiontype' => 'onlinetext',
            'status' => 2,
            'score' => 45,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $this->setUser($teacher);

        $plugin = new \plagiarism_plugin_uniwise();
        $output = $plugin->get_links([
            'cmid' => $assign->cmid,
            'userid' => $student->id,
            'content' => $content,
        ]);

        $this->assertStringContainsString('<div class="plagiarism-uniwise">', $output);
        $this->assertStringContainsString('Status: Complete', $output);
        $this->assertStringContainsString('Similarity: 45%', $output);
        $this->assertStringNotContainsString('plagiarism-uniwise-report', $output);
    }

    /**
     * Test get_links falls back to a report link for a completed local record that the API search did not return.
     *
     * @covers \plagiarism_plugin_uniwise::get_links
     */
    public function test_get_links_shows_report_link_from_local_record(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $this->set_activity_settings($assign->cmid, 1, 0, 0);

        $content = 'Test online text submission';
        $identifier = sha1($content);

        $recordid = $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => $identifier,
            'filename' => 'onlinetext',
            'submissiontype' => 'onlinetext',
            'externalid' => '1234',
            'status' => 2,
            'score' => 45,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $this->setUser($teacher);

        // No API is configured, so the search fails and get_links falls back to the local record.
        $plugin = new \plagiarism_plugin_uniwise();
        $output = $plugin->get_links([
            'cmid' => $assign->cmid,
            'userid' => $student->id,
            'content' => $content,
        ]);

        $this->assertStringContainsString('plagiarism-uniwise-report', $output);
        $this->assertStringContainsString('/plagiarism/uniwise/report.php?id=' . $recordid, $output);
        $this->assertStringContainsString('Status: Complete', $output);
        $this->assertStringContainsString('Similarity: 45%', $output);
    }

    /**
     * Test get_links resolves the course module from a context ID, as passed by the essay question renderer.
     *
     * @covers \plagiarism_plugin_uniwise::get_links
     * @covers \plagiarism_plugin_uniwise::get_cmid_from_linkarray
     */
    public function test_get_links_resolves_cmid_from_context(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);

        $this->set_activity_settings($quiz->cmid, 1, 0, 0);

        $content = 'Essay response summary';
        $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $quiz->cmid,
            'userid' => $student->id,
            'identifier' => sha1($content),
            'filename' => 'onlinetext',
            'submissiontype' => 'onlinetext',
            'status' => 2,
            'score' => 12,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $this->setUser($teacher);

        $plugin = new \plagiarism_plugin_uniwise();
        $output = $plugin->get_links([
            'context' => \context_module::instance($quiz->cmid)->id,
            'component' => 'qtype_essay',
            'area' => 1,
            'itemid' => 1,
            'userid' => $student->id,
            'content' => $content,
        ]);

        $this->assertStringContainsString('12%', $output);
    }

    /**
     * Test get_links returns empty for a link array without a module context, such as a question preview.
     *
     * @covers \plagiarism_plugin_uniwise::get_links
     * @covers \plagiarism_plugin_uniwise::get_cmid_from_linkarray
     */
    public function test_get_links_returns_empty_without_module_context(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();

        $plugin = new \plagiarism_plugin_uniwise();
        $this->assertSame('', $plugin->get_links([
            'context' => \context_course::instance($course->id)->id,
            'userid' => 2,
            'content' => 'Preview',
        ]));
        $this->assertSame('', $plugin->get_links(['userid' => 2, 'content' => 'No context']));
    }

    // Tests for print_disclosure().

    /**
     * Test print_disclosure returns empty when the plugin is disabled.
     *
     * @covers \plagiarism_plugin_uniwise::print_disclosure
     */
    public function test_print_disclosure_returns_empty_when_disabled(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        set_config('originality_use', 0, 'plagiarism_uniwise');

        $plugin = new \plagiarism_plugin_uniwise();
        $output = $plugin->print_disclosure($assign->cmid);

        $this->assertEquals('', $output);
    }

    /**
     * Test print_disclosure returns empty when the activity is disabled.
     *
     * @covers \plagiarism_plugin_uniwise::print_disclosure
     */
    public function test_print_disclosure_returns_empty_when_activity_disabled(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        set_config('originality_use', 1, 'plagiarism_uniwise');
        $this->set_activity_settings($assign->cmid, 0, 0, 0);

        $plugin = new \plagiarism_plugin_uniwise();
        $output = $plugin->print_disclosure($assign->cmid);

        $this->assertEquals('', $output);
    }

    // Tests for plagiarism_uniwise_submit_text().

    /**
     * Test submit_text creates a record and queues a task.
     *
     * @covers ::plagiarism_uniwise_submit_text
     */
    public function test_submit_text_creates_record_and_queues_task(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $content = 'This is some online text to check for plagiarism.';
        $identifier = sha1($content);

        plagiarism_uniwise_submit_text($content, $assign->cmid, $student->id);

        $record = $DB->get_record('plagiarism_uniwise_files', [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => $identifier,
        ]);
        $this->assertNotEmpty($record);
        $this->assertEquals('onlinetext', $record->submissiontype);
        $this->assertEquals('onlinetext', $record->filename);
        $this->assertEquals(0, (int) $record->status);
        $this->assertEquals(0, (int) $record->attempts);

        $tasks = $DB->get_records('task_adhoc', [
            'classname' => '\\plagiarism_uniwise\\task\\submit_to_originality',
        ]);
        $this->assertNotEmpty($tasks);
    }

    /**
     * Test submit_text skips a duplicate submission.
     *
     * @covers ::plagiarism_uniwise_submit_text
     */
    public function test_submit_text_skips_duplicate(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $content = 'Duplicate test content';
        $identifier = sha1($content);

        $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => $identifier,
            'filename' => 'onlinetext',
            'submissiontype' => 'onlinetext',
            'status' => 1,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        plagiarism_uniwise_submit_text($content, $assign->cmid, $student->id);

        $count = $DB->count_records('plagiarism_uniwise_files', [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => $identifier,
        ]);
        $this->assertEquals(1, $count);
    }

    /**
     * Test submit_text resubmits on error status.
     *
     * @covers ::plagiarism_uniwise_submit_text
     */
    public function test_submit_text_resubmits_on_error_status(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $content = 'Resubmit test content';
        $identifier = sha1($content);

        $DB->insert_record('plagiarism_uniwise_files', (object) [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => $identifier,
            'filename' => 'onlinetext',
            'submissiontype' => 'onlinetext',
            'status' => 3,
            'attempts' => 5,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        plagiarism_uniwise_submit_text($content, $assign->cmid, $student->id);

        $record = $DB->get_record('plagiarism_uniwise_files', [
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'identifier' => $identifier,
        ]);
        $this->assertEquals(0, (int) $record->status);
    }

    // SUPPORTED_MODULES constant.

    /**
     * Test SUPPORTED_MODULES contains expected values.
     *
     * @covers \plagiarism_plugin_uniwise
     */
    public function test_supported_modules_contains_expected_values(): void {
        $expected = ['assign', 'forum', 'workshop', 'quiz'];
        $this->assertEquals($expected, \plagiarism_plugin_uniwise::SUPPORTED_MODULES);
    }

    // Tests for results refreshed from the API.

    /**
     * Create an assignment with Originality enabled, a teacher and a student.
     *
     * @return array{0: \stdClass, 1: \stdClass, 2: \stdClass} [assignment, teacher, student]
     */
    private function create_assignment(): array {
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $this->set_activity_settings($assign->cmid, 1, 0, 0);
        return [$assign, $teacher, $student];
    }

    /**
     * Create an online text record.
     *
     * @param int $cmid Course module ID.
     * @param int $userid Author.
     * @param string $content The text, which identifies the record.
     * @param mixed[] $fields Fields to set on the record.
     * @return int Record ID.
     */
    private function create_record(int $cmid, int $userid, string $content, array $fields): int {
        global $DB;
        return $DB->insert_record('plagiarism_uniwise_files', (object) array_merge([
            'cm' => $cmid,
            'userid' => $userid,
            'identifier' => sha1($content),
            'filename' => 'onlinetext',
            'submissiontype' => 'onlinetext',
            'status' => \plagiarism_plugin_uniwise::STATUS_SUBMITTED,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ], $fields));
    }

    /**
     * Test get_links shows an available (preliminary) result as complete, and keeps it marked for further polling.
     *
     * @covers \plagiarism_plugin_uniwise::get_links
     * @covers ::plagiarism_uniwise_update_from_document
     */
    public function test_get_links_shows_available_result_as_complete(): void {
        global $DB;
        $this->resetAfterTest();

        [$assign, $teacher, $student] = $this->create_assignment();
        $recordid = $this->create_record($assign->cmid, $student->id, 'Essay text', ['externalid' => '501']);
        $this->configure_api();
        $this->queue_api_responses([
            ['documents' => [$this->api_document('501', 'available', 0.37)], 'hasMore' => false],
        ]);

        $this->setUser($teacher);
        $output = (new \plagiarism_plugin_uniwise())->get_links([
            'cmid' => $assign->cmid,
            'userid' => $student->id,
            'content' => 'Essay text',
        ]);

        $this->assertStringContainsString('Status: Complete', $output);
        $this->assertStringContainsString('Similarity: 37%', $output);
        $this->assertStringContainsString('/plagiarism/uniwise/report.php?id=' . $recordid, $output);

        $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $recordid]);
        $this->assertEquals(\plagiarism_plugin_uniwise::STATUS_PRELIMINARY, $record->status);
        $this->assertEquals(37, $record->score);
    }

    /**
     * Test get_links says whether a scheduled item's report is a check or the final, and labels nothing else.
     *
     * @covers \plagiarism_plugin_uniwise::get_links
     */
    public function test_get_links_labels_check_and_final_reports(): void {
        $this->resetAfterTest();

        [$assign, $teacher, $student] = $this->create_assignment();
        $fields = ['status' => \plagiarism_plugin_uniwise::STATUS_COMPLETE, 'score' => 12];
        $this->create_record($assign->cmid, $student->id, 'Checked text', $fields + ['itemid' => 7, 'isfinal' => 0]);
        $this->create_record($assign->cmid, $student->id, 'Final text', $fields + ['itemid' => 7, 'isfinal' => 1]);
        $this->create_record($assign->cmid, $student->id, 'Legacy text', $fields + ['itemid' => 0, 'isfinal' => 1]);
        $this->setUser($teacher);
        $plugin = new \plagiarism_plugin_uniwise();

        $output = $plugin->get_links(['cmid' => $assign->cmid, 'userid' => $student->id, 'content' => 'Checked text']);
        $this->assertStringContainsString('Report: Check', $output);

        $output = $plugin->get_links(['cmid' => $assign->cmid, 'userid' => $student->id, 'content' => 'Final text']);
        $this->assertStringContainsString('Report: Final', $output);

        $output = $plugin->get_links(['cmid' => $assign->cmid, 'userid' => $student->id, 'content' => 'Legacy text']);
        $this->assertStringContainsString('Similarity: 12%', $output);
        $this->assertStringNotContainsString('Report:', $output);
    }

    /**
     * Test get_links shows when a scheduled record will be sent.
     *
     * @covers \plagiarism_plugin_uniwise::get_links
     */
    public function test_get_links_shows_scheduled_time(): void {
        global $DB;
        $this->resetAfterTest();

        [$assign, $teacher, $student] = $this->create_assignment();
        $due = time() + DAYSECS;
        $itemid = $DB->insert_record('plagiarism_uniwise_items', (object) [
            'cm' => $assign->cmid, 'userid' => $student->id, 'objectid' => 0, 'timechanged' => time(),
            'timecheck' => $due, 'timefinaldue' => $due + DAYSECS, 'timefinal' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $this->create_record($assign->cmid, $student->id, 'Waiting text', [
            'status' => \plagiarism_plugin_uniwise::STATUS_SCHEDULED, 'itemid' => $itemid,
        ]);
        $this->setUser($teacher);

        $output = (new \plagiarism_plugin_uniwise())->get_links([
            'cmid' => $assign->cmid, 'userid' => $student->id, 'content' => 'Waiting text',
        ]);

        $expected = userdate($due, get_string('strftimedatetimeshort', 'langconfig'));
        $this->assertStringContainsString('Scheduled for ' . $expected, $output);
        $this->assertStringNotContainsString('View full report', $output);
    }

    /**
     * Test get_links looks up a document that a successful search did not return, instead of showing stale data.
     *
     * @covers \plagiarism_plugin_uniwise::get_links
     */
    public function test_get_links_looks_up_document_missing_from_search(): void {
        global $DB;
        $this->resetAfterTest();

        [$assign, $teacher, $student] = $this->create_assignment();
        $recordid = $this->create_record($assign->cmid, $student->id, 'Essay text', ['externalid' => '502']);
        $this->configure_api();
        $this->queue_api_responses([
            ['documents' => [$this->api_document('999', 'complete', 0.10)], 'hasMore' => false],
            $this->api_document('502', 'complete', 0.20),
        ]);

        $this->setUser($teacher);
        $output = (new \plagiarism_plugin_uniwise())->get_links([
            'cmid' => $assign->cmid,
            'userid' => $student->id,
            'content' => 'Essay text',
        ]);

        $this->assertStringContainsString('Status: Complete', $output);
        $this->assertStringContainsString('Similarity: 20%', $output);
        $this->assertEquals(
            \plagiarism_plugin_uniwise::STATUS_COMPLETE,
            $DB->get_field('plagiarism_uniwise_files', 'status', ['id' => $recordid])
        );
    }

    /**
     * Test a record whose document was deleted from Originality shows an error and no report link.
     *
     * @covers \plagiarism_plugin_uniwise::get_links
     * @covers ::plagiarism_uniwise_mark_document_missing
     */
    public function test_get_links_hides_report_link_for_missing_document(): void {
        global $DB;
        $this->resetAfterTest();

        [$assign, $teacher, $student] = $this->create_assignment();
        $recordid = $this->create_record($assign->cmid, $student->id, 'Essay text', [
            'externalid' => '503',
            'status' => \plagiarism_plugin_uniwise::STATUS_COMPLETE,
            'score' => 92,
            'reporturl' => 'https://viewer.example.com/?token=503',
        ]);

        $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $recordid]);
        plagiarism_uniwise_mark_document_missing($record);

        $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $recordid]);
        $this->assertEquals(\plagiarism_plugin_uniwise::STATUS_ERROR, $record->status);
        $this->assertEquals(get_string('documentmissing', 'plagiarism_uniwise'), $record->errorresponse);
        $this->assertNull($record->reporturl);

        // No API is configured, so the stored status is shown.
        $this->setUser($teacher);
        $output = (new \plagiarism_plugin_uniwise())->get_links([
            'cmid' => $assign->cmid,
            'userid' => $student->id,
            'content' => 'Essay text',
        ]);
        $this->assertStringContainsString('Status: Error', $output);
        $this->assertStringNotContainsString('plagiarism-uniwise-report', $output);
        $this->assertStringNotContainsString('92%', $output);
    }

    /**
     * Test a record is only saved when the API result changes it.
     *
     * @covers ::plagiarism_uniwise_update_from_document
     */
    public function test_update_from_document_saves_only_changes(): void {
        global $DB;
        $this->resetAfterTest();

        [$assign, , $student] = $this->create_assignment();
        $recordid = $this->create_record($assign->cmid, $student->id, 'Essay text', [
            'externalid' => '504',
            'status' => \plagiarism_plugin_uniwise::STATUS_COMPLETE,
            'score' => 40,
            'reporturl' => 'https://viewer.example.com/?token=old',
            'timemodified' => 1000,
        ]);

        // Same status and score; only the viewer link differs, which changes on every API call.
        $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $recordid]);
        plagiarism_uniwise_update_from_document($record, $this->api_document('504', 'complete', 0.40));
        $this->assertEquals(1000, $DB->get_field('plagiarism_uniwise_files', 'timemodified', ['id' => $recordid]));

        plagiarism_uniwise_update_from_document($record, $this->api_document('504', 'complete', 0.55));
        $record = $DB->get_record('plagiarism_uniwise_files', ['id' => $recordid]);
        $this->assertEquals(55, $record->score);
        $this->assertGreaterThan(1000, $record->timemodified);
    }
}
