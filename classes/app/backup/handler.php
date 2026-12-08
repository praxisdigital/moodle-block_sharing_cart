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

namespace block_sharing_cart\app\backup;

use block_sharing_cart\app\factory as basefactory;
use block_sharing_cart\app\item\entity;
use block_sharing_cart\event\backup_course_module;
use block_sharing_cart\event\backup_section;
use block_sharing_cart\hook\backup\resolve_section_tree;
use block_sharing_cart\task\asynchronous_backup_task;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/course/format/lib.php');

/**
 * Backup handler for the Sharing Cart block.
 *
 * @package   block_sharing_cart
 * @copyright moxis
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class handler
{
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
     * Whether an owner has queued or running Sharing Cart backup tasks.
     *
     * @param int $userid Cart owner
     * @return bool
     */
    public function has_user_pending_backups(int $userid): bool {
        return $this->basefactory->moodle()->db()->record_exists('task_adhoc', [
            'classname' => \core\task\manager::get_canonical_class_name(asynchronous_backup_task::class),
            'userid' => $userid,
        ]);
    }

    /**
     * Return a minimal export of queued backups without exposing their full controller settings.
     *
     * @param int $userid Cart owner
     * @return array<int, array{task_id: int, item_id: int, item_name: string, item_type: string, scheduled_time: int}>
     */
    public function get_user_pending_backup_summaries(int $userid): array {
        $tasks = $this->basefactory->moodle()->db()->get_records('task_adhoc', [
            'classname' => \core\task\manager::get_canonical_class_name(asynchronous_backup_task::class),
            'userid' => $userid,
        ], 'id ASC', 'id, nextruntime, customdata');
        $summaries = [];
        foreach ($tasks as $task) {
            $item = json_decode((string)$task->customdata)->item ?? null;
            $summaries[(int)$task->id] = [
                'task_id' => (int)$task->id,
                'item_id' => (int)($item->id ?? 0),
                'item_name' => \core_text::substr(clean_param((string)($item->name ?? ''), PARAM_TEXT), 0, 100),
                'item_type' => \core_text::substr(clean_param((string)($item->type ?? ''), PARAM_TEXT), 0, 100),
                'scheduled_time' => (int)$task->nextruntime,
            ];
        }
        return $summaries;
    }

    /**
     * Cancel queued backups once their Moodle task locks are available.
     *
     * A running worker owns its task lock; defer erasure instead of deleting a row underneath that worker.
     * The caller must hold the user's queue and backup-finalization locks.
     *
     * @param int $userid Owner whose backups should be cancelled
     */
    public function delete_user_pending_backups(int $userid): void {
        global $CFG;

        $db = $this->basefactory->moodle()->db();
        $tasks = $db->get_records('task_adhoc', [
            'classname' => \core\task\manager::get_canonical_class_name(asynchronous_backup_task::class),
            'userid' => $userid,
        ], '', 'id');
        $lockfactory = \core\lock\lock_config::get_lock_factory('cron');
        foreach ($tasks as $task) {
            $lock = $lockfactory->get_lock('adhoc_' . $task->id, 0);
            if (!$lock) {
                throw new \moodle_exception('locktimeout');
            }
            try {
                $current = $db->get_record('task_adhoc', [
                    'id' => $task->id,
                    'classname' => \core\task\manager::get_canonical_class_name(asynchronous_backup_task::class),
                    'userid' => $userid,
                ], 'id, timestarted, customdata');
                if (!$current) {
                    continue;
                }
                // Some database lock implementations allow a second lock from the same connection.
                // Leave stale running metadata for Moodle's task-lock cleanup rather than guessing.
                if ($current->timestarted !== null) {
                    throw new \moodle_exception('locktimeout');
                }
                $customdata = json_decode((string)$current->customdata);
                $backupid = $customdata->backupid ?? null;
                $controller = false;
                // Core backup IDs are MD5 hashes; validate before using one in a filesystem path.
                if (is_string($backupid) && preg_match('/\A[a-f0-9]{32}\z/', $backupid)) {
                    // A worker interrupted before Moodle cleared its task may also leave EXECUTING behind.
                    $controller = $db->get_record_select(
                        'backup_controllers',
                        'backupid = ? AND userid = ? AND operation = ? AND purpose = ? AND execution = ?'
                            . ' AND status > ? AND status < ?',
                        [
                            $backupid,
                            $userid,
                            \backup::OPERATION_BACKUP,
                            \backup::MODE_ASYNC,
                            \backup::EXECUTION_DELAYED,
                            \backup::STATUS_NEED_PRECHECK,
                            \backup::STATUS_FINISHED_ERR,
                        ],
                        'id'
                    );
                }

                if ($controller) {
                    // A queued controller has no live plan to destroy. Clean its own artifacts before
                    // deleting DB records so a failure leaves the task and controller available for retry.
                    $backupdir = $CFG->backuptempdir . '/' . $backupid;
                    if (is_dir($backupdir) && !\backup_helper::delete_backup_dir($backupid)) {
                        throw new \moodle_exception('error', 'error');
                    }
                    $logfile = $CFG->backuptempdir . '/' . $backupid . '.log';
                    if (file_exists($logfile) && (!is_file($logfile) || !unlink($logfile))) {
                        throw new \moodle_exception('error', 'error');
                    }
                }

                $transaction = $db->start_delegated_transaction();
                try {
                    if ($controller) {
                        $db->delete_records('backup_logs', ['backupid' => $backupid]);
                        $db->delete_records('backup_controllers', ['id' => $controller->id, 'userid' => $userid]);
                    }
                    \core\task\manager::delete_adhoc_task((int)$task->id);
                    $transaction->allow_commit();
                } catch (\Throwable $error) {
                    $transaction->rollback($error);
                }
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * get_backup_info
     *
     * @param \stored_file $file
     * @return object
     */
    public function get_backup_info(\stored_file $file): object {
        // File storage instance.
        $fs = get_file_storage();
        $filepath = $fs->get_file_system()->get_local_path_from_storedfile($file, true);

        // Backup information from the MBZ file.
        $info = \backup_general_helper::get_backup_information_from_mbz($filepath);

        return $info;
    }

    /**
     * backup_course_module
     *
     * @param int $coursemoduleid
     * @param entity $rootitem
     * @param array $settings
     * @return asynchronous_backup_task
     */
    public function backup_course_module(
        int $coursemoduleid,
        entity $rootitem,
        array $settings = []
    ): asynchronous_backup_task {
        global $USER;

        $record = $this->basefactory->moodle()->db()->get_record(
            'course_modules',
            ['id' => $coursemoduleid],
            'id, course',
            MUST_EXIST
        );

        $backupcontroller = $this->basefactory->backup()->backup_controller(
            \backup::TYPE_1ACTIVITY,
            $coursemoduleid,
            $USER->id
        );

        backup_course_module::create_by_course_module(
            $record->course,
            $coursemoduleid,
            $USER->id
        )->trigger();

        return $this->queue_async_backup($backupcontroller, $rootitem, $settings);
    }

    /**
     * backup_section
     *
     * @param object $section course_sections record
     * @param entity $rootitem
     * @param array $settings
     * @param array|null $sectiontree descendants as returned by resolve_section_tree(); resolved here when null
     * @return array
     */
    public function backup_section(
        object $section,
        entity $rootitem,
        array $settings = [],
        ?array $sectiontree = null
    ): array {
        global $USER;

        $courseid = $this->basefactory->moodle()->db()->get_record(
            'course_sections',
            ['id' => $section->id],
            'course',
            MUST_EXIST
        )->course;

        // The descendant sections of the copied section, as declared by the course format (nested formats only).
        $settings['section_tree'] = $sectiontree ?? $this->resolve_section_tree((int)$courseid, (int)$section->id);

        $backupcontroller = $this->basefactory->backup()->backup_controller(
            \backup::TYPE_1COURSE,
            $courseid,
            $USER->id
        );

        $task = $this->queue_async_backup($backupcontroller, $rootitem, $settings);

        backup_section::create_by_section(
            $courseid,
            $section->id,
            $USER->id
        )->trigger();

        return ["task" => $task, "controller" => $backupcontroller];
    }

    /**
     * Depth-first list of {section_id, parent_section_id, sort_order, name} describing the descendants of a section,
     * as declared by the course format through the resolve_section_tree hook. Empty for formats that do not nest.
     *
     * @param int $courseid
     * @param int $sectionid
     * @return array
     */
    public function resolve_section_tree(int $courseid, int $sectionid): array {
        $hook = new resolve_section_tree($courseid, $sectionid);
        \core\di::get(\core\hook\manager::class)->dispatch($hook);

        $tree = $hook->get_tree();
        if (empty($tree)) {
            return [];
        }

        // Record the display names now; the backup manifest only carries section numbers for unnamed sections.
        $courseformat = course_get_format($courseid);
        $sections = $this->basefactory->moodle()->db()->get_records_list(
            'course_sections',
            'id',
            array_map(static fn(object $node): int => $node->section_id, $tree)
        );

        return array_map(static function (object $node) use ($courseformat, $sections): array {
            $section = $sections[$node->section_id] ?? null;

            $name = '';
            if ($section) {
                $name = (string)$section->name !== ''
                    ? format_string($section->name)
                    : $courseformat->get_section_name($section);
            }

            return [
                'section_id' => $node->section_id,
                'parent_section_id' => $node->parent_section_id,
                'sort_order' => $node->sort_order,
                'name' => $name,
            ];
        }, $tree);
    }

    /**
     * Whether there is anything to copy: the section itself or one of its descendants holds a course module. A
     * structural parent that only contains subsections is copyable through its descendants.
     *
     * @param object $section course_sections record with at least 'sequence'
     * @param array $sectiontree descendants as returned by resolve_section_tree()
     * @return bool
     */
    public function section_has_content(object $section, array $sectiontree): bool {
        if (trim((string)($section->sequence ?? '')) !== '') {
            return true;
        }

        $sectionids = array_map(static fn(array|object $node): int => (int)((object)$node)->section_id, $sectiontree);
        if (empty($sectionids)) {
            return false;
        }

        $descendants = $this->basefactory->moodle()->db()->get_records_list(
            'course_sections',
            'id',
            $sectionids,
            '',
            'id, sequence'
        );
        foreach ($descendants as $descendant) {
            if (trim((string)$descendant->sequence) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Read a cached title without opening the archive, including on a cache miss.
     *
     * @param \stored_file $file
     * @param int $sectionid original section id
     * @return string|null Custom title, empty for an unnamed section, or null when the section XML is unavailable.
     */
    public function get_section_custom_name(\stored_file $file, int $sectionid): ?string {
        $names = \cache::make('block_sharing_cart', 'section_names')->get($file->get_contenthash());
        return $names === false ? null : ($names[$sectionid] ?? null);
    }

    /**
     * Invalidate title metadata when its archive is deleted.
     *
     * @param \stored_file $file
     * @return void
     */
    public function invalidate_cached_section_custom_names(\stored_file $file): void {
        $this->invalidate_cached_section_custom_names_by_hash($file->get_contenthash());
    }

    /**
     * Invalidate title metadata using a file record after core has removed the stored file.
     *
     * @param string $contenthash Deleted archive content hash.
     * @return void
     */
    public function invalidate_cached_section_custom_names_by_hash(string $contenthash): void {
        if ($contenthash === '') {
            return;
        }
        \cache::make('block_sharing_cart', 'section_names')->delete($contenthash);
    }

    /**
     * Cache custom titles in one archive pass during backup processing, including nested section titles.
     *
     * TGZ's onlyfiles filter saves disk writes, not decompression: the entire archive is still streamed.
     *
     * @param \stored_file $file
     * @param int[] $sectionids Original section ids.
     * @return void
     */
    public function cache_section_custom_names(\stored_file $file, array $sectionids): void {
        if (!$sectionids) {
            return;
        }

        $names = $this->get_section_custom_names($file, $sectionids);
        $this->cache_section_custom_names_by_hash($file->get_contenthash(), $names);
    }

    /**
     * Read custom section titles from the archive without publishing them to the application cache.
     *
     * @param \stored_file $file
     * @param int[] $sectionids Original section IDs.
     * @return array<int, string> Custom titles keyed by original section ID.
     */
    public function get_section_custom_names(\stored_file $file, array $sectionids): array {
        if (!$sectionids) {
            return [];
        }

        $paths = [];
        foreach (array_unique(array_map('intval', $sectionids)) as $sectionid) {
            $paths[$sectionid] = 'sections/section_' . $sectionid . '/section.xml';
        }
        $tempdir = make_request_directory();
        try {
            $packer = get_file_packer('application/vnd.moodle.backup');
            // ZIP extraction drops the filter for stored_file inputs, so use the local archive path.
            $filepath = get_file_storage()->get_file_system()->get_local_path_from_storedfile($file, true);
            $packer->extract_to_pathname($filepath, $tempdir, array_values($paths));
            $names = [];
            foreach ($paths as $sectionid => $sectionpath) {
                $xmlpath = $tempdir . '/' . $sectionpath;
                if (!is_readable($xmlpath)) {
                    continue;
                }
                $section = simplexml_load_file($xmlpath, \SimpleXMLElement::class, LIBXML_NONET);
                if ($section === false || !isset($section->name)) {
                    continue;
                }
                $name = (string)$section->name;
                // Moodle's backup XML transformer encodes database NULL with this marker.
                $names[$sectionid] = $name === '$@NULL@$' ? '' : $name;
            }
            return $names;
        } finally {
            remove_dir($tempdir);
        }
    }

    /**
     * Publish titles prepared earlier, once the owning cart item has been revalidated under its finalization lock.
     *
     * @param string $contenthash Archive content hash.
     * @param array $names Custom titles keyed by original section ID.
     * @return void
     */
    public function cache_section_custom_names_by_hash(string $contenthash, array $names): void {
        \cache::make('block_sharing_cart', 'section_names')->set($contenthash, $names);
    }

    /**
     * get_backup_course_info
     *
     * @param \stored_file $file
     * @return array
     */
    public function get_backup_course_info(\stored_file $file): array {
        $info = $this->get_backup_info($file);

        return [
            'id' => $info->original_course_id,
            'fullname' => $info->original_course_fullname,
        ];
    }

    /**
     * Prepare archive-derived data before acquiring the per-user backup finalization lock.
     *
     * @param \stored_file $file Completed temporary backup archive.
     * @param array $sectiontree Descendant sections captured at backup time.
     * @param bool $issection Whether custom section titles should be cached.
     * @return array{course_info: array, sections: array, section_names: array|null} Prepared archive metadata.
     */
    public function prepare_backup_item_data(\stored_file $file, array $sectiontree, bool $issection): array {
        $courseinfo = $this->get_backup_course_info($file);
        $sections = $this->get_backup_item_tree($file, $sectiontree);

        $sectionnames = null;
        if ($issection && !empty($sections)) {
            try {
                $sectionnames = $this->get_section_custom_names($file, array_keys($sections));
            } catch (\Throwable $e) {
                // Placement hints are optional; the backup can still be published without them.
                mtrace('Could not read Sharing Cart section titles: ' . $e->getMessage());
            }
        }

        return [
            'course_info' => $courseinfo,
            'sections' => $sections,
            'section_names' => $sectionnames,
        ];
    }

    /**
     * Sections contained in the backup, keyed by their original section id and ordered root first, then the stored
     * section tree. Core subsections (mod_subsection) are attached to the section owning their parent module and
     * appear in that section's activities with a 'subsection_activities' list of their own.
     *
     * @param \stored_file $file
     * @param array $sectiontree depth-first list of {section_id, parent_section_id, sort_order} captured at backup
     *                            time; empty for backups of a single section.
     * @return array
     */
    public function get_backup_item_tree(\stored_file $file, array $sectiontree = []): array {
        $info = $this->get_backup_info($file);

        $sections = [];
        $subsections = [];

        foreach ($info->sections as $section) {
            if (isset($section->modname) && $section->modname === 'subsection') {
                $subsections[$section->sectionid] = (object)[
                    'moduleid' => $section->parentcmid,
                    'sectionid' => $section->sectionid,
                    'title' => $section->title,
                    'modulename' => $section->modname,
                    'subsection_activities' => [],
                ];
                continue;
            }

            $sections[$section->sectionid] = (object)[
                'sectionid' => $section->sectionid,
                'title' => $section->title,
                'modulename' => $section->modname,
                'parent_section_id' => 0,
                'sort_order' => 0,
                'activities' => [],
            ];
        }

        // Order the sections root first, then by the stored tree, and record the parent relations.
        if (!empty($sectiontree) && !empty($sections)) {
            $ordered = [];
            foreach ($sections as $sectionid => $section) {
                $intree = false;
                foreach ($sectiontree as $node) {
                    if ((int)((object)$node)->section_id === (int)$sectionid) {
                        $intree = true;
                        break;
                    }
                }
                if (!$intree) {
                    $ordered[$sectionid] = $section;
                }
            }
            foreach ($sectiontree as $node) {
                $node = (object)$node;
                if (!isset($sections[$node->section_id])) {
                    continue;
                }
                $sections[$node->section_id]->parent_section_id = (int)$node->parent_section_id;
                $sections[$node->section_id]->sort_order = (int)$node->sort_order;
                $ordered[$node->section_id] = $sections[$node->section_id];
            }
            $sections = $ordered;
        }

        // Attach core subsections to the section that owns their parent module.
        $modulesections = [];
        foreach ($info->activities as $activity) {
            $modulesections[$activity->moduleid] = $activity->sectionid;
        }
        foreach ($subsections as $subsection) {
            $ownersectionid = $modulesections[$subsection->moduleid] ?? null;
            if ($ownersectionid !== null && isset($sections[$ownersectionid])) {
                $sections[$ownersectionid]->activities['sub_' . $subsection->sectionid] = $subsection;
            } else if (!empty($sections)) {
                $sections[array_key_first($sections)]->activities['sub_' . $subsection->sectionid] = $subsection;
            }
        }

        if (empty($sections)) {
            if (empty($subsections)) {
                // If no sections and no subsections are supplied, it's a single activity. Make artificial activities array.
                $sections["lone_activity"] = (object) ['activities' => []];
            } else {
                $sections = $subsections;
            }
        }

        foreach ($info->activities as $activity) {
            if (isset($activity->modulename) && $activity->modulename === 'subsection') {
                continue;
            }

            // Activities that live in a section.
            if (isset($sections[$activity->sectionid])) {
                $sections[$activity->sectionid]->activities[$activity->moduleid] = (object)[
                    'moduleid' => $activity->moduleid,
                    'sectionid' => $activity->sectionid,
                    'modulename' => $activity->modulename,
                    'title' => $activity->title,
                    'activities' => [],
                ];
                continue;
            }

            // Activities that live under a core subsection.
            if (isset($subsections[$activity->sectionid])) {
                $subsections[$activity->sectionid]->subsection_activities[] = $activity;
                continue;
            }

            if (isset($sections["lone_activity"])) {
                $sections["lone_activity"]->activities[] = $activity;
            }
        }

        return $sections;
    }

    /**
     * queue_async_backup
     *
     * @param \backup_controller $backupcontroller
     * @param entity $rootitem
     * @param array $settings
     * @return asynchronous_backup_task
     */
    private function queue_async_backup(
        \backup_controller $backupcontroller,
        entity $rootitem,
        array $settings = []
    ): asynchronous_backup_task {
        $userid = (int)$backupcontroller->get_userid();
        $lock = null;
        try {
            // Erasure shares this lock and can run while the backup controller is being prepared.
            $lock = $this->basefactory->restore()->handler()->acquire_user_queue_lock($userid);
            if (!$lock) {
                throw new \moodle_exception('locktimeout');
            }
            if ((new \block_sharing_cart\app\restore\erasure())->is_pending($userid)) {
                throw new \moodle_exception('privacy:erasurepending', 'block_sharing_cart');
            }
            $currentitem = $this->basefactory->item()->repository()->get_by_id($rootitem->get_id());
            if (!$currentitem || $currentitem->get_user_id() !== $userid) {
                throw new \moodle_exception('invalidrecord', 'error');
            }
            $asynctask = new asynchronous_backup_task();
            $asynctask->set_custom_data([
                'backupid' => $backupcontroller->get_backupid(),
                'item' => $currentitem->to_array(),
                'backup_settings' => $settings,
            ]);
            $asynctask->set_userid($userid);
            $taskid = \core\task\manager::queue_adhoc_task($asynctask);
            if (!$taskid) {
                throw new \moodle_exception('error', 'error');
            }
            $asynctask->set_id($taskid);
            return $asynctask;
        } catch (\Throwable $error) {
            // The controller belongs to this failed queue request and no worker can use it.
            $this->basefactory->moodle()->db()->delete_records('backup_controllers', [
                'backupid' => $backupcontroller->get_backupid(),
                'userid' => $userid,
            ]);
            $backupcontroller->destroy();
            throw $error;
        } finally {
            $lock?->release();
        }
    }
}
