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

namespace block_sharing_cart\privacy;

// @codeCoverageIgnoreStart
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalNotNeeded -- Keep a guard on test fixtures.
defined('MOODLE_INTERNAL') || die();
// @codeCoverageIgnoreEnd

/**
 * Use zero wait for privacy-related locks during contention tests.
 *
 * @package block_sharing_cart
 * @copyright moxis
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class privacy_contention_lock_factory extends \core\lock\file_lock_factory {
    /** @var array<string, int[]> Requested timeouts, before forcing immediate failure. */
    public static array $timeouts = [];

    /**
     * Acquire a lock, using zero wait for privacy-related locks.
     *
     * @param string $resource
     * @param int $timeout
     * @param int $maxlifetime
     * @return \core\lock\lock|false
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        if (
            in_array($this->type, [
                'block_sharing_cart_restore_queue',
                'block_sharing_cart_backup_finalization',
                'block_sharing_cart_restore_outcomes',
            ], true)
        ) {
            self::$timeouts[$this->type][] = $timeout;
            $timeout = 0;
        }
        return parent::get_lock($resource, $timeout, $maxlifetime);
    }
}
