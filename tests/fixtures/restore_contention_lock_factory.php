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

namespace block_sharing_cart\integration\task;

// @codeCoverageIgnoreStart
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalNotNeeded -- Keep a guard on test fixtures.
defined('MOODLE_INTERNAL') || die();
// @codeCoverageIgnoreEnd

/**
 * Record restore lifecycle lock timeouts without waiting during a regression test.
 *
 * @package block_sharing_cart
 * @copyright moxis
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_contention_lock_factory extends \core\lock\file_lock_factory {
    /** @var int[] Timeouts requested for the lifecycle lock. */
    public static array $timeouts = [];

    /**
     * Acquire a lock, forcing zero wait for the contested lifecycle lock.
     *
     * @param string $resource
     * @param int $timeout
     * @param int $maxlifetime
     * @return \core\lock\lock|false
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        if ($this->type === 'block_sharing_cart_restore_lifecycle') {
            self::$timeouts[] = $timeout;
            $timeout = 0;
        }
        return parent::get_lock($resource, $timeout, $maxlifetime);
    }
}
