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
 * Timing rules for workshops.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise\local\activity;

use plagiarism_uniwise\local\scheduler;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/workshop/locallib.php');

/**
 * Workshops: the item is one author's submission. Checks follow each save, the final follows the end of the
 * submission period: the submissions deadline or the switch to the assessment phase, whichever comes first.
 */
class workshop extends base {
    /**
     * The final is due 2 hours after the submission period ended.
     *
     * While the workshop is in the submission phase the period ends at the submissions deadline; without a deadline
     * the final waits for the phase switch, which schedules it (scheduler::period_ended()). Once the workshop has
     * left the submission phase, a due time set at the switch is kept.
     *
     * @param \stdClass $item The item.
     * @return int
     */
    public function final_due(\stdClass $item): int {
        global $DB;

        $workshop = $DB->get_record('workshop', ['id' => $this->cm->instance], 'id, phase, submissionend', MUST_EXIST);
        $deadline = (int) $workshop->submissionend;
        $changed = (int) $item->timechanged;

        if ((int) $workshop->phase <= \workshop::PHASE_SUBMISSION) {
            if ($deadline === 0) {
                return 0;
            }
            return max($deadline, $changed) + scheduler::WAIT;
        }

        // The submission phase is over: it ended at the deadline, or earlier at the phase switch.
        $due = $deadline > 0 ? max($deadline, $changed) + scheduler::WAIT : $changed + scheduler::WAIT;
        if (!empty($item->timefinaldue) && (int) $item->timefinaldue < $due) {
            $due = (int) $item->timefinaldue;
        }
        return $due;
    }

    /**
     * The author's current submission: its text and attachments.
     *
     * @param \stdClass $item The item.
     * @return array<int, array{type: string, identifier: string, filename: string}>
     */
    public function content(\stdClass $item): array {
        global $DB;

        $submissions = $DB->get_records(
            'workshop_submissions',
            ['workshopid' => $this->cm->instance, 'authorid' => $item->userid, 'example' => 0],
            'id DESC',
            'id, content',
            0,
            1
        );
        $submission = reset($submissions);
        if (!$submission) {
            return [];
        }

        $content = [];
        // The workshop renderer passes the content as stored to plagiarism_get_links().
        if (trim(strip_tags((string) $submission->content)) !== '') {
            $content[] = self::text_piece((string) $submission->content);
        }
        $context = \context_module::instance((int) $this->cm->id);
        $files = get_file_storage()->get_area_files(
            $context->id,
            'mod_workshop',
            'submission_attachment',
            (int) $submission->id,
            'id',
            false
        );
        foreach ($files as $file) {
            $content[] = self::file_piece($file);
        }
        return $content;
    }
}
