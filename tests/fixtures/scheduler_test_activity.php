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
 * Activity rules controlled by the scheduler tests.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise;

use plagiarism_uniwise\local\activity\base as activity;

/**
 * Activity rules controlled by the test.
 */
class scheduler_test_activity extends activity {
    /** @var int What final_due() returns. */
    public static int $finaldue = 0;

    /** @var string[] Texts content() returns. */
    public static array $texts = [];

    /** @var bool What checks_before_final() returns. */
    public static bool $checks = true;

    /**
     * When the final is due.
     *
     * @param \stdClass $item The item.
     * @return int
     */
    public function final_due(\stdClass $item): int {
        return self::$finaldue;
    }

    /**
     * The current content.
     *
     * @param \stdClass $item The item.
     * @return array<int, array{type: string, identifier: string, filename: string}>
     */
    public function content(\stdClass $item): array {
        return array_map(fn(string $text) => self::text_piece($text), self::$texts);
    }

    /**
     * Whether checks are sent before the final.
     *
     * @return bool
     */
    public function checks_before_final(): bool {
        return self::$checks;
    }
}
