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

namespace block_sharing_cart\app\restore;

// @codeCoverageIgnoreStart
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalNotNeeded -- Keep a guard on app classes.
defined('MOODLE_INTERNAL') || die();
// @codeCoverageIgnoreEnd

use block_sharing_cart\app\factory;
use block_sharing_cart\task\privacy_erasure_task;

/**
 * Durable retry and cleanup for an owner's Sharing Cart data.
 *
 * @package block_sharing_cart
 * @copyright moxis
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class erasure {
    /**
     * Serialize immediate cleanup with queued cleanup for the same owner without occupying a cron runner.
     *
     * @param int $userid Cart owner
     * @return \core\lock\lock|null
     */
    public function acquire_cleanup_lock(int $userid): ?\core\lock\lock {
        return \core\lock\lock_config::get_lock_factory('block_sharing_cart_privacy_erasure')->get_lock(
            'user_' . $userid,
            0
        ) ?: null;
    }

    /**
     * Record a retry without binding it to a user account that Moodle may subsequently delete.
     *
     * @param int $userid Cart owner
     * @param int $contextid Original user context ID
     */
    public function queue_retry(int $userid, int $contextid): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            // An intent and its retry must either both become visible or neither become visible.
            $intentid = $DB->insert_record('block_sharing_cart_erasure', (object)[
                'userid' => $userid,
                'contextid' => $contextid,
            ]);
            $task = new privacy_erasure_task();
            $task->set_custom_data(['userid' => $userid, 'contextid' => $contextid, 'intentid' => $intentid]);
            if (!\core\task\manager::queue_adhoc_task($task)) {
                throw new \moodle_exception('error', 'error');
            }
            $transaction->allow_commit();
        } catch (\Throwable $error) {
            $transaction->rollback($error);
        }
    }

    /**
     * Whether cleanup has been durably queued for the owner.
     *
     * @param int $userid Cart owner
     * @return bool
     */
    public function is_pending(int $userid): bool {
        global $DB;

        return $DB->record_exists('block_sharing_cart_erasure', ['userid' => $userid]);
    }

    /**
     * Delete data under the locks shared with queueing, finalization and outcome publication.
     *
     * @param int $userid Cart owner
     * @param int $contextid Original user context ID, which may no longer exist
     * @param int|null $timeout Lock wait in seconds, or null for the synchronous defaults
     */
    public function delete(int $userid, int $contextid, ?int $timeout = null): void {
        global $DB;

        $factory = factory::make();
        $restore = $factory->restore();
        $handler = $restore->handler();
        $queuelock = $handler->acquire_user_queue_lock($userid, $timeout ?? 30);
        if (!$queuelock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            $backuplock = $handler->acquire_user_backup_finalization_lock($userid, $timeout ?? 30);
            if (!$backuplock) {
                throw new \moodle_exception('locktimeout');
            }
            try {
                $restore->outcomes()->delete_for_user(
                    $userid,
                    static function () use ($handler, $factory, $userid): void {
                        $handler->delete_user_pending_restores($userid);
                        $factory->backup()->handler()->delete_user_pending_backups($userid);
                    },
                    $timeout ?? 5
                );
                $storage = get_file_storage();
                $files = $storage->get_area_files($contextid, 'block_sharing_cart', 'backup', false, 'id ASC', false);
                foreach ($files as $file) {
                    $factory->backup()->handler()->invalidate_cached_section_custom_names($file);
                }
                $storage->delete_area_files($contextid, 'block_sharing_cart', 'backup');
                $DB->delete_records('block_sharing_cart_items', ['user_id' => $userid]);
            } finally {
                $backuplock->release();
            }
        } finally {
            $queuelock->release();
        }
    }
}
