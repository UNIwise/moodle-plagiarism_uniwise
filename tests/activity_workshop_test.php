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
 * Unit tests for the workshop timing rules.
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
require_once($CFG->dirroot . '/mod/workshop/locallib.php');

/**
 * Tests for workshops: checks after each save, one final after the submission period.
 *
 * @covers \plagiarism_uniwise\local\activity\workshop
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\plagiarism_uniwise\local\activity\workshop::class)]
final class activity_workshop_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * Enable the plugin for workshops.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('originality_use', 1, 'plagiarism_uniwise');
        set_config('originality_mod_workshop', 1, 'plagiarism_uniwise');
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
    }

    /**
     * Create a workshop in the submission phase with the plugin enabled.
     *
     * @param int $deadline Submissions deadline, or 0.
     * @return \workshop
     */
    private function create_workshop(int $deadline): \workshop {
        global $DB;
        $record = $this->getDataGenerator()->create_module('workshop', [
            'course' => $this->course->id, 'submissionend' => $deadline, 'phase' => \workshop::PHASE_SUBMISSION,
        ]);
        $DB->delete_records('plagiarism_uniwise_settings', ['cm' => $record->cmid]);
        $DB->insert_record('plagiarism_uniwise_settings', (object) [
            'cm' => $record->cmid, 'enabled' => 1, 'student_report' => 0, 'submit_on' => 0, 'index_documents' => 1,
        ]);
        $cm = get_coursemodule_from_id('workshop', $record->cmid, 0, false, MUST_EXIST);
        $instance = $DB->get_record('workshop', ['id' => $cm->instance], '*', MUST_EXIST);
        return new \workshop($instance, $cm, $this->course);
    }

    /**
     * Save the student's submission, as the submission form does.
     *
     * @param \workshop $workshop The workshop.
     * @param string $text The submission text.
     */
    private function save(\workshop $workshop, string $text): void {
        global $DB;
        $existing = $DB->get_record('workshop_submissions', ['workshopid' => $workshop->id, 'authorid' => $this->student->id]);
        if ($existing) {
            $DB->set_field('workshop_submissions', 'content', $text, ['id' => $existing->id]);
            $submissionid = (int) $existing->id;
        } else {
            /** @var \mod_workshop_generator $generator */
            $generator = $this->getDataGenerator()->get_plugin_generator('mod_workshop');
            $submissionid = $generator->create_submission($workshop->id, $this->student->id, ['content' => $text]);
        }
        \mod_workshop\event\assessable_uploaded::create([
            'context' => $workshop->context,
            'objectid' => $submissionid,
            'other' => ['content' => $text, 'pathnamehashes' => []],
        ])->trigger();
    }

    /**
     * Get the student's item.
     *
     * @param \workshop $workshop The workshop.
     * @return \stdClass
     */
    private function item(\workshop $workshop): \stdClass {
        global $DB;
        return $DB->get_record(
            'plagiarism_uniwise_items',
            ['cm' => $workshop->cm->id, 'userid' => $this->student->id],
            '*',
            MUST_EXIST
        );
    }

    /**
     * Get the records of the workshop, oldest first.
     *
     * @param \workshop $workshop The workshop.
     * @return \stdClass[]
     */
    private function records(\workshop $workshop): array {
        global $DB;
        return array_values($DB->get_records('plagiarism_uniwise_files', ['cm' => $workshop->cm->id], 'id'));
    }

    /**
     * Saves fold into one check 2 hours later; the final is due 2 hours after the deadline.
     *
     * @covers \plagiarism_uniwise\local\activity\workshop
     */
    public function test_saves_fold_into_check_and_final_follows_deadline(): void {
        $deadline = time() + 3 * DAYSECS;
        $workshop = $this->create_workshop($deadline);
        $this->save($workshop, 'First save');
        $this->save($workshop, 'Second save');

        $item = $this->item($workshop);
        $this->assertEquals($deadline + scheduler::WAIT, $item->timefinaldue);
        $this->assertGreaterThan(0, $item->timecheck);

        scheduler::process_due((int) $item->timecheck);
        $records = $this->records($workshop);
        $this->assertCount(1, $records);
        $this->assertEquals(sha1('Second save'), $records[0]->identifier);
        $this->assertEquals(0, $records[0]->isfinal);

        scheduler::process_due($deadline + scheduler::WAIT);
        $records = $this->records($workshop);
        $this->assertCount(1, $records);
        $this->assertEquals(1, $records[0]->isfinal);
    }

    /**
     * Without a deadline the final waits for the switch to the assessment phase.
     *
     * @covers \plagiarism_uniwise\local\activity\workshop
     */
    public function test_phase_switch_ends_the_period(): void {
        $workshop = $this->create_workshop(0);
        $this->save($workshop, 'Undated workshop text');
        $this->assertEquals(0, $this->item($workshop)->timefinaldue);

        $before = time();
        $workshop->switch_phase(\workshop::PHASE_ASSESSMENT);

        $item = $this->item($workshop);
        $this->assertGreaterThanOrEqual($before + scheduler::WAIT, $item->timefinaldue);
        $this->assertLessThanOrEqual(time() + scheduler::WAIT, $item->timefinaldue);

        scheduler::process_due((int) $item->timefinaldue);
        $records = $this->records($workshop);
        $this->assertCount(1, $records);
        $this->assertEquals(1, $records[0]->isfinal);
        $this->assertTrue(task\submit_to_originality::index_for($records[0]));
    }

    /**
     * Switching phase before the deadline brings the final forward.
     *
     * @covers \plagiarism_uniwise\local\activity\workshop
     */
    public function test_early_phase_switch_brings_final_forward(): void {
        $deadline = time() + 5 * DAYSECS;
        $workshop = $this->create_workshop($deadline);
        $this->save($workshop, 'Text');

        $workshop->switch_phase(\workshop::PHASE_ASSESSMENT);

        $this->assertLessThanOrEqual(time() + scheduler::WAIT, $this->item($workshop)->timefinaldue);
        // Recomputing (for example after the settings are saved) keeps the earlier time.
        scheduler::recompute_final_due(get_coursemodule_from_id('workshop', $workshop->cm->id, 0, false, MUST_EXIST));
        $this->assertLessThanOrEqual(time() + scheduler::WAIT, $this->item($workshop)->timefinaldue);
    }

    /**
     * A change after the final is a check.
     *
     * @covers \plagiarism_uniwise\local\activity\workshop
     */
    public function test_change_after_final_is_a_check(): void {
        $deadline = time() + DAYSECS;
        $workshop = $this->create_workshop($deadline);
        $this->save($workshop, 'Final workshop text');
        scheduler::process_due($deadline + scheduler::WAIT);

        $this->save($workshop, 'Edited by the teacher later');
        $item = $this->item($workshop);
        scheduler::process_due((int) $item->timecheck);

        $records = $this->records($workshop);
        $this->assertCount(2, $records);
        $this->assertEquals([1, 0], array_map('intval', array_column($records, 'isfinal')));
        $this->assertEquals(plagiarism_plugin_uniwise::STATUS_PENDING, $records[1]->status);
    }
}
