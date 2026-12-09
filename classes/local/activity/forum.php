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
 * Timing rules for forum posts.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise\local\activity;

use plagiarism_uniwise\local\scheduler;

/**
 * Forum posts: each post is an item, sent once as the final when its author can no longer edit it.
 *
 * The author can edit a post for the site's "Maximum time to edit posts" (maxeditingtime), so the final goes out
 * at created + max(2 hours, maxeditingtime), and edits inside that window are folded into it. Edits made later
 * (only teachers can) are checks.
 */
class forum extends base {
    /**
     * Forum posts get no checks before the final.
     *
     * @return bool
     */
    public function checks_before_final(): bool {
        return false;
    }

    /**
     * The final is due when the post can no longer be edited by its author, and at least 2 hours after posting.
     *
     * @param \stdClass $item The item (objectid is the post ID).
     * @return int
     */
    public function final_due(\stdClass $item): int {
        global $CFG, $DB;

        $created = (int) $DB->get_field('forum_posts', 'created', ['id' => $item->objectid]);
        if ($created === 0) {
            return 0;
        }
        return $created + max(scheduler::WAIT, (int) ($CFG->maxeditingtime ?? 0));
    }

    /**
     * The post's current message and attachments.
     *
     * @param \stdClass $item The item (objectid is the post ID).
     * @return array<int, array{type: string, identifier: string, filename: string}>
     */
    public function content(\stdClass $item): array {
        global $DB;

        $post = $DB->get_record('forum_posts', ['id' => $item->objectid], 'id, userid, message, deleted');
        if (!$post || !empty($post->deleted) || (int) $post->userid !== (int) $item->userid) {
            return [];
        }

        $content = [];
        if (trim(strip_tags((string) $post->message)) !== '') {
            // Forums pass the message as stored to plagiarism_get_links(), so it is identified by its raw HTML.
            $content[] = self::text_piece((string) $post->message);
        }
        $context = \context_module::instance((int) $this->cm->id);
        $files = get_file_storage()->get_area_files($context->id, 'mod_forum', 'attachment', (int) $post->id, 'id', false);
        foreach ($files as $file) {
            $content[] = self::file_piece($file);
        }
        return $content;
    }

    /**
     * Each forum post is its own item.
     *
     * @param \core\event\base $event The assessable event.
     * @return int The post ID.
     */
    public function objectid_for_event(\core\event\base $event): int {
        return (int) $event->objectid;
    }
}
