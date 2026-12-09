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
 * Timing rules for assignments.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise\local\activity;

use plagiarism_uniwise\local\scheduler;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/assign/locallib.php');

/**
 * Assignments: the item is one student's submission. Checks follow each submission, the final follows the end of
 * the student's submission period.
 *
 * Only submissions with status "submitted" are sent: with "Require students to click the submit button" a draft is
 * never sent, and without it every save counts as submitted, as it does in Moodle.
 */
class assign extends base {
    /** @var \assign|null The assignment, loaded on first use. */
    private ?\assign $assign = null;

    /**
     * The final is due 2 hours after the end of the student's submission period.
     *
     * The period ends at the cut-off date if set, otherwise the due date, after applying the student's user or group
     * override and extension. Without either date, or when the student last submitted after the period ended (late
     * submissions), the final follows that submission instead.
     *
     * @param \stdClass $item The item.
     * @return int
     */
    public function final_due(\stdClass $item): int {
        $assign = $this->get_assign();
        $userid = (int) $item->userid;

        // Applies the student's user or group override to their instance.
        $assign->update_effective_access($userid);
        $instance = $assign->get_instance($userid);
        $end = (int) (!empty($instance->cutoffdate) ? $instance->cutoffdate : $instance->duedate);

        $flags = $assign->get_user_flags($userid, false);
        if ($flags && (int) $flags->extensionduedate > $end) {
            $end = (int) $flags->extensionduedate;
        }

        if ($end === 0 || (int) $item->timechanged > $end) {
            $end = (int) $item->timechanged;
        }
        return $end + scheduler::WAIT;
    }

    /**
     * The student's current submission, if it is submitted: its online text and files.
     *
     * @param \stdClass $item The item.
     * @return array<int, array{type: string, identifier: string, filename: string}>
     */
    public function content(\stdClass $item): array {
        global $DB;

        $assign = $this->get_assign();
        $userid = (int) $item->userid;
        if (!empty($assign->get_instance()->teamsubmission)) {
            $submission = $assign->get_group_submission($userid, 0, false);
        } else {
            $submission = $assign->get_user_submission($userid, false);
        }
        if (!$submission || $submission->status !== ASSIGN_SUBMISSION_STATUS_SUBMITTED) {
            return [];
        }

        $content = [];
        $onlinetext = $DB->get_field('assignsubmission_onlinetext', 'onlinetext', ['submission' => $submission->id]);
        // The online text plugin passes the trimmed text to plagiarism_get_links().
        if ($onlinetext !== false && trim((string) $onlinetext) !== '') {
            $content[] = self::text_piece(trim((string) $onlinetext));
        }
        $context = \context_module::instance((int) $this->cm->id);
        $files = get_file_storage()->get_area_files(
            $context->id,
            'assignsubmission_file',
            'submission_files',
            (int) $submission->id,
            'id',
            false
        );
        foreach ($files as $file) {
            $content[] = self::file_piece($file);
        }
        return $content;
    }

    /**
     * Load the assignment.
     *
     * @return \assign
     */
    private function get_assign(): \assign {
        if ($this->assign === null) {
            $this->assign = new \assign(\context_module::instance((int) $this->cm->id), $this->cm, null);
        }
        return $this->assign;
    }
}
