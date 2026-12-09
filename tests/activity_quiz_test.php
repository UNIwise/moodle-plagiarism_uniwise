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
 * Unit tests for the quiz essay timing rules.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise;

use plagiarism_uniwise\local\scheduler;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/uniwise/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

/**
 * Tests for quiz essays: a check after each finished attempt, one final after the quiz closes.
 *
 * @covers \plagiarism_uniwise\local\activity\quiz
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\plagiarism_uniwise\local\activity\quiz::class)]
final class activity_quiz_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * Enable the plugin for quizzes.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('originality_use', 1, 'plagiarism_uniwise');
        set_config('originality_mod_quiz', 1, 'plagiarism_uniwise');
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
    }

    /**
     * Create a quiz with one essay question and the plugin enabled.
     *
     * @param int $timeclose Close date, or 0.
     * @return \stdClass The quiz (with cmid).
     */
    private function create_quiz(int $timeclose): \stdClass {
        global $DB;
        /** @var \mod_quiz_generator $quizgenerator */
        $quizgenerator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $quiz = $quizgenerator->create_instance([
            'course' => $this->course->id, 'questionsperpage' => 0, 'sumgrades' => 1, 'timeclose' => $timeclose,
        ]);
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        $essay = $questiongenerator->create_question('essay', 'plain', ['category' => $category->id]);
        quiz_add_quiz_question($essay->id, $quiz);

        $DB->delete_records('plagiarism_uniwise_settings', ['cm' => $quiz->cmid]);
        $DB->insert_record('plagiarism_uniwise_settings', (object) [
            'cm' => $quiz->cmid, 'enabled' => 1, 'student_report' => 0, 'submit_on' => 0, 'index_documents' => 1,
        ]);
        return $quiz;
    }

    /**
     * Finish an attempt with an essay answer.
     *
     * @param \stdClass $quiz The quiz.
     * @param string $answer The essay answer.
     * @return string The response summary that identifies the essay.
     */
    private function attempt(\stdClass $quiz, string $answer): string {
        /** @var \mod_quiz_generator $quizgenerator */
        $quizgenerator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $this->setUser($this->student);
        $attempt = $quizgenerator->create_attempt($quiz->id, $this->student->id);
        $quizgenerator->submit_responses($attempt->id, [1 => $answer], false, true);
        return (string) \mod_quiz\quiz_attempt::create($attempt->id)->get_question_attempt(1)->get_response_summary();
    }

    /**
     * Get the student's item.
     *
     * @param \stdClass $quiz The quiz.
     * @return \stdClass
     */
    private function item(\stdClass $quiz): \stdClass {
        global $DB;
        return $DB->get_record(
            'plagiarism_uniwise_items',
            ['cm' => $quiz->cmid, 'userid' => $this->student->id],
            '*',
            MUST_EXIST
        );
    }

    /**
     * Get the records of the quiz, oldest first.
     *
     * @param \stdClass $quiz The quiz.
     * @return \stdClass[]
     */
    private function records(\stdClass $quiz): array {
        global $DB;
        return array_values($DB->get_records('plagiarism_uniwise_files', ['cm' => $quiz->cmid], 'id'));
    }

    /**
     * Each attempt gets a check; the final after the close date uses the latest attempt.
     *
     * @covers \plagiarism_uniwise\local\activity\quiz
     */
    public function test_checks_per_attempt_and_final_uses_latest_attempt(): void {
        $close = time() + 3 * DAYSECS;
        $quiz = $this->create_quiz($close);

        $first = $this->attempt($quiz, 'First attempt essay');
        $item = $this->item($quiz);
        $this->assertEquals($close + scheduler::WAIT, $item->timefinaldue);
        scheduler::process_due((int) $item->timecheck);

        $second = $this->attempt($quiz, 'Second attempt essay');
        scheduler::process_due((int) $this->item($quiz)->timecheck);

        scheduler::process_due($close + scheduler::WAIT);

        $records = $this->records($quiz);
        $this->assertCount(2, $records);
        $this->assertEquals([sha1($first), sha1($second)], array_column($records, 'identifier'));
        // The first attempt stays a check; the second is promoted to the final.
        $this->assertEquals([0, 1], array_map('intval', array_column($records, 'isfinal')));
        $this->assertTrue(task\submit_to_originality::index_for($records[1]));
    }

    /**
     * A user override with a later close date moves that student's final.
     *
     * @covers \plagiarism_uniwise\local\activity\quiz
     */
    public function test_user_override_moves_the_final(): void {
        $close = time() + DAYSECS;
        $quiz = $this->create_quiz($close);
        $this->setAdminUser();
        \mod_quiz\quiz_settings::create((int) $quiz->id)->get_override_manager()->save_override([
            'userid' => $this->student->id, 'timeclose' => $close + 2 * DAYSECS,
        ]);

        $this->attempt($quiz, 'Essay');

        $this->assertEquals($close + 2 * DAYSECS + scheduler::WAIT, $this->item($quiz)->timefinaldue);
    }

    /**
     * Without a close date the final goes 2 hours after the attempt; later attempts are checks.
     *
     * @covers \plagiarism_uniwise\local\activity\quiz
     */
    public function test_no_close_date_final_follows_attempt(): void {
        $quiz = $this->create_quiz(0);
        $this->attempt($quiz, 'Only attempt');
        $item = $this->item($quiz);
        $this->assertEquals((int) $item->timechanged + scheduler::WAIT, $item->timefinaldue);

        scheduler::process_due((int) $item->timefinaldue);
        $this->attempt($quiz, 'Another attempt');
        scheduler::process_due((int) $this->item($quiz)->timecheck);

        $this->assertEquals([1, 0], array_map('intval', array_column($this->records($quiz), 'isfinal')));
    }
}
