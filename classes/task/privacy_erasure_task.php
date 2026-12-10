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

namespace block_sharing_cart\task;

// @codeCoverageIgnoreStart
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalNotNeeded -- Keep a guard on task classes.
defined('MOODLE_INTERNAL') || die();
// @codeCoverageIgnoreEnd

use block_sharing_cart\app\restore\erasure;

/**
 * Retry privacy cleanup even after Moodle has deleted the user account.
 *
 * @package block_sharing_cart
 * @copyright moxis
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class privacy_erasure_task extends \core\task\adhoc_task {
    /**
     * Return the localized task name shown to administrators.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:privacy_erasure', 'block_sharing_cart');
    }

    /**
     * Run cleanup; retain the task and its erasure intent if any operation fails.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        try {
            $data = $this->get_custom_data();
            $userid = (int)($data->userid ?? 0);
            $contextid = (int)($data->contextid ?? 0);
            $intentid = (int)($data->intentid ?? 0);
            if ($userid <= 0 || $contextid <= 0 || $intentid <= 0) {
                throw new \coding_exception('Privacy erasure requires its intent and original user and context IDs.');
            }
            $erasure = new erasure();
            $lock = $erasure->acquire_cleanup_lock($userid);
            if (!$lock) {
                throw new \moodle_exception('locktimeout');
            }
            try {
                // A stale task must not erase data created after its own request has completed.
                $intent = $DB->get_record('block_sharing_cart_erasure', ['id' => $intentid]);
                if (!$intent) {
                    return;
                }
                if ((int)$intent->userid !== $userid || (int)$intent->contextid !== $contextid) {
                    throw new \coding_exception('Privacy erasure task does not match its stored intent.');
                }
                $erasure->delete($userid, $contextid, 0);
                $DB->delete_records('block_sharing_cart_erasure', ['id' => $intentid, 'userid' => $userid]);
            } finally {
                $lock->release();
            }
        } catch (\Throwable $error) {
            // Moodle decrements this on failure. Erasure must not silently stop after its normal attempt limit.
            $this->set_attempts_available($this->get_attempts_available() + 1);
            if ($error instanceof \moodle_exception && $error->errorcode === 'locktimeout') {
                if (method_exists($this, 'set_soft_retry_delay')) {
                    $this->set_soft_retry_delay(60);
                    return;
                }
                $this->set_fail_delay(0);
            }
            throw $error;
        }
    }
}
