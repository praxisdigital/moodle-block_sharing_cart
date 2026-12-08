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

use block_sharing_cart\app\factory as basefactory;
use block_sharing_cart\app\item\entity;
use block_sharing_cart\task\asynchronous_restore_task;

/**
 * Restore handler for the Sharing Cart block.
 *
 * @package   block_sharing_cart
 * @copyright moxis
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class handler
{
    /** @var string Lock factory shared by queueing and privacy erasure. */
    private const USER_QUEUE_LOCK_FACTORY = 'block_sharing_cart_restore_queue';

    /** @var string Lock factory that serializes restore workers for one user. */
    private const USER_LIFECYCLE_LOCK_FACTORY = 'block_sharing_cart_restore_lifecycle';

    /** @var string Lock factory shared by backup finalization and privacy erasure. */
    private const USER_BACKUP_FINALIZATION_LOCK_FACTORY = 'block_sharing_cart_backup_finalization';

    /** @var string Lock factory serializing restores into the same existing destination. */
    private const SECTION_REPLACEMENT_LOCK_FACTORY = 'block_sharing_cart_section_replacement';

    /** @var string Lock factory serializing section number allocation within a course. */
    private const COURSE_RESTORE_LOCK_FACTORY = 'block_sharing_cart_course_restore';

    /** @var basefactory $basefactory */
    private basefactory $basefactory;

    /**
     * __construct
     *
     * @param basefactory $basefactory
     */
    public function __construct(basefactory $basefactory) {
        $this->basefactory = $basefactory;
    }

    /**
     * Acquire the per-user restore lifecycle lock.
     *
     * @param int $userid Owner of the Sharing Cart items and restore tasks.
     * @param int $timeout Maximum time to wait for the lock, in seconds.
     * @return \core\lock\lock|null Acquired lock, or null if unavailable.
     */
    public function acquire_user_lifecycle_lock(int $userid, int $timeout = 30): ?\core\lock\lock {
        return \core\lock\lock_config::get_lock_factory(self::USER_LIFECYCLE_LOCK_FACTORY)->get_lock(
            'user_' . $userid,
            $timeout
        ) ?: null;
    }

    /**
     * Acquire the short-lived per-user lock for finalizing a backup into the cart.
     *
     * @param int $userid Owner of the Sharing Cart items and backup tasks.
     * @param int $timeout Maximum time to wait for the lock, in seconds.
     * @return \core\lock\lock|null Acquired lock, or null if unavailable.
     */
    public function acquire_user_backup_finalization_lock(int $userid, int $timeout = 30): ?\core\lock\lock {
        return \core\lock\lock_config::get_lock_factory(self::USER_BACKUP_FINALIZATION_LOCK_FACTORY)->get_lock(
            'user_' . $userid,
            $timeout
        ) ?: null;
    }

    /**
     * Acquire the short-lived per-user queue lock.
     *
     * Queueing uses a separate lock so new restores can be queued while another restore is running. Privacy erasure
     * holds this lock only while it cancels queued work and removes the owner's data.
     *
     * @param int $userid Owner of the Sharing Cart items and restore tasks.
     * @param int $timeout Maximum time to wait for the lock, in seconds.
     * @return \core\lock\lock|null Acquired lock, or null if unavailable.
     */
    public function acquire_user_queue_lock(int $userid, int $timeout = 30): ?\core\lock\lock {
        return \core\lock\lock_config::get_lock_factory(self::USER_QUEUE_LOCK_FACTORY)->get_lock(
            'user_' . $userid,
            $timeout
        ) ?: null;
    }

    /**
     * Lock an existing destination throughout restore and any replacement rollback.
     *
     * @param int $sectionid Destination section ID
     * @return \core\lock\lock|null Acquired lock, or null when another restore owns it
     */
    public function acquire_section_replacement_lock(int $sectionid): ?\core\lock\lock {
        return \core\lock\lock_config::get_lock_factory(self::SECTION_REPLACEMENT_LOCK_FACTORY)->get_lock(
            'section_' . $sectionid,
            0
        ) ?: null;
    }

    /**
     * Lock a destination course without occupying a waiting cron runner.
     *
     * @param int $courseid Destination course ID
     * @return \core\lock\lock|null
     */
    public function acquire_course_restore_lock(int $courseid): ?\core\lock\lock {
        return \core\lock\lock_config::get_lock_factory(self::COURSE_RESTORE_LOCK_FACTORY)->get_lock(
            'course_' . $courseid,
            0
        ) ?: null;
    }

    /**
     * Whether the user has any queued or running Sharing Cart restore tasks.
     *
     * @param int $userid Owner of the restore tasks.
     * @return bool Whether a restore task exists for this user.
     */
    public function has_user_pending_restores(int $userid): bool {
        return $this->basefactory->moodle()->db()->record_exists(
            'task_adhoc',
            [
                'classname' => \core\task\manager::get_canonical_class_name(asynchronous_restore_task::class),
                'userid' => $userid,
            ]
        );
    }

    /**
     * Get a safe summary of the user's pending restores without returning raw task custom data.
     *
     * @param int $userid Owner of the restore tasks.
     * @return array<int, array{task_id: int, destination_course_id: int, item_id: int, item_name: string,
     *     item_type: string, scheduled_time: int}> Pending task summaries, keyed by task ID.
     */
    public function get_user_pending_restore_summaries(int $userid): array {
        $tasks = $this->basefactory->moodle()->db()->get_records(
            'task_adhoc',
            [
                'classname' => \core\task\manager::get_canonical_class_name(asynchronous_restore_task::class),
                'userid' => $userid,
            ],
            'id ASC',
            'id, nextruntime, customdata'
        );

        $summaries = [];
        foreach ($tasks as $task) {
            $customdata = json_decode((string)$task->customdata);
            $item = $customdata->item ?? null;
            $itemname = clean_param((string)($item->name ?? ''), PARAM_TEXT);
            $itemtype = clean_param((string)($item->type ?? ''), PARAM_TEXT);
            $summaries[(int)$task->id] = [
                'task_id' => (int)$task->id,
                'destination_course_id' => (int)($customdata->courseid ?? 0),
                'item_id' => (int)($item->id ?? 0),
                'item_name' => \core_text::substr($itemname, 0, 100),
                'item_type' => \core_text::substr($itemtype, 0, 100),
                'scheduled_time' => (int)$task->nextruntime,
            ];
        }

        return $summaries;
    }

    /**
     * Cancel the user's queued or running restore task rows.
     *
     * Call this while holding the outcome repository's per-user lock. Workers use that same short lock to check the
     * task row before publishing an outcome, so a worker with an in-memory task snapshot cannot republish erased data.
     *
     * @param int $userid Owner whose restore tasks should be cancelled.
     * @return void
     */
    public function delete_user_pending_restores(int $userid): void {
        $tasks = $this->basefactory->moodle()->db()->get_records(
            'task_adhoc',
            [
                'classname' => \core\task\manager::get_canonical_class_name(asynchronous_restore_task::class),
                'userid' => $userid,
            ],
            '',
            'id'
        );
        foreach ($tasks as $task) {
            \core\task\manager::delete_adhoc_task((int)$task->id);
        }
    }

    /**
     * Whether the queued task row still exists for its owner.
     *
     * @param int $taskid
     * @param int $userid
     * @return bool
     */
    public function is_pending_restore(int $taskid, int $userid): bool {
        if ($taskid <= 0) {
            return false;
        }

        return $this->basefactory->moodle()->db()->record_exists(
            'task_adhoc',
            [
                'id' => $taskid,
                'classname' => \core\task\manager::get_canonical_class_name(asynchronous_restore_task::class),
                'userid' => $userid,
            ]
        );
    }

    /**
     * restore_item_into_section
     *
     * @param entity $item
     * @param int $sectionid target section; 0 means the top level of $courseid (only with insert_as_new_section)
     * @param int $itemid
     * @param array $settings course_modules_to_include, sections_to_include, insert_as_new_section, replace_section_details
     *     and module_selection_explicit (false by default for legacy callers)
     * @param int $courseid required when $sectionid is 0
     * @param int $beforecmid Place the restored activities before this course module (0 = end of the section).
     * @param bool $asnewsection Create a new drop-target section after $sectionid.
     * @return asynchronous_restore_task|null
     */
    public function restore_item_into_section(
        entity $item,
        int $sectionid,
        int $itemid,
        array $settings = [],
        int $courseid = 0,
        int $beforecmid = 0,
        bool $asnewsection = false
    ): asynchronous_restore_task|null {
        global $USER, $DB;

        if ($sectionid > 0) {
            $courseid = (int)$DB->get_field('course_sections', 'course', ['id' => $sectionid], MUST_EXIST);
        }

        if ($courseid <= 0) {
            return null;
        }

        // The new section is created by the restore task, so its position is worked out when the restore runs.
        if ($asnewsection) {
            $settings['insert_after_section_id'] = $sectionid;
        } else {
            $settings['move_to_section_id'] = $sectionid;
        }
        if ($beforecmid && !$asnewsection) {
            $settings['before_cm_id'] = $beforecmid;
        }
        $settings['move_to_course_id'] = $courseid;

        $backupfile = $this->basefactory->item()->repository()->get_stored_file_by_item($item);
        if (!$backupfile) {
            throw new \Exception('Backup file not found for item (id: ' . $item->get_id() . ')');
        }

        $selection = $this->basefactory->restore()->selection();
        $selection->validate_for_queue($item, $settings, $backupfile);
        if (!$selection->needs_archive_module_id($item)) {
            $this->basefactory->restore()->assert_backup_file_looks_valid($backupfile);
        }
        // Migrated activities are checked when the worker opens the archive. Listing an unindexed TGZ can stream it all.

        if (
            !$this->restore_is_valid(
                $itemid,
                $sectionid,
                $asnewsection,
                !empty($settings['insert_as_new_section'])
            )
        ) {
            return null;
        }

        return $this->queue_async_restore($item, $courseid, (int)$USER->id, $settings, (int)$backupfile->get_id());
    }

    /**
     * Restores are valid and to be queued only if they are valid according to the conditions in the function body.
     * The UI presents the user with the options of where to restore the item copied from the clipboard.
     * This function is the backend check of that logic.
     * @param int $itemid
     * @param int $targetsectionid 0 means the top level of the course
     * @param bool $asnewsection whether to create a section after the target for drag/drop
     * @param bool $insertasnewsection
     */
    private function restore_is_valid(
        int $itemid,
        int $targetsectionid,
        bool $asnewsection = false,
        bool $insertasnewsection = false
    ): bool {
        global $DB;

        if ($asnewsection && $insertasnewsection) {
            return false;
        }

        $sql = "SELECT
                I1.type AS own_type
                ,I2.type AS parent_type
                FROM {block_sharing_cart_items} I1
                LEFT JOIN {block_sharing_cart_items} I2 ON I1.parent_item_id = I2.id
                WHERE I1.id = :itemid";
        $params = [
            'itemid' => $itemid,
        ];

        $subjectitem = $DB->get_record_sql($sql, $params, MUST_EXIST);

        // Creating a new section only makes sense for section items.
        if ($insertasnewsection && $subjectitem->own_type !== 'section') {
            return false;
        }

        // A drag/drop-created destination must be anchored to a top-level section.
        if ($asnewsection && $subjectitem->own_type !== 'section') {
            return false;
        }

        // Top level of the course.
        if ($targetsectionid === 0) {
            return $insertasnewsection;
        }

        $targetsection = $DB->get_record(
            'course_sections',
            ['id' => $targetsectionid],
            'id, component, itemid',
            MUST_EXIST
        );

        $istargetasection = empty($targetsection->component) && empty($targetsection->itemid);
        $istargetasubsection = !empty($targetsection->component) && $targetsection->component == 'mod_subsection';

        // Drag/drop-created sections are inserted after a top-level section only.
        if ($asnewsection) {
            return $subjectitem->own_type === 'section' && $istargetasection;
        }

        // A section inserted through the modal cannot be merged into a subsection.
        if ($insertasnewsection && !$istargetasection) {
            return false;
        }

        // Attempt to restore a section into a non-section?
        if (!$istargetasection) {
            if ($subjectitem->own_type === 'section') {
                return false;
            }
        }

        // Attempt to restore a subsection into a subsection?
        if ($istargetasubsection) {
            if ($subjectitem->own_type === 'mod_subsection') {
                return false;
            }

            // Attempt to restore a subsections's child into a subsection?
            if ($subjectitem->parent_type === 'mod_subsection') {
                return false;
            }
        }

        return true;
    }

    /**
     * queue_async_restore
     *
     * @param entity $item
     * @param int $courseid
     * @param int $userid
     * @param array $settings
     * @param int $backupfileid Archive validated before queueing
     * @return asynchronous_restore_task
     */
    private function queue_async_restore(
        entity $item,
        int $courseid,
        int $userid,
        array $settings,
        int $backupfileid
    ): asynchronous_restore_task {
        $lock = $this->acquire_user_queue_lock($userid);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }

        try {
            if ((new erasure())->is_pending($userid)) {
                throw new \moodle_exception('privacy:erasurepending', 'block_sharing_cart');
            }
            // The request may have waited while privacy erasure removed this item and its archive.
            $repository = $this->basefactory->item()->repository();
            $currentitem = $repository->get_by_id($item->get_id());
            if (!$currentitem || $currentitem->get_user_id() !== $userid) {
                throw new \moodle_exception('invalidrecord', 'error');
            }
            $currentbackupfile = $repository->get_stored_file_by_item($currentitem);
            if (!$currentbackupfile || (int)$currentbackupfile->get_id() !== $backupfileid) {
                throw new \moodle_exception('invalidrecord', 'error');
            }
            $this->basefactory->restore()->selection()->validate_for_queue($currentitem, $settings, $currentbackupfile);

            $asynctask = new asynchronous_restore_task();
            $asynctask->set_custom_data([
                'item' => $currentitem->to_array(),
                'courseid' => $courseid,
                'backup_settings' => $settings,
            ]);
            $asynctask->set_userid($userid);
            $taskid = \core\task\manager::queue_adhoc_task($asynctask);
            if (!$taskid) {
                throw new \moodle_exception('error', 'error');
            }
            $asynctask->set_id((int)$taskid);
        } finally {
            $lock->release();
        }

        return $asynctask;
    }
}
