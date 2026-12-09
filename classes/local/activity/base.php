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
 * Activity rules for scheduled checks and finals.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise\local\activity;

/**
 * How an activity type decides when an item's final is due and what its current content is.
 *
 * An item is a forum post, or one student's work in an assignment, workshop or quiz.
 */
abstract class base {
    /** @var string[] Activity classes replaced in unit tests, keyed by module name. */
    private static array $testoverrides = [];

    /**
     * Constructor.
     *
     * @param \stdClass $cm The course module (with modname and instance).
     */
    public function __construct(
        /** @var \stdClass The course module. */
        protected \stdClass $cm
    ) {
    }

    /**
     * Get the rules for a course module, or null if its activity type is not scheduled.
     *
     * @param \stdClass $cm The course module (with modname and instance).
     * @return base|null
     */
    public static function for_cm(\stdClass $cm): ?base {
        $class = self::$testoverrides[$cm->modname] ?? __NAMESPACE__ . '\\' . $cm->modname;
        if (!class_exists($class) || !is_subclass_of($class, self::class)) {
            return null;
        }
        return new $class($cm);
    }

    /**
     * Use another class for an activity type. Only for unit tests.
     *
     * @param string $modname Module name.
     * @param string|null $class Name of a subclass of base, or null to restore the default.
     */
    public static function override_for_tests(string $modname, ?string $class): void {
        if ($class === null) {
            unset(self::$testoverrides[$modname]);
        } else {
            self::$testoverrides[$modname] = $class;
        }
    }

    /**
     * When the item's final is due: 2 hours after the student can no longer change the work.
     *
     * @param \stdClass $item The plagiarism_uniwise_items record.
     * @return int Timestamp, or 0 if no final can be scheduled yet (an event will schedule it later).
     */
    abstract public function final_due(\stdClass $item): int;

    /**
     * The item's current content, read from Moodle when the upload goes out.
     *
     * @param \stdClass $item The plagiarism_uniwise_items record.
     * @return array<int, array{type: string, identifier: string, filename: string}> One entry per file or text.
     *     Empty if there is nothing submitted to send (for example a draft that was never submitted).
     */
    abstract public function content(\stdClass $item): array;

    /**
     * Whether the item gets checks before its final. Checks after the final are always sent.
     *
     * @return bool
     */
    public function checks_before_final(): bool {
        return true;
    }

    /**
     * The item an assessable event belongs to: 0 when the item is the student's work in the activity.
     *
     * @param \core\event\base $event The assessable event.
     * @return int
     */
    public function objectid_for_event(\core\event\base $event): int {
        return 0;
    }

    /**
     * Describe a text for content(), identified the way get_links() identifies it.
     *
     * @param string $text The text as passed to plagiarism_get_links().
     * @return array{type: string, identifier: string, filename: string}
     */
    protected static function text_piece(string $text): array {
        return ['type' => 'onlinetext', 'identifier' => sha1($text), 'filename' => 'onlinetext'];
    }

    /**
     * Describe a stored file for content().
     *
     * @param \stored_file $file The file.
     * @return array{type: string, identifier: string, filename: string}
     */
    protected static function file_piece(\stored_file $file): array {
        return ['type' => 'file', 'identifier' => $file->get_contenthash(), 'filename' => $file->get_filename()];
    }
}
