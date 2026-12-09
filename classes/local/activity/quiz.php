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
 * Timing rules for quiz essays.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise\local\activity;

use plagiarism_uniwise\local\scheduler;
use plagiarism_uniwise\onlinetext_finder;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/question/engine/lib.php');

/**
 * Quizzes: the item is one student's essay answers. Checks follow each finished attempt, the final follows the quiz
 * close date and uses the latest finished attempt.
 */
class quiz extends base {
    /**
     * The final is due 2 hours after the quiz closes for the student (with user and group overrides).
     *
     * Without a close date, or when the student last finished an attempt after it, the final follows that attempt.
     *
     * @param \stdClass $item The item.
     * @return int
     */
    public function final_due(\stdClass $item): int {
        $quiz = \mod_quiz\quiz_settings::create((int) $this->cm->instance, (int) $item->userid)->get_quiz();
        $end = (int) $quiz->timeclose;
        if ($end === 0 || (int) $item->timechanged > $end) {
            $end = (int) $item->timechanged;
        }
        return $end + scheduler::WAIT;
    }

    /**
     * The essay answers and attachments of the student's latest finished attempt.
     *
     * @param \stdClass $item The item.
     * @return array<int, array{type: string, identifier: string, filename: string}>
     */
    public function content(\stdClass $item): array {
        global $DB;

        // Moodle 5.0 added the "submitted" state for attempts that wait for grading; earlier versions use "finished".
        $attempts = $DB->get_records_select(
            'quiz_attempts',
            "quiz = :quiz AND userid = :userid AND preview = 0 AND state IN ('finished', 'submitted')",
            ['quiz' => $this->cm->instance, 'userid' => $item->userid],
            'attempt DESC',
            'id, uniqueid',
            0,
            1
        );
        $attempt = reset($attempts);
        if (!$attempt) {
            return [];
        }

        $context = \context_module::instance((int) $this->cm->id);
        $quba = \question_engine::load_questions_usage_by_activity((int) $attempt->uniqueid);
        $content = [];
        foreach ($quba->get_slots() as $slot) {
            $qa = $quba->get_question_attempt($slot);
            if ($qa->get_question()->get_type_name() !== 'essay') {
                continue;
            }
            // The essay renderer links reports by the response summary, so that identifies the text.
            $summary = onlinetext_finder::essay_response_summary($qa);
            if ($summary !== null && onlinetext_finder::essay_answer_text($qa) !== '') {
                $content[] = ['type' => 'onlinetext', 'identifier' => sha1($summary), 'filename' => 'onlinetext'];
            }
            foreach ($qa->get_last_qt_files('attachments', $context->id) as $file) {
                if (!$file->is_directory()) {
                    $content[] = self::file_piece($file);
                }
            }
        }
        return $content;
    }
}
