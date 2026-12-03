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

namespace block_sharing_cart\integration\app\restore;

use block_sharing_cart\app\factory;
use block_sharing_cart\app\restore\handler;

/**
 * Per-user lock contention regression tests.
 *
 * @package block_sharing_cart
 * @copyright moxis
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(handler::class)]
final class handler_lock_test extends \advanced_testcase {
    /**
     * All three wrappers must translate Moodle's false timeout result to null.
     */
    public function test_contended_user_locks_return_null(): void {
        global $CFG;
        $this->resetAfterTest();
        $previous = $CFG->lock_factory ?? null;
        $CFG->lock_factory = \core\lock\file_lock_factory::class;
        $handler = factory::make()->restore()->handler();
        $userid = 424242;
        try {
            $methods = [
                'acquire_user_lifecycle_lock',
                'acquire_user_backup_finalization_lock',
                'acquire_user_queue_lock',
            ];
            foreach ($methods as $method) {
                $lock = $handler->$method($userid, 0);
                self::assertInstanceOf(\core\lock\lock::class, $lock, $method);
                try {
                    self::assertNull($handler->$method($userid, 0), $method);
                } finally {
                    $lock->release();
                }
                $lock = $handler->$method($userid, 0);
                self::assertInstanceOf(\core\lock\lock::class, $lock, $method);
                $lock->release();
            }
        } finally {
            if ($previous === null) {
                unset($CFG->lock_factory);
            } else {
                $CFG->lock_factory = $previous;
            }
        }
    }
}
