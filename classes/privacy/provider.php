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

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * provider
 *
 * @package   block_sharing_cart
 * @copyright moxis
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\user_preference_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * get_metadata
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('block_sharing_cart_items', [
            'user_id' => 'privacy:metadata:sharing_cart_items:user_id',
            'file_id' => 'privacy:metadata:sharing_cart_items:file_id',
            'parent_item_id' => 'privacy:metadata:sharing_cart_items:parent_item_id',
            'old_instance_id' => 'privacy:metadata:sharing_cart_items:old_instance_id',
            'type' => 'privacy:metadata:sharing_cart_items:type',
            'name' => 'privacy:metadata:sharing_cart_items:name',
            'status' => 'privacy:metadata:sharing_cart_items:status',
            'sortorder' => 'privacy:metadata:sharing_cart_items:sortorder',
            'original_course_fullname' => 'privacy:metadata:sharing_cart_items:original_course_fullname',
            'timecreated' => 'privacy:metadata:sharing_cart_items:timecreated',
            'timemodified' => 'privacy:metadata:sharing_cart_items:timemodified',
        ], 'privacy:metadata:sharing_cart_items:tabledesc');
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');
        $collection->add_database_table('block_sharing_cart_erasure', [
            'userid' => 'privacy:metadata:erasure:userid',
            'contextid' => 'privacy:metadata:erasure:contextid',
        ], 'privacy:metadata:erasure:summary');
        $collection->add_plugintype_link('cachestore', [
            'course_id' => 'privacy:metadata:restore_outcomes:course_id',
            'task_id' => 'privacy:metadata:restore_outcomes:task_id',
            'succeeded' => 'privacy:metadata:restore_outcomes:succeeded',
            'copy_state' => 'privacy:metadata:restore_outcomes:copy_state',
            'name' => 'privacy:metadata:restore_outcomes:name',
            'time' => 'privacy:metadata:restore_outcomes:time',
            'to_section_id' => 'privacy:metadata:restore_outcomes:to_section_id',
            'refresh_course' => 'privacy:metadata:restore_outcomes:refresh_course',
        ], 'privacy:metadata:restore_outcomes:summary');
        $collection->add_database_table('task_adhoc', [
            'id' => 'privacy:metadata:pending_restores:task_id',
            'userid' => 'privacy:metadata:pending_restores:user_id',
            'customdata' => 'privacy:metadata:pending_restores:customdata',
            'nextruntime' => 'privacy:metadata:pending_restores:scheduled_time',
        ], 'privacy:metadata:pending_restores:summary');

        $collection->add_user_preference(
            'block_sharing_cart_basket_notice_dismissed',
            'privacy:metadata:preference:block_sharing_cart_basket_notice_dismissed'
        );

        return $collection;
    }

    /**
     * get_contexts_for_userid
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new \core_privacy\local\request\contextlist();
        $sql = "SELECT c.id FROM {context} c
                 WHERE c.contextlevel = :contextlevel AND c.instanceid = :userid
                   AND (EXISTS (SELECT 1 FROM {block_sharing_cart_items} i WHERE i.user_id = c.instanceid)
                        OR EXISTS (SELECT 1 FROM {files} f WHERE f.contextid = c.id
                            AND f.component = :component AND f.filearea = :filearea AND f.filename <> :directory))";
        $contextlist->add_from_sql($sql, [
            'userid' => $userid, 'contextlevel' => CONTEXT_USER, 'component' => 'block_sharing_cart',
            'filearea' => 'backup', 'directory' => '.',
        ]);
        $restore = \block_sharing_cart\app\factory::make()->restore();
        if (
            $contextlist->count() === 0 &&
            ($restore->outcomes()->has_user_outcomes($userid) || $restore->handler()->has_user_pending_restores($userid) ||
                \block_sharing_cart\app\factory::make()->backup()->handler()->has_user_pending_backups($userid) ||
                (new \block_sharing_cart\app\restore\erasure())->is_pending($userid))
        ) {
            $contextlist->add_user_context($userid);
        }
        return $contextlist;
    }

    /**
     * export_user_data
     *
     * @param approved_contextlist $contextlist
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        $userid = (int)$contextlist->get_user()->id;
        $context = \core\context\user::instance($userid);
        if (!in_array($context->id, array_map('intval', $contextlist->get_contextids()), true)) {
            return;
        }
        $sql = 'SELECT *
                  FROM {block_sharing_cart_items} i
                 WHERE i.user_id = :userid';

        $contextpath = [get_string('pluginname', 'block_sharing_cart')];
        $writer = writer::with_context($context);

        $recordset = $DB->get_recordset_sql($sql, ['userid' => $userid]);
        foreach ($recordset as $record) {
            $data = (object) [
                'user_id' => $record->user_id,
                'file_id' => $record->file_id,
                'parent_item_id' => $record->parent_item_id,
                'old_instance_id' => $record->old_instance_id,
                'type' => $record->type,
                'name' => format_string($record->name),
                'status' => $record->status,
                'sortorder' => $record->sortorder,
                'original_course_fullname' => format_string($record->original_course_fullname ?? ''),
                'timecreated' => transform::datetime($record->timecreated),
                'timemodified' => transform::datetime($record->timemodified),
            ];

            $itemid = (int)$record->id;
            $itempath = [...$contextpath, (string)$itemid];
            // Cart archives are opaque MBZ files and may contain data for other users. Export only the owner's row.
            $writer->export_data($itempath, $data);
        }

        $recordset->close();

        // Outcomes are keyed by user, not by a live cart row or destination course, so export them independently.
        $outcomes = \block_sharing_cart\app\factory::make()->restore()->outcomes()->get_all_recent($userid);
        foreach ($outcomes as $courseid => $courseoutcomes) {
            foreach ($courseoutcomes as $taskid => $outcome) {
                $outcomepath = [...$contextpath, 'restore outcomes', (string)$courseid, (string)$taskid];
                $writer->export_data($outcomepath, (object)[
                    'course_id' => (int)$courseid,
                    'task_id' => (int)$outcome['id'],
                    'succeeded' => (bool)$outcome['succeeded'],
                    'copy_state' => (string)$outcome['copy_state'],
                    'name' => (string)$outcome['name'],
                    'time' => transform::datetime((int)$outcome['time']),
                    'to_section_id' => (int)$outcome['to_section_id'],
                    'refresh_course' => (bool)$outcome['refresh_course'],
                ]);
            }
        }

        // Task custom data contains a full snapshot; export only the fields needed to identify the queued restore.
        $pendingrestores = \block_sharing_cart\app\factory::make()->restore()->handler()
            ->get_user_pending_restore_summaries($userid);
        foreach ($pendingrestores as $taskid => $restore) {
            $taskpath = [...$contextpath, 'pending restores', (string)$taskid];
            $writer->export_data($taskpath, (object)[
                'task_id' => $restore['task_id'],
                'destination_course_id' => $restore['destination_course_id'],
                'item_id' => $restore['item_id'],
                'item_name' => $restore['item_name'],
                'item_type' => $restore['item_type'],
                'scheduled_time' => transform::datetime($restore['scheduled_time']),
            ]);
        }
        $pendingbackups = \block_sharing_cart\app\factory::make()->backup()->handler()
            ->get_user_pending_backup_summaries($userid);
        foreach ($pendingbackups as $taskid => $backup) {
            $taskpath = [...$contextpath, 'pending backups', (string)$taskid];
            $writer->export_data($taskpath, (object)[
                'task_id' => $backup['task_id'],
                'item_id' => $backup['item_id'],
                'item_name' => $backup['item_name'],
                'item_type' => $backup['item_type'],
                'scheduled_time' => transform::datetime($backup['scheduled_time']),
            ]);
        }
        if ((new \block_sharing_cart\app\restore\erasure())->is_pending($userid)) {
            $writer->export_data([...$contextpath, 'pending erasure'], (object)[
                'user_id' => $userid,
                'context_id' => (int)$context->id,
            ]);
        }
    }

    /**
     * delete_data_for_all_users_in_context
     *
     * @param \context $context
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        // Only delete data for a user context.
        if ($context->contextlevel !== CONTEXT_USER) {
            return;
        }

        $erasure = new \block_sharing_cart\app\restore\erasure();
        $userid = (int)$context->instanceid;
        // A running retry must not finish before this immediate cleanup has stopped.
        $cleanuplock = $erasure->acquire_cleanup_lock($userid);
        try {
            // Persist intent before waiting for any lock. Moodle may mark the request complete even if a provider throws.
            $erasure->queue_retry($userid, (int)$context->id);
            if (!$cleanuplock) {
                return;
            }
            // The queued task repeats this idempotently and remains the publication barrier until it finishes.
            try {
                $erasure->delete($userid, (int)$context->id);
            } catch (\Throwable $error) {
                debugging('Sharing Cart erasure queued for retry: ' . $error->getMessage(), DEBUG_DEVELOPER);
            }
        } finally {
            $cleanuplock?->release();
        }
    }

    /**
     * delete_data_for_user
     *
     * @param approved_contextlist $contextlist
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist as $context) {
            if ($context->contextlevel !== CONTEXT_USER) {
                continue;
            }

            if ((int)$context->instanceid !== $userid) {
                continue;
            }

            self::delete_data_for_all_users_in_context($context);
        }
    }

    /**
     * get_users_in_context
     *
     * @param userlist $userlist
     * @return void
     */
    public static function get_users_in_context(userlist $userlist): void {
        global $DB;

        $context = $userlist->get_context();
        if ($context->contextlevel !== CONTEXT_USER) {
            return;
        }

        $restore = \block_sharing_cart\app\factory::make()->restore();
        if (
            !$DB->record_exists('block_sharing_cart_items', ['user_id' => $context->instanceid]) &&
            get_file_storage()->is_area_empty($context->id, 'block_sharing_cart', 'backup') &&
            !$restore->outcomes()->has_user_outcomes((int)$context->instanceid) &&
            !$restore->handler()->has_user_pending_restores((int)$context->instanceid) &&
            !\block_sharing_cart\app\factory::make()->backup()->handler()->has_user_pending_backups((int)$context->instanceid) &&
            !(new \block_sharing_cart\app\restore\erasure())->is_pending((int)$context->instanceid)
        ) {
            return;
        }

        $userlist->add_user($context->instanceid);
    }

    /**
     * delete_data_for_users
     *
     * @param approved_userlist $userlist
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel !== CONTEXT_USER) {
            return;
        }

        if (!in_array((int)$context->instanceid, array_map('intval', $userlist->get_userids()), true)) {
            return;
        }

        self::delete_data_for_all_users_in_context($context);
    }

    /**
     * Export user preferences for the Sharing Cart block.
     *
     * @param int $userid The user whose preferences are to be exported.
     * @return void
     */
    public static function export_user_preferences(int $userid): void {
        $preference = get_user_preferences('block_sharing_cart_basket_notice_dismissed', null, $userid);
        if ($preference === null) {
            return;
        }

        writer::export_user_preference(
            'block_sharing_cart',
            'block_sharing_cart_basket_notice_dismissed',
            $preference,
            get_string('privacy:metadata:preference:block_sharing_cart_basket_notice_dismissed', 'block_sharing_cart')
        );
    }
}
