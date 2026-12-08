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
use core\task\manager;

/**
 * Restore missing privacy retries without doing cleanup on the cart request path.
 *
 * @package block_sharing_cart
 * @copyright moxis
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reconcile_privacy_erasure_task extends \core\task\scheduled_task {
    /**
     * Return the localized task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:privacy_erasure', 'block_sharing_cart');
    }

    /**
     * Requeue missing jobs, checking again under the same lock used by cleanup.
     */
    public function execute(): void {
        global $DB;

        if (!$DB->record_exists_select('block_sharing_cart_erasure', '1 = 1')) {
            return;
        }
        $queued = $this->queued_intents();
        $erasure = new erasure();
        $lastid = 0;
        do {
            $intents = $DB->get_records_select('block_sharing_cart_erasure', 'id > ?', [$lastid], 'id ASC', '*', 0, 500);
            foreach ($intents as $intent) {
                $lastid = (int)$intent->id;
                if (isset($queued[$this->intent_key($intent)])) {
                    continue;
                }
                $lock = $erasure->acquire_cleanup_lock((int)$intent->userid);
                if (!$lock) {
                    continue;
                }
                try {
                    $current = $DB->get_record('block_sharing_cart_erasure', ['id' => $intent->id]);
                    if (!$current || isset($this->queued_intents()[$this->intent_key($current)])) {
                        continue;
                    }
                    $task = new privacy_erasure_task();
                    $task->set_custom_data([
                        'userid' => (int)$current->userid,
                        'contextid' => (int)$current->contextid,
                        'intentid' => (int)$current->id,
                    ]);
                    if (!manager::queue_adhoc_task($task)) {
                        throw new \moodle_exception('error', 'error');
                    }
                } finally {
                    $lock->release();
                }
            }
        } while (count($intents) === 500);
    }

    /**
     * Find queued, delayed and running retries, including migrated task payloads.
     *
     * @return array<string, bool> Intent keys represented by retry tasks
     */
    private function queued_intents(): array {
        global $DB;

        $queued = [];
        // Cron skips exhausted jobs, but an administrator can still start one manually.
        $records = $DB->get_recordset_select(
            'task_adhoc',
            'classname = :classname AND (attemptsavailable > 0 OR attemptsavailable IS NULL OR timestarted IS NOT NULL)',
            ['classname' => manager::get_canonical_class_name(privacy_erasure_task::class)],
            '',
            'id, customdata'
        );
        try {
            foreach ($records as $record) {
                $data = json_decode($record->customdata);
                if (!empty($data->intentid) && !empty($data->userid) && !empty($data->contextid)) {
                    $queued[$this->intent_key((object)[
                        'id' => $data->intentid,
                        'userid' => $data->userid,
                        'contextid' => $data->contextid,
                    ])] = true;
                }
            }
        } finally {
            $records->close();
        }
        return $queued;
    }

    /**
     * Identify the exact intent represented by a retry.
     *
     * @param \stdClass $intent Intent ID, user ID and context ID
     * @return string
     */
    private function intent_key(\stdClass $intent): string {
        return (int)$intent->id . ':' . (int)$intent->userid . ':' . (int)$intent->contextid;
    }
}
