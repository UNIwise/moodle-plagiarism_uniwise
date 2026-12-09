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
 * Event observers for plagiarism_uniwise.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\core\event\assessable_uploaded',
        'callback'  => '\plagiarism_uniwise\observer::assessable_uploaded',
    ],
    [
        'eventname' => '\core\event\assessable_submitted',
        'callback'  => '\plagiarism_uniwise\observer::assessable_submitted',
    ],
    [
        'eventname' => '\mod_assign\event\assessable_submitted',
        'callback'  => '\plagiarism_uniwise\observer::assessable_submitted',
    ],
    [
        'eventname' => '\mod_assign\event\submission_removed',
        'callback'  => '\plagiarism_uniwise\observer::submission_removed',
    ],
    [
        'eventname' => '\mod_assign\event\submission_graded',
        'callback'  => '\plagiarism_uniwise\observer::submission_graded',
    ],
    [
        'eventname' => '\mod_quiz\event\attempt_submitted',
        'callback'  => '\plagiarism_uniwise\observer::attempt_submitted',
    ],
    [
        'eventname' => '\core\event\course_module_deleted',
        'callback'  => '\plagiarism_uniwise\observer::course_module_deleted',
    ],
    [
        'eventname' => '\core\event\course_content_deleted',
        'callback'  => '\plagiarism_uniwise\observer::course_content_deleted',
    ],
    // Dates that decide when finals are due.
    [
        'eventname' => '\core\event\course_module_updated',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_assign\event\extension_granted',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_assign\event\user_override_created',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_assign\event\user_override_updated',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_assign\event\user_override_deleted',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_assign\event\group_override_created',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_assign\event\group_override_updated',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_assign\event\group_override_deleted',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_quiz\event\user_override_created',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_quiz\event\user_override_updated',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_quiz\event\user_override_deleted',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_quiz\event\group_override_created',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_quiz\event\group_override_updated',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_quiz\event\group_override_deleted',
        'callback'  => '\plagiarism_uniwise\observer::dates_changed',
    ],
    [
        'eventname' => '\mod_workshop\event\phase_switched',
        'callback'  => '\plagiarism_uniwise\observer::workshop_phase_switched',
    ],
    [
        'eventname' => '\mod_workshop\event\phase_automatically_switched',
        'callback'  => '\plagiarism_uniwise\observer::workshop_phase_switched',
    ],
];
