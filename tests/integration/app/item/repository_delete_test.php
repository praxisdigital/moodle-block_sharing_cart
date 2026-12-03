<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace block_sharing_cart\integration\app\item;

// @codeCoverageIgnoreStart
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalNotNeeded
defined('MOODLE_INTERNAL') || die();
// @codeCoverageIgnoreEnd

use block_sharing_cart\app\factory;

/**
 * Tests cleanup of cart item archives and their cached metadata.
 *
 * @package block_sharing_cart
 * @copyright moxis
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\block_sharing_cart\app\item\repository::class)]
final class repository_delete_test extends \advanced_testcase {
    /**
     * Deleting an archive also invalidates its cached section titles.
     */
    public function test_delete_by_id_invalidates_archive_section_name_cache(): void {
        global $DB;

        $this->resetAfterTest();
        $user = self::getDataGenerator()->create_user();
        $context = \context_user::instance($user->id);
        $itemid = $DB->insert_record('block_sharing_cart_items', [
            'user_id' => $user->id,
            'old_instance_id' => 1,
            'type' => 'mod_page',
            'name' => 'Cart item',
            'status' => \block_sharing_cart\app\item\entity::STATUS_BACKEDUP,
            'original_course_fullname' => 'Source course',
            'version' => \block_sharing_cart\app\item\entity::CURRENT_BACKUP_VERSION,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $file = get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'block_sharing_cart',
            'filearea' => 'backup',
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => 'cart-item.mbz',
            'userid' => $user->id,
        ], 'archive fixture');
        $DB->set_field('block_sharing_cart_items', 'file_id', $file->get_id(), ['id' => $itemid]);

        $cache = \cache::make('block_sharing_cart', 'section_names');
        $cache->set($file->get_contenthash(), [123 => 'Cached section title']);
        self::assertSame([123 => 'Cached section title'], $cache->get($file->get_contenthash()));

        self::assertTrue(factory::make()->item()->repository()->delete_by_id($itemid));

        self::assertFalse($cache->get($file->get_contenthash()));
        self::assertFalse(get_file_storage()->get_file_by_id($file->get_id()));
    }
}
