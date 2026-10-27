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
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalNotNeeded
defined('MOODLE_INTERNAL') || die();
// @codeCoverageIgnoreEnd

use block_sharing_cart\app\factory;
use block_sharing_cart\app\item\entity;
use block_sharing_cart\app\restore\outcome_repository;
use core\context\user as user_context;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\metadata\types\plugintype_link;
use core_privacy\local\metadata\types\subsystem_link;
use core_privacy\local\metadata\types\user_preference;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../fixtures/backup_contention_lock_factory.php');
require_once(__DIR__ . '/../fixtures/privacy_contention_lock_factory.php');

/**
 * Tests discovery, export and deletion of Sharing Cart personal data.
 *
 * @package block_sharing_cart
 * @copyright moxis
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
final class provider_test extends provider_testcase {
    /** @var string Plugin component. */
    private const COMPONENT = 'block_sharing_cart';

    /** @var string Cart item table. */
    private const TABLE = 'block_sharing_cart_items';

    /** @var string User backup file area. */
    private const FILEAREA = 'backup';

    /**
     * Prepare isolated database and file storage fixtures.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * The privacy metadata identifies the item's owner and declares file storage.
     */
    public function test_get_metadata_declares_item_owner_and_file_storage(): void {
        $metadata = provider::get_metadata(new collection(self::COMPONENT))->get_collection();
        $tables = array_values(array_filter(
            $metadata,
            static fn($type): bool => $type instanceof database_table && $type->get_name() === self::TABLE,
        ));

        self::assertCount(1, $tables);
        self::assertArrayHasKey('user_id', $tables[0]->get_privacy_fields());
        $intenttables = array_values(array_filter(
            $metadata,
            static fn($type): bool => $type instanceof database_table && $type->get_name() === 'block_sharing_cart_erasure',
        ));
        self::assertCount(1, $intenttables);
        self::assertSame(['userid', 'contextid'], array_keys($intenttables[0]->get_privacy_fields()));

        $filesubsystems = array_filter(
            $metadata,
            static fn($type): bool => $type instanceof subsystem_link && $type->get_name() === 'core_files',
        );
        self::assertCount(1, $filesubsystems);

        $cachestorelinks = array_values(array_filter(
            $metadata,
            static fn($type): bool => $type instanceof plugintype_link && $type->get_name() === 'cachestore',
        ));
        self::assertCount(1, $cachestorelinks);
        self::assertSame(
            'privacy:metadata:restore_outcomes:summary',
            $cachestorelinks[0]->get_summary()
        );
        self::assertSame([
            'course_id',
            'task_id',
            'succeeded',
            'copy_state',
            'name',
            'time',
            'to_section_id',
            'refresh_course',
        ], array_keys($cachestorelinks[0]->get_privacy_fields()));

        $tasktables = array_values(array_filter(
            $metadata,
            static fn($type): bool => $type instanceof database_table && $type->get_name() === 'task_adhoc',
        ));
        self::assertCount(1, $tasktables);
        self::assertSame(['id', 'userid', 'customdata', 'nextruntime'], array_keys($tasktables[0]->get_privacy_fields()));
    }

    /**
     * Either a cart row or a backup is enough, but only in the owner's context.
     */
    public function test_get_contexts_for_userid_requires_owned_cart_data(): void {
        $generator = self::getDataGenerator();
        $empty = user_context::instance($generator->create_user()->id);
        $rowonly = user_context::instance($generator->create_user()->id);
        $fileonly = user_context::instance($generator->create_user()->id);
        $pendingonly = user_context::instance($generator->create_user()->id);
        $this->create_item($rowonly->instanceid, 'Row only');
        $this->create_backup($fileonly, 0, 'file-only.mbz');
        $this->queue_pending_restore($pendingonly->instanceid, 0, [
            'item' => ['id' => 41, 'name' => 'Pending only', 'type' => 'mod_page'],
        ]);

        foreach ([$empty, $rowonly, $fileonly, $pendingonly] as $context) {
            $hasdata = $context !== $empty;
            $contexts = provider::get_contexts_for_userid($context->instanceid);
            self::assertEquals($hasdata ? [$context->id] : [], $contexts->get_contextids());

            $users = new userlist($context, self::COMPONENT);
            provider::get_users_in_context($users);
            self::assertEquals($hasdata ? [$context->instanceid] : [], $users->get_userids());
        }

        $users = new userlist(\context_system::instance(), self::COMPONENT);
        provider::get_users_in_context($users);
        self::assertSame([], $users->get_userids());
    }

    /**
     * An orphaned opaque backup must not be included in a privacy export.
     */
    public function test_export_user_data_excludes_file_without_cart_row(): void {
        $owner = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $this->create_backup($context, 0, 'unlinked.mbz');

        provider::export_user_data(new approved_contextlist($owner, self::COMPONENT, [$context->id]));

        $export = writer::with_context($context);
        $path = [get_string('pluginname', self::COMPONENT), '0'];
        self::assertFalse($export->has_any_data([$path[0]]));
        self::assertEmpty($export->get_data($path));
        self::assertEmpty($export->get_files($path));
    }

    /**
     * Export retains each owned item's metadata without exporting its opaque archive.
     */
    public function test_export_user_data_uses_unique_paths_for_item_metadata_without_archives(): void {
        global $DB;

        $generator = self::getDataGenerator();
        $owner = $generator->create_user();
        $context = user_context::instance($owner->id);
        $othercontext = user_context::instance($generator->create_user()->id);
        $otheritem = $this->create_item($othercontext->instanceid, 'Other cart item');
        $this->create_backup($othercontext, $otheritem, 'other.mbz');

        // Use the same item name so it cannot serve as the per-item export key.
        $firstid = $this->create_item($owner->id, 'Cart item');
        $secondid = $this->create_item($owner->id, 'Cart item');
        $firstfile = $this->create_backup($context, $firstid, 'first.mbz');
        $secondfile = $this->create_backup($context, $secondid, 'second.mbz');
        $DB->set_field(self::TABLE, 'file_id', $firstfile->get_id(), ['id' => $firstid]);
        $DB->set_field(self::TABLE, 'file_id', $secondfile->get_id(), ['id' => $secondid]);

        provider::export_user_data(new approved_contextlist($owner, self::COMPONENT, [$context->id, $othercontext->id]));

        $export = writer::with_context($context);
        $pluginname = get_string('pluginname', self::COMPONENT);
        foreach ([$firstid => $firstfile, $secondid => $secondfile] as $itemid => $file) {
            $path = [$pluginname, (string)$itemid];
            $data = $export->get_data($path);
            self::assertInstanceOf(\stdClass::class, $data);
            self::assertEquals($owner->id, $data->user_id);
            self::assertSame('Cart item', $data->name);
            self::assertEquals($file->get_id(), $data->file_id);

            self::assertEmpty($export->get_files($path));
        }
        self::assertFalse($export->has_any_data([$pluginname, (string)$otheritem]));
        self::assertFalse(writer::with_context($othercontext)->has_any_data());
    }

    /**
     * Recent cached outcomes remain exportable after both the cart item and destination course are gone.
     */
    public function test_export_user_data_includes_only_approved_users_recent_outcomes_for_deleted_course(): void {
        global $DB;

        $this->setAdminUser();
        $generator = self::getDataGenerator();
        $owner = $generator->create_user();
        $other = $generator->create_user();
        $context = user_context::instance($owner->id);
        $othercontext = user_context::instance($other->id);
        $course = $generator->create_course();
        $courseid = (int)$course->id;
        $itemid = $this->create_item((int)$owner->id, 'Deleted cart item');
        $outcomes = factory::make()->restore()->outcomes();
        $destination = ['to_section_id' => 0, 'refresh_course' => true];
        self::assertTrue(
            $outcomes->save(
                (int)$owner->id,
                $courseid,
                12341,
                false,
                'Owned recent outcome',
                $destination,
                outcome_repository::COPY_NOT_STARTED
            )
        );
        self::assertTrue(
            $outcomes->save(
                (int)$owner->id,
                $courseid,
                12342,
                false,
                'Expired outcome',
                $destination,
                outcome_repository::COPY_NOT_STARTED
            )
        );
        self::assertTrue(
            $outcomes->save(
                (int)$other->id,
                $courseid,
                12343,
                false,
                'Other user outcome',
                $destination,
                outcome_repository::COPY_NOT_STARTED
            )
        );

        $cache = \cache::make(self::COMPONENT, 'restore_outcomes');
        $key = 'user_' . $owner->id;
        $cached = $cache->get($key);
        $cached[$courseid][12342]['time'] = time() - DAYSECS - 1;
        self::assertTrue($cache->set($key, $cached));
        $DB->delete_records(self::TABLE, ['id' => $itemid]);
        self::assertTrue(delete_course($course, false));
        self::assertFalse($DB->record_exists('course', ['id' => $courseid]));
        self::assertSame([12341], array_keys($outcomes->get_recent((int)$owner->id, $courseid)));

        provider::export_user_data(new approved_contextlist($owner, self::COMPONENT, [$othercontext->id]));
        self::assertFalse(writer::with_context($context)->has_any_data_in_any_context());
        provider::export_user_data(new approved_contextlist($owner, self::COMPONENT, [$context->id, $othercontext->id]));

        $export = writer::with_context($context);
        $outcomepath = [get_string('pluginname', self::COMPONENT), 'restore outcomes', (string)$courseid, '12341'];
        $outcome = $export->get_data($outcomepath);
        self::assertInstanceOf(\stdClass::class, $outcome);
        self::assertSame($courseid, $outcome->course_id);
        self::assertSame(12341, $outcome->task_id);
        self::assertSame('Owned recent outcome', $outcome->name);
        self::assertFalse($outcome->succeeded);
        self::assertSame(outcome_repository::COPY_NOT_STARTED, $outcome->copy_state);
        self::assertFalse($export->has_any_data([
            get_string('pluginname', self::COMPONENT), 'restore outcomes', (string)$courseid, '12342',
        ]));
        self::assertFalse(writer::with_context($othercontext)->has_any_data());
    }

    /**
     * Pending restore exports contain a safe summary, never serialized task custom data.
     */
    public function test_export_user_data_includes_safe_pending_restore_summary_only(): void {
        $generator = self::getDataGenerator();
        $owner = $generator->create_user();
        $other = $generator->create_user();
        $context = user_context::instance($owner->id);
        $othercontext = user_context::instance($other->id);
        $taskid = $this->queue_pending_restore((int)$owner->id, 531, [
            'courseid' => 531,
            'item' => [
                'id' => 412,
                'name' => 'Pending restore page',
                'type' => 'mod_page',
                'private_snapshot_field' => 'must not be exported',
            ],
            'backup_settings' => [
                'course_modules_to_include' => [901, 902],
                'secret_setting' => 'must not be exported',
            ],
        ]);
        $othertaskid = $this->queue_pending_restore((int)$other->id, 532, [
            'courseid' => 532,
            'item' => ['id' => 413, 'name' => 'Other pending page', 'type' => 'mod_page'],
        ]);

        provider::export_user_data(new approved_contextlist($owner, self::COMPONENT, [$context->id, $othercontext->id]));

        $export = writer::with_context($context);
        $path = [get_string('pluginname', self::COMPONENT), 'pending restores', (string)$taskid];
        $data = $export->get_data($path);
        self::assertInstanceOf(\stdClass::class, $data);
        self::assertSame($taskid, $data->task_id);
        self::assertSame(531, $data->destination_course_id);
        self::assertSame(412, $data->item_id);
        self::assertSame('Pending restore page', $data->item_name);
        self::assertSame('mod_page', $data->item_type);
        self::assertIsString($data->scheduled_time);
        self::assertObjectNotHasProperty('customdata', $data);
        self::assertObjectNotHasProperty('backup_settings', $data);
        self::assertObjectNotHasProperty('private_snapshot_field', $data);
        self::assertFalse($export->has_any_data([
            get_string('pluginname', self::COMPONENT), 'pending restores', (string)$othertaskid,
        ]));
        self::assertFalse(writer::with_context($othercontext)->has_any_data());
    }

    /**
     * Export requires explicit approval of the requesting user's own context.
     */
    public function test_export_user_data_rejects_empty_and_unrelated_approvals(): void {
        $generator = self::getDataGenerator();
        $owner = $generator->create_user();
        $context = user_context::instance($owner->id);
        $othercontext = user_context::instance($generator->create_user()->id);
        $itemid = $this->create_item($owner->id, 'Cart item');
        $this->create_backup($context, $itemid, 'item.mbz');

        foreach ([[], [\context_system::instance()->id, $othercontext->id]] as $approvedids) {
            provider::export_user_data(new approved_contextlist($owner, self::COMPONENT, $approvedids));
            self::assertFalse(writer::with_context($context)->has_any_data_in_any_context());
        }
    }

    /**
     * All deletion APIs remove both records and the entire owned backup area.
     *
     * @param string $operation Deletion API to exercise.
     */
    #[DataProvider('deletion_operations')]
    public function test_deletion_removes_only_the_selected_users_cart_data(string $operation): void {
        global $DB;

        $generator = self::getDataGenerator();
        $owner = $generator->create_user();
        $context = user_context::instance($owner->id);
        $otheruser = $generator->create_user();
        $othercontext = user_context::instance($otheruser->id);
        $itemid = $this->create_item($owner->id, 'Owned cart item');
        $ownedfile = $this->create_backup($context, $itemid, 'owned.mbz');
        $orphanfile = $this->create_backup($context, 0, 'unlinked.mbz');
        $otheritemid = $this->create_item($otheruser->id, 'Other cart item');
        $otherfile = $this->create_backup($othercontext, $otheritemid, 'other.mbz');
        $cache = \cache::make(self::COMPONENT, 'section_names');
        $ownedhash = $ownedfile->get_contenthash();
        $orphanhash = $orphanfile->get_contenthash();
        $otherhash = $otherfile->get_contenthash();
        self::assertTrue($cache->set($ownedhash, [1 => 'Owned section']));
        self::assertTrue($cache->set($orphanhash, [2 => 'Orphan section']));
        self::assertTrue($cache->set($otherhash, [3 => 'Other section']));

        switch ($operation) {
            case 'context':
                provider::delete_data_for_all_users_in_context($context);
                break;
            case 'user':
                provider::delete_data_for_user(new approved_contextlist(
                    $owner,
                    self::COMPONENT,
                    [$context->id, $othercontext->id],
                ));
                break;
            case 'userlist':
                provider::delete_data_for_users(new approved_userlist(
                    $context,
                    self::COMPONENT,
                    [$owner->id, $otheruser->id],
                ));
                break;
        }

        $fs = get_file_storage();
        self::assertFalse($DB->record_exists(self::TABLE, ['user_id' => $owner->id]));
        self::assertEmpty($fs->get_area_files($context->id, self::COMPONENT, self::FILEAREA));
        self::assertTrue($DB->record_exists(self::TABLE, ['id' => $otheritemid, 'user_id' => $otheruser->id]));
        self::assertNotFalse($fs->get_file_by_id($otherfile->get_id()));
        self::assertFalse($cache->get($ownedhash));
        self::assertFalse($cache->get($orphanhash));
        self::assertSame([3 => 'Other section'], $cache->get($otherhash));
    }

    /**
     * A real Moodle deletion request must leave durable cleanup after backup publication lock contention.
     */
    public function test_data_request_retries_erasure_after_backup_lock_timeout(): void {
        global $CFG, $DB;

        self::setAdminUser();
        $this->expectOutputRegex('/.*/');
        $owner = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $itemid = $this->create_item($owner->id, 'Deferred deletion');
        $this->create_backup($context, $itemid, 'deferred.mbz');
        $pendingid = $this->queue_pending_restore($owner->id, 0, [
            'item' => ['id' => $itemid, 'name' => 'Deferred deletion', 'type' => 'mod_page'],
        ]);
        $request = \tool_dataprivacy\api::create_data_request($owner->id, \tool_dataprivacy\api::DATAREQUEST_TYPE_DELETE);
        $task = new \tool_dataprivacy\task\process_data_request_task();
        $task->set_custom_data(['requestid' => $request->get('id')]);

        $previousfactory = $CFG->lock_factory ?? null;
        $CFG->lock_factory = \block_sharing_cart\integration\task\backup_contention_lock_factory::class;
        $lockfactory = new \core\lock\file_lock_factory('block_sharing_cart_backup_finalization');
        $lock = $lockfactory->get_lock('user_' . $owner->id, 0);
        self::assertNotFalse($lock);
        try {
            $task->execute();
            self::assertDebuggingCalled();
            $processed = \tool_dataprivacy\api::get_request($request->get('id'));
            self::assertEquals(\tool_dataprivacy\api::DATAREQUEST_STATUS_DELETED, $processed->get('status'));
            $erasure = new \block_sharing_cart\app\restore\erasure();
            self::assertTrue($erasure->is_pending((int)$owner->id));
            $retry = \core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class);
            self::assertCount(1, $retry);
            self::assertNull(reset($retry)->get_userid());
            self::assertFalse(factory::make()->restore()->outcomes()->save_if_pending_restore(
                (int)$owner->id,
                1,
                (int)$pendingid,
                false,
                'Deferred deletion',
                ['to_section_id' => 0, 'refresh_course' => false],
                outcome_repository::COPY_NOT_STARTED
            ));
        } finally {
            $lock->release();
            if ($previousfactory === null) {
                unset($CFG->lock_factory);
            } else {
                $CFG->lock_factory = $previousfactory;
            }
        }

        $this->runAdhocTasks(\block_sharing_cart\task\privacy_erasure_task::class);
        self::assertFalse($erasure->is_pending((int)$owner->id));
        self::assertFalse($DB->record_exists(self::TABLE, ['id' => $itemid]));
        self::assertFalse($DB->record_exists('task_adhoc', ['id' => $pendingid]));
        self::assertEmpty(get_file_storage()->get_area_files($context->id, self::COMPONENT, self::FILEAREA));
    }

    /**
     * Every contended erasure lock leaves a retry and prevents publishing another result.
     *
     * @param string $locktype Lock factory namespace
     */
    #[DataProvider('erasure_locks')]
    public function test_erasure_retries_each_contended_lock(string $locktype): void {
        global $CFG, $DB;

        self::setAdminUser();
        $owner = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $itemid = $this->create_item($owner->id, 'Deferred item');
        $this->create_backup($context, $itemid, 'deferred.mbz');
        $pendingid = $this->queue_pending_restore($owner->id, 0, [
            'item' => ['id' => $itemid, 'name' => 'Deferred item', 'type' => 'mod_page'],
        ]);
        $previousfactory = $CFG->lock_factory ?? null;
        $CFG->lock_factory = privacy_contention_lock_factory::class;
        $lockfactory = new \core\lock\file_lock_factory($locktype);
        $lock = $lockfactory->get_lock('user_' . $owner->id, 0);
        self::assertNotFalse($lock);
        $erasure = new \block_sharing_cart\app\restore\erasure();
        try {
            provider::delete_data_for_all_users_in_context($context);
            self::assertDebuggingCalled();
            self::assertTrue($erasure->is_pending((int)$owner->id));
            self::assertTrue($DB->record_exists(self::TABLE, ['id' => $itemid]));
            $tasks = \core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class);
            self::assertCount(1, $tasks);
            $task = reset($tasks);
            $attempts = $task->get_attempts_available();
            privacy_contention_lock_factory::$timeouts = [];
            try {
                $task->execute();
                self::assertTrue(method_exists($task, 'set_soft_retry_delay'));
            } catch (\moodle_exception $exception) {
                self::assertSame('locktimeout', $exception->errorcode);
            }
            self::assertSame($attempts + 1, $task->get_attempts_available());
            self::assertSame([0], privacy_contention_lock_factory::$timeouts[$locktype]);
            self::assertTrue($DB->record_exists('task_adhoc', ['id' => $pendingid]));
            if ($locktype !== 'block_sharing_cart_restore_outcomes') {
                self::assertFalse(factory::make()->restore()->outcomes()->save_if_pending_restore(
                    (int)$owner->id,
                    1,
                    $pendingid,
                    false,
                    'Deferred item',
                    ['to_section_id' => 0, 'refresh_course' => false],
                    outcome_repository::COPY_NOT_STARTED
                ));
            }
        } finally {
            $lock->release();
            if ($previousfactory === null) {
                unset($CFG->lock_factory);
            } else {
                $CFG->lock_factory = $previousfactory;
            }
        }
        $this->runAdhocTasks(\block_sharing_cart\task\privacy_erasure_task::class);
        self::assertFalse($erasure->is_pending((int)$owner->id));
        self::assertFalse($DB->record_exists(self::TABLE, ['id' => $itemid]));
        self::assertFalse($DB->record_exists('task_adhoc', ['id' => $pendingid]));
        self::assertEmpty(get_file_storage()->get_area_files($context->id, self::COMPONENT, self::FILEAREA));
    }

    /**
     * Provide each lock that can delay privacy cleanup.
     *
     * @return array<string, array{string}>
     */
    public static function erasure_locks(): array {
        return [
            'queue' => ['block_sharing_cart_restore_queue'],
            'backup' => ['block_sharing_cart_backup_finalization'],
            'outcomes' => ['block_sharing_cart_restore_outcomes'],
        ];
    }

    /**
     * A request received during existing cleanup must queue its own retry without erasing data early.
     */
    public function test_erasure_request_during_existing_cleanup_is_queued(): void {
        global $CFG, $DB;

        self::setAdminUser();
        $owner = self::getDataGenerator()->create_user();
        $other = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $itemid = $this->create_item($owner->id, 'Deferred item');
        $otheritemid = $this->create_item($other->id, 'Other item');
        $file = $this->create_backup($context, $itemid, 'deferred.mbz');
        $previousfactory = $CFG->lock_factory ?? null;
        $CFG->lock_factory = privacy_contention_lock_factory::class;
        $lockfactory = new \core\lock\file_lock_factory('block_sharing_cart_privacy_erasure');
        $lock = $lockfactory->get_lock('user_' . $owner->id, 0);
        self::assertNotFalse($lock);
        $erasure = new \block_sharing_cart\app\restore\erasure();
        try {
            provider::delete_data_for_all_users_in_context($context);
            self::assertTrue($erasure->is_pending((int)$owner->id));
            self::assertTrue($DB->record_exists(self::TABLE, ['id' => $itemid]));
            self::assertNotFalse(get_file_storage()->get_file_by_id($file->get_id()));
            self::assertCount(1, \core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class));
        } finally {
            $lock->release();
            if ($previousfactory === null) {
                unset($CFG->lock_factory);
            } else {
                $CFG->lock_factory = $previousfactory;
            }
        }
        $this->runAdhocTasks(\block_sharing_cart\task\privacy_erasure_task::class);
        self::assertFalse($erasure->is_pending((int)$owner->id));
        self::assertFalse($DB->record_exists(self::TABLE, ['id' => $itemid]));
        self::assertFalse(get_file_storage()->get_file_by_id($file->get_id()));
        self::assertTrue($DB->record_exists(self::TABLE, ['id' => $otheritemid]));
    }

    /**
     * A contended privacy retry releases the real cron runner and does not exhaust attempts.
     *
     * @param string $locktype Lock factory namespace
     */
    #[DataProvider('erasure_locks')]
    public function test_erasure_retry_releases_cron_runner_without_exhausting_attempts(string $locktype): void {
        global $CFG, $DB;

        $this->preventResetByRollback();
        self::setAdminUser();
        $this->expectOutputRegex('/.*/');
        $owner = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $erasure = new \block_sharing_cart\app\restore\erasure();
        $erasure->queue_retry((int)$owner->id, $context->id);
        $tasks = \core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class);
        self::assertCount(1, $tasks);
        $taskid = (int)reset($tasks)->get_id();
        $previousfactory = $CFG->lock_factory ?? null;
        $CFG->lock_factory = privacy_contention_lock_factory::class;
        $lockfactory = new \core\lock\file_lock_factory($locktype);
        $lock = $lockfactory->get_lock('user_' . $owner->id, 0);
        self::assertNotFalse($lock);
        try {
            privacy_contention_lock_factory::$timeouts = [];
            $task = \core\task\manager::get_adhoc_task($taskid);
            self::assertNotNull($task);
            $attempts = $task->get_attempts_available();
            \core\cron::run_inner_adhoc_task($task);
            $record = $DB->get_record('task_adhoc', ['id' => $taskid], '*', MUST_EXIST);
            self::assertSame($attempts, (int)$record->attemptsavailable);
            self::assertGreaterThan(time(), (int)$record->nextruntime);
            self::assertNull($record->timestarted);
            self::assertSame([0], privacy_contention_lock_factory::$timeouts[$locktype]);
            self::assertTrue($erasure->is_pending((int)$owner->id));
        } finally {
            $lock->release();
            if ($previousfactory === null) {
                unset($CFG->lock_factory);
            } else {
                $CFG->lock_factory = $previousfactory;
            }
        }
        $task = \core\task\manager::get_adhoc_task($taskid);
        self::assertNotNull($task);
        \core\cron::run_inner_adhoc_task($task);
        self::assertFalse($DB->record_exists('task_adhoc', ['id' => $taskid]));
        self::assertFalse($erasure->is_pending((int)$owner->id));
    }

    /**
     * Erasure removes the owner's queued backup payload without touching another user's task.
     */
    public function test_erasure_cancels_only_owners_queued_backups(): void {
        global $DB;

        self::setAdminUser();
        $owner = self::getDataGenerator()->create_user();
        $other = self::getDataGenerator()->create_user();
        $itemid = $this->create_item($owner->id, 'Private pending backup');
        $taskids = [];
        foreach ([$owner, $other] as $user) {
            $task = new \block_sharing_cart\task\asynchronous_backup_task();
            $task->set_userid((int)$user->id);
            $task->set_custom_data(['backupid' => 'pending', 'item' => ['id' => $itemid, 'name' => 'Private pending backup']]);
            $taskids[] = (int)\core\task\manager::queue_adhoc_task($task);
        }
        $context = user_context::instance($owner->id);
        provider::delete_data_for_all_users_in_context($context);
        self::assertFalse($DB->record_exists('task_adhoc', ['id' => $taskids[0]]));
        self::assertTrue($DB->record_exists('task_adhoc', ['id' => $taskids[1]]));
        self::assertFalse($DB->record_exists(self::TABLE, ['id' => $itemid]));
    }

    /**
     * A pending backup is discoverable and exportable even if its cart row is already gone.
     */
    public function test_pending_backup_is_discoverable_and_exported(): void {
        self::setAdminUser();
        $owner = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $task = new \block_sharing_cart\task\asynchronous_backup_task();
        $task->set_userid((int)$owner->id);
        $task->set_custom_data([
            'backupid' => 'private-controller-id',
            'item' => ['id' => 42, 'name' => 'Pending backup', 'type' => 'mod_page'],
            'backup_settings' => ['private' => 'must not be exported'],
        ]);
        $taskid = (int)\core\task\manager::queue_adhoc_task($task);
        self::assertEquals([$context->id], provider::get_contexts_for_userid((int)$owner->id)->get_contextids());
        $users = new userlist($context, self::COMPONENT);
        provider::get_users_in_context($users);
        self::assertEquals([$owner->id], $users->get_userids());
        provider::export_user_data(new approved_contextlist($owner, self::COMPONENT, [$context->id]));
        $data = writer::with_context($context)->get_data([
            get_string('pluginname', self::COMPONENT), 'pending backups', (string)$taskid,
        ]);
        self::assertSame('Pending backup', $data->item_name);
        self::assertObjectNotHasProperty('backup_settings', $data);
        self::assertObjectNotHasProperty('backupid', $data);
    }

    /**
     * Distinct requests retain independent barriers and a stale task cannot erase newer data.
     */
    public function test_erasure_intents_are_independent_for_the_same_user(): void {
        global $DB;

        self::setAdminUser();
        $owner = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $erasure = new \block_sharing_cart\app\restore\erasure();
        $erasure->queue_retry((int)$owner->id, $context->id);
        $erasure->queue_retry((int)$owner->id, $context->id);
        $tasks = array_values(\core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class));
        self::assertCount(2, $tasks);
        self::assertSame(2, $DB->count_records('block_sharing_cart_erasure', ['userid' => $owner->id]));
        $tasks[0]->execute();
        self::assertTrue($erasure->is_pending((int)$owner->id));
        self::assertSame(1, $DB->count_records('block_sharing_cart_erasure', ['userid' => $owner->id]));
        $tasks[1]->execute();
        self::assertFalse($erasure->is_pending((int)$owner->id));
        $newitem = $this->create_item($owner->id, 'Created after cleanup');
        $tasks[0]->execute();
        self::assertTrue($DB->record_exists(self::TABLE, ['id' => $newitem]));
    }

    /**
     * An administrator can delete a retry without permanently abandoning its intent.
     */
    public function test_scheduled_reconciliation_restores_deleted_retry_without_duplicates(): void {
        global $DB;

        self::setAdminUser();
        $owner = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $itemid = $this->create_item($owner->id, 'Pending erasure');
        $erasure = new \block_sharing_cart\app\restore\erasure();
        $erasure->queue_retry((int)$owner->id, $context->id);
        $tasks = \core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class);
        $original = reset($tasks);
        $intentid = (int)$original->get_custom_data()->intentid;
        \core\task\manager::delete_adhoc_task((int)$original->get_id());
        self::assertTrue($erasure->is_pending((int)$owner->id));
        self::assertTrue($DB->record_exists(self::TABLE, ['id' => $itemid]));

        $defaults = \core\task\manager::load_default_scheduled_tasks_for_component(self::COMPONENT);
        self::assertCount(1, array_filter($defaults, static fn($task) =>
            $task instanceof \block_sharing_cart\task\reconcile_privacy_erasure_task));
        \core\task\manager::reset_scheduled_tasks_for_component(self::COMPONENT);
        $registered = \core\task\manager::get_scheduled_task(\block_sharing_cart\task\reconcile_privacy_erasure_task::class);
        self::assertNotFalse($registered);
        self::assertSame('*/5', $registered->get_minute());
        $reconcile = new \block_sharing_cart\task\reconcile_privacy_erasure_task();
        $reconcile->execute();
        $reconcile->execute();
        $tasks = array_values(\core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class));
        self::assertCount(1, $tasks);
        self::assertSame($intentid, (int)$tasks[0]->get_custom_data()->intentid);
        self::assertTrue($erasure->is_pending((int)$owner->id));

        $this->runAdhocTasks(\block_sharing_cart\task\privacy_erasure_task::class);
        self::assertFalse($erasure->is_pending((int)$owner->id));
        self::assertFalse($DB->record_exists(self::TABLE, ['id' => $itemid]));
        $newitem = $this->create_item($owner->id, 'Created after cleanup');
        $original->execute();
        self::assertTrue($DB->record_exists(self::TABLE, ['id' => $newitem]));
    }

    /**
     * An exhausted retry must not block recovery or keep the owner's cart locked.
     */
    public function test_scheduled_reconciliation_recovers_exhausted_retry(): void {
        global $DB;

        self::setAdminUser();
        $clock = $this->mock_clock_with_frozen();
        $generator = self::getDataGenerator();
        $owner = $generator->create_user();
        $context = user_context::instance($owner->id);
        $itemid = $this->create_item($owner->id, 'Pending erasure');
        $erasure = new \block_sharing_cart\app\restore\erasure();
        $erasure->queue_retry((int)$owner->id, $context->id);
        $classname = \block_sharing_cart\task\privacy_erasure_task::class;
        $tasks = \core\task\manager::get_adhoc_tasks($classname);
        $original = reset($tasks);
        $originalid = (int)$original->get_id();
        $data = $original->get_custom_data();
        $DB->update_record('task_adhoc', (object)[
            'id' => $originalid,
            'attemptsavailable' => 1,
            'timestarted' => $clock->time() - HOURSECS,
        ]);
        $this->expectOutputRegex('/Marking orphaned adhoc task/');
        \core\task\manager::cleanup_metadata();
        $exhausted = $DB->get_record('task_adhoc', ['id' => $originalid], '*', MUST_EXIST);
        self::assertSame(0, (int)$exhausted->attemptsavailable);
        self::assertNull($exhausted->timestarted);
        $clock->bump((int)$exhausted->faildelay + 1);
        self::assertNull(\core\task\manager::get_next_adhoc_task($clock->time(), false, $classname));

        $reconcile = new \block_sharing_cart\task\reconcile_privacy_erasure_task();
        $reconcile->execute();
        $reconcile->execute();
        self::assertEquals($exhausted, $DB->get_record('task_adhoc', ['id' => $originalid], '*', MUST_EXIST));
        self::assertTrue($erasure->is_pending((int)$owner->id));
        self::assertTrue($DB->record_exists(self::TABLE, ['id' => $itemid]));

        $replacement = \core\task\manager::get_next_adhoc_task($clock->time(), false, $classname);
        self::assertInstanceOf($classname, $replacement);
        self::assertNotSame($originalid, (int)$replacement->get_id());
        self::assertEquals($data, $replacement->get_custom_data());
        $replacement->execute();
        \core\task\manager::adhoc_task_complete($replacement);
        self::assertNull(\core\task\manager::get_next_adhoc_task($clock->time(), false, $classname));
        self::assertFalse($erasure->is_pending((int)$owner->id));
        self::assertFalse($DB->record_exists(self::TABLE, ['id' => $itemid]));

        $course = $generator->create_course(['format' => 'topics', 'numsections' => 1]);
        $section = get_fast_modinfo($course)->get_section_info(1);
        $newitem = factory::make()->item()->repository()->insert_section(
            $section,
            (int)$owner->id,
            null,
            entity::STATUS_AWAITING_BACKUP
        );
        self::assertTrue($DB->record_exists(self::TABLE, ['id' => $newitem->get_id(), 'user_id' => $owner->id]));
    }

    /**
     * Reconciliation leaves delayed and running retries alone, even with migrated payload ordering.
     */
    public function test_reconciliation_preserves_existing_retries_and_skips_busy_owner(): void {
        global $CFG, $DB;

        self::setAdminUser();
        $owner = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $erasure = new \block_sharing_cart\app\restore\erasure();
        $erasure->queue_retry((int)$owner->id, $context->id);
        $erasure->queue_retry((int)$owner->id, $context->id);
        $tasks = array_values(\core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class));
        $data = $tasks[0]->get_custom_data();
        $DB->set_field('task_adhoc', 'customdata', json_encode([
            'intentid' => $data->intentid, 'contextid' => $data->contextid, 'userid' => $data->userid,
        ]), ['id' => $tasks[0]->get_id()]);
        $delayeduntil = time() + HOURSECS;
        $DB->update_record('task_adhoc', (object)[
            'id' => $tasks[0]->get_id(),
            'nextruntime' => $delayeduntil,
            'faildelay' => HOURSECS,
        ]);
        // An exhausted job can still be running if an administrator started it manually.
        $DB->update_record('task_adhoc', (object)[
            'id' => $tasks[1]->get_id(),
            'attemptsavailable' => 0,
            'timestarted' => time(),
        ]);
        $reconcile = new \block_sharing_cart\task\reconcile_privacy_erasure_task();
        $reconcile->execute();
        self::assertCount(2, \core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class));
        $delayed = $DB->get_record('task_adhoc', ['id' => $tasks[0]->get_id()], 'nextruntime, faildelay', MUST_EXIST);
        self::assertSame($delayeduntil, (int)$delayed->nextruntime);
        self::assertSame(HOURSECS, (int)$delayed->faildelay);

        \core\task\manager::delete_adhoc_task((int)$tasks[0]->get_id());
        $other = self::getDataGenerator()->create_user();
        $othercontext = user_context::instance($other->id);
        $erasure->queue_retry((int)$other->id, $othercontext->id);
        $alltasks = \core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class);
        $othertask = end($alltasks);
        \core\task\manager::delete_adhoc_task((int)$othertask->get_id());
        $previousfactory = $CFG->lock_factory ?? null;
        $CFG->lock_factory = privacy_contention_lock_factory::class;
        $lockfactory = new \core\lock\file_lock_factory('block_sharing_cart_privacy_erasure');
        $lock = $lockfactory->get_lock('user_' . $owner->id, 0);
        self::assertNotFalse($lock);
        try {
            $reconcile->execute();
            self::assertCount(2, \core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class));
            self::assertTrue($erasure->is_pending((int)$owner->id));
            self::assertTrue($erasure->is_pending((int)$other->id));
        } finally {
            $lock->release();
            if ($previousfactory === null) {
                unset($CFG->lock_factory);
            } else {
                $CFG->lock_factory = $previousfactory;
            }
        }
        $reconcile->execute();
        self::assertCount(3, \core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class));
    }

    /**
     * Corrupt task data must not silently complete while an unmatched intent remains.
     */
    public function test_erasure_rejects_mismatched_intent(): void {
        global $DB;

        self::setAdminUser();
        $owner = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $erasure = new \block_sharing_cart\app\restore\erasure();
        $erasure->queue_retry((int)$owner->id, $context->id);
        $tasks = \core\task\manager::get_adhoc_tasks(\block_sharing_cart\task\privacy_erasure_task::class);
        $task = reset($tasks);
        $data = $task->get_custom_data();
        $data->contextid++;
        $task->set_custom_data($data);
        try {
            $task->execute();
            self::fail('A mismatched intent must not be treated as completed.');
        } catch (\coding_exception $error) {
            self::assertStringContainsString('does not match its stored intent', $error->getMessage());
        }
        self::assertTrue($DB->record_exists('block_sharing_cart_erasure', ['id' => $data->intentid]));
        self::assertTrue($erasure->is_pending((int)$owner->id));
    }

    /**
     * The per-owner intent lookup uses one indexed query regardless of unrelated requests.
     */
    public function test_erasure_intent_lookup_uses_user_index(): void {
        global $DB;

        $records = [];
        for ($i = 1; $i <= 500; $i++) {
            $records[] = (object)['userid' => 1000000 + $i, 'contextid' => 2000000 + $i];
        }
        $DB->insert_records('block_sharing_cart_erasure', $records);
        $indexes = $DB->get_indexes('block_sharing_cart_erasure');
        self::assertTrue((bool)array_filter($indexes, static fn(array $index): bool => $index['columns'] === ['userid']));
        $before = $DB->perf_get_queries();
        $pending = (new \block_sharing_cart\app\restore\erasure())->is_pending(1000500);
        self::assertSame(1, $DB->perf_get_queries() - $before);
        self::assertTrue($pending);
        self::assertFalse((new \block_sharing_cart\app\restore\erasure())->is_pending(999999));
    }

    /**
     * An interrupted request cannot persist an intent without its retry, or vice versa.
     */
    public function test_erasure_intent_and_retry_roll_back_together(): void {
        global $DB;

        $this->preventResetByRollback();
        self::setAdminUser();
        $owner = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $taskclass = \core\task\manager::get_canonical_class_name(\block_sharing_cart\task\privacy_erasure_task::class);
        $before = $DB->count_records('task_adhoc', ['classname' => $taskclass]);
        $transaction = $DB->start_delegated_transaction();
        try {
            (new \block_sharing_cart\app\restore\erasure())->queue_retry((int)$owner->id, $context->id);
            self::assertTrue($DB->record_exists('block_sharing_cart_erasure', ['userid' => $owner->id]));
            self::assertSame($before + 1, $DB->count_records('task_adhoc', ['classname' => $taskclass]));
            $transaction->rollback(new \RuntimeException('Test rollback'));
        } catch (\RuntimeException $error) {
            self::assertSame('Test rollback', $error->getMessage());
        }
        self::assertFalse($DB->record_exists('block_sharing_cart_erasure', ['userid' => $owner->id]));
        self::assertSame($before, $DB->count_records('task_adhoc', ['classname' => $taskclass]));
    }

    /**
     * An already-running backup retains its row until it releases Moodle's task lock.
     */
    public function test_erasure_defers_until_running_backup_releases_task_lock(): void {
        global $CFG, $DB;

        self::setAdminUser();
        $owner = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $itemid = $this->create_item($owner->id, 'Running backup');
        $task = new \block_sharing_cart\task\asynchronous_backup_task();
        $task->set_userid((int)$owner->id);
        $task->set_custom_data(['backupid' => 'running', 'item' => ['id' => $itemid, 'name' => 'Running backup']]);
        $taskid = (int)\core\task\manager::queue_adhoc_task($task);
        $previousfactory = $CFG->lock_factory ?? null;
        $CFG->lock_factory = privacy_contention_lock_factory::class;
        $factory = new \core\lock\file_lock_factory('cron');
        $lock = $factory->get_lock('adhoc_' . $taskid, 0);
        self::assertNotFalse($lock);
        try {
            provider::delete_data_for_all_users_in_context($context);
            self::assertDebuggingCalled();
            self::assertTrue($DB->record_exists('task_adhoc', ['id' => $taskid]));
            self::assertTrue((new \block_sharing_cart\app\restore\erasure())->is_pending((int)$owner->id));
        } finally {
            $lock->release();
            if ($previousfactory === null) {
                unset($CFG->lock_factory);
            } else {
                $CFG->lock_factory = $previousfactory;
            }
        }
        $this->runAdhocTasks(\block_sharing_cart\task\privacy_erasure_task::class);
        self::assertFalse($DB->record_exists('task_adhoc', ['id' => $taskid]));
        self::assertFalse($DB->record_exists(self::TABLE, ['id' => $itemid]));
    }

    /**
     * A running task stays queued even if a reentrant database lock appears available.
     */
    public function test_erasure_defers_for_started_backup_with_available_lock(): void {
        global $DB;

        self::setAdminUser();
        $owner = self::getDataGenerator()->create_user();
        $context = user_context::instance($owner->id);
        $itemid = $this->create_item($owner->id, 'Started backup');
        $task = new \block_sharing_cart\task\asynchronous_backup_task();
        $task->set_userid((int)$owner->id);
        $task->set_custom_data(['backupid' => 'running', 'item' => ['id' => $itemid, 'name' => 'Started backup']]);
        $taskid = (int)\core\task\manager::queue_adhoc_task($task);
        $DB->set_field('task_adhoc', 'timestarted', time(), ['id' => $taskid]);
        provider::delete_data_for_all_users_in_context($context);
        self::assertDebuggingCalled();
        self::assertTrue($DB->record_exists('task_adhoc', ['id' => $taskid]));
        self::assertTrue((new \block_sharing_cart\app\restore\erasure())->is_pending((int)$owner->id));
        $DB->set_field('task_adhoc', 'timestarted', null, ['id' => $taskid]);
        $this->runAdhocTasks(\block_sharing_cart\task\privacy_erasure_task::class);
        self::assertFalse($DB->record_exists('task_adhoc', ['id' => $taskid]));
        self::assertFalse($DB->record_exists(self::TABLE, ['id' => $itemid]));
    }

    /**
     * A pending retry is discoverable, exportable and prevents new cart roots until cleanup completes.
     */
    public function test_pending_erasure_is_discoverable_and_blocks_new_cart_items(): void {
        self::setAdminUser();
        $generator = self::getDataGenerator();
        $owner = $generator->create_user();
        $context = user_context::instance($owner->id);
        $course = $generator->create_course(['format' => 'topics', 'numsections' => 1]);
        $section = get_fast_modinfo($course)->get_section_info(1);
        $erasure = new \block_sharing_cart\app\restore\erasure();
        $erasure->queue_retry((int)$owner->id, $context->id);
        self::assertEquals([$context->id], provider::get_contexts_for_userid((int)$owner->id)->get_contextids());
        $users = new userlist($context, self::COMPONENT);
        provider::get_users_in_context($users);
        self::assertEquals([$owner->id], $users->get_userids());
        provider::export_user_data(new approved_contextlist($owner, self::COMPONENT, [$context->id]));
        $export = writer::with_context($context)->get_data([get_string('pluginname', self::COMPONENT), 'pending erasure']);
        self::assertEquals($owner->id, $export->user_id);
        self::assertEquals($context->id, $export->context_id);
        try {
            factory::make()->item()->repository()->insert_section($section, (int)$owner->id, null, entity::STATUS_AWAITING_BACKUP);
            self::fail('A new cart item must not be added while erasure is pending.');
        } catch (\moodle_exception $exception) {
            self::assertSame('privacy:erasurepending', $exception->errorcode);
        }
        $this->runAdhocTasks(\block_sharing_cart\task\privacy_erasure_task::class);
        $item = factory::make()->item()->repository()->insert_section(
            $section,
            (int)$owner->id,
            null,
            entity::STATUS_AWAITING_BACKUP
        );
        self::assertGreaterThan(0, $item->get_id());
    }

    /**
     * Provide the privacy deletion APIs to exercise.
     *
     * @return array<string, array{string}> Named deletion operations.
     */
    public static function deletion_operations(): array {
        return [
            'all users in context' => ['context'],
            'approved contexts for a user' => ['user'],
            'approved users in context' => ['userlist'],
        ];
    }

    /**
     * A restore outcome alone is discoverable and erasable even after its destination course is deleted.
     */
    public function test_delete_data_for_user_removes_cache_only_outcomes_for_deleted_course(): void {
        global $DB;

        $this->setAdminUser();
        $generator = self::getDataGenerator();
        $owner = $generator->create_user();
        $otheruser = $generator->create_user();
        $context = user_context::instance($owner->id);
        $course = $generator->create_course();
        $courseid = (int)$course->id;
        $destination = ['to_section_id' => 0, 'refresh_course' => true];
        $outcomes = factory::make()->restore()->outcomes();
        self::assertTrue($outcomes->save(
            (int)$owner->id,
            $courseid,
            1,
            false,
            'Owned copy',
            $destination,
            outcome_repository::COPY_COMPLETED,
        ));
        self::assertTrue($outcomes->save(
            (int)$otheruser->id,
            $courseid,
            2,
            false,
            'Other copy',
            $destination,
            outcome_repository::COPY_COMPLETED,
        ));
        self::assertTrue(delete_course($course, false));
        self::assertFalse($DB->record_exists('course', ['id' => $courseid]));
        self::assertFalse($DB->record_exists(self::TABLE, ['user_id' => $owner->id]));
        self::assertEmpty(get_file_storage()->get_area_files($context->id, self::COMPONENT, self::FILEAREA));
        self::assertArrayHasKey(1, $outcomes->get_recent((int)$owner->id, $courseid));
        $otheroutcomes = $outcomes->get_recent((int)$otheruser->id, $courseid);
        self::assertArrayHasKey(2, $otheroutcomes);

        $contexts = provider::get_contexts_for_userid((int)$owner->id);
        self::assertEquals([$context->id], $contexts->get_contextids());
        $users = new userlist($context, self::COMPONENT);
        provider::get_users_in_context($users);
        self::assertEquals([$owner->id], $users->get_userids());

        provider::delete_data_for_user(new approved_contextlist($owner, self::COMPONENT, $contexts->get_contextids()));

        self::assertSame([], $outcomes->get_recent((int)$owner->id, $courseid));
        self::assertSame($otheroutcomes, $outcomes->get_recent((int)$otheruser->id, $courseid));
        self::assertEquals([$context->id], provider::get_contexts_for_userid((int)$owner->id)->get_contextids());
        $this->runAdhocTasks(\block_sharing_cart\task\privacy_erasure_task::class);
        self::assertEmpty(provider::get_contexts_for_userid((int)$owner->id)->get_contextids());
    }

    /**
     * Unrelated contexts or users cannot delete an existing cart.
     */
    public function test_deletion_rejects_unrelated_contexts_and_unapproved_users(): void {
        global $DB;

        $generator = self::getDataGenerator();
        $owner = $generator->create_user();
        $context = user_context::instance($owner->id);
        $otheruser = $generator->create_user();
        $othercontext = user_context::instance($otheruser->id);
        $systemcontext = \context_system::instance();
        $itemid = $this->create_item($owner->id, 'Owned cart item');
        $file = $this->create_backup($context, $itemid, 'owned.mbz');
        $otheritemid = $this->create_item($otheruser->id, 'Other cart item');
        $otherfile = $this->create_backup($othercontext, $otheritemid, 'other.mbz');

        provider::delete_data_for_all_users_in_context($systemcontext);
        provider::delete_data_for_user(new approved_contextlist(
            $owner,
            self::COMPONENT,
            [$systemcontext->id, $othercontext->id],
        ));
        provider::delete_data_for_users(new approved_userlist($systemcontext, self::COMPONENT, [$owner->id]));
        provider::delete_data_for_users(new approved_userlist($context, self::COMPONENT, [$otheruser->id]));

        $fs = get_file_storage();
        self::assertTrue($DB->record_exists(self::TABLE, ['id' => $itemid]));
        self::assertTrue($DB->record_exists(self::TABLE, ['id' => $otheritemid]));
        self::assertNotFalse($fs->get_file_by_id($file->get_id()));
        self::assertNotFalse($fs->get_file_by_id($otherfile->get_id()));
    }

    /**
     * Core's file-deletion callback invalidates only Sharing Cart backup hashes after the file record is gone.
     */
    public function test_core_file_deletion_invalidates_only_sharing_cart_backup_cache(): void {
        $context = user_context::instance(self::getDataGenerator()->create_user()->id);
        $backupfile = $this->create_backup($context, 0, 'deleted-backup.mbz');
        $hash = $backupfile->get_contenthash();
        $cache = \cache::make(self::COMPONENT, 'section_names');
        self::assertTrue($cache->set($hash, [7 => 'Cached title']));

        $unrelatedfile = get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => self::COMPONENT,
            'filearea' => 'unrelated',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'unrelated.txt',
            'userid' => $context->instanceid,
        ], 'Sharing Cart privacy fixture: deleted-backup.mbz');
        self::assertSame($hash, $unrelatedfile->get_contenthash());

        $unrelatedfile->delete();
        self::assertSame([7 => 'Cached title'], $cache->get($hash));

        $backupfile->delete();
        self::assertFalse($cache->get($hash));
    }

    /**
     * Insert a cart row without running the backup task.
     *
     * @param int $userid Owner of the cart item.
     * @param string $name Item name.
     * @return int Item ID.
     */
    private function create_item(int $userid, string $name): int {
        global $DB;

        return $DB->insert_record(self::TABLE, [
            'user_id' => $userid,
            'old_instance_id' => 1,
            'type' => 'mod_page',
            'name' => $name,
            'status' => entity::STATUS_BACKEDUP,
            'original_course_fullname' => 'Source course',
            'version' => entity::CURRENT_BACKUP_VERSION,
            'timecreated' => 1700000000,
            'timemodified' => 1700000000,
        ]);
    }

    /**
     * Store harmless fixture content in the cart backup file area.
     *
     * @param user_context $context Owner's context.
     * @param int $itemid Cart item ID.
     * @param string $filename Backup filename.
     * @return \stored_file Stored fixture.
     */
    private function create_backup(user_context $context, int $itemid, string $filename): \stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => self::COMPONENT,
            'filearea' => self::FILEAREA,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
            'userid' => $context->instanceid,
        ], 'Sharing Cart privacy fixture: ' . $filename);
    }

    /**
     * Queue a restore task with the supplied snapshot for privacy-provider tests.
     *
     * @param int $userid Owner of the queued restore.
     * @param int $courseid Restore destination.
     * @param array $customdata Serialized task snapshot.
     * @return int Queued task ID.
     */
    private function queue_pending_restore(int $userid, int $courseid, array $customdata): int {
        $task = new \block_sharing_cart\task\asynchronous_restore_task();
        $customdata['courseid'] = $customdata['courseid'] ?? $courseid;
        $task->set_custom_data($customdata);
        $task->set_userid($userid);
        return (int)\core\task\manager::queue_adhoc_task($task);
    }

    /**
     * The preference is declared in plugin metadata.
     *
     * @return void
     */
    public function test_get_metadata_declares_basket_notice_preference(): void {
        $collection = provider::get_metadata(new collection('block_sharing_cart'));
        $preferences = array_filter(
            $collection->get_collection(),
            static fn($type): bool => $type instanceof user_preference
        );

        self::assertCount(1, $preferences);
        $preference = reset($preferences);
        self::assertSame('block_sharing_cart_basket_notice_dismissed', $preference->get_name());
        self::assertSame(
            'privacy:metadata:preference:block_sharing_cart_basket_notice_dismissed',
            $preference->get_summary()
        );
    }

    /**
     * A saved dismissal preference is exported for its user.
     *
     * @return void
     */
    public function test_export_user_preferences_exports_basket_notice_dismissal(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        set_user_preference('block_sharing_cart_basket_notice_dismissed', '1', $user);

        provider::export_user_preferences($user->id);

        $writer = writer::with_context(\context_system::instance());
        $preferences = $writer->get_user_preferences('block_sharing_cart');
        self::assertSame('1', $preferences->block_sharing_cart_basket_notice_dismissed->value);
        $description = $preferences->block_sharing_cart_basket_notice_dismissed->description;
        self::assertSame(
            get_string('privacy:metadata:preference:block_sharing_cart_basket_notice_dismissed', 'block_sharing_cart'),
            $description
        );
        self::assertStringNotContainsString('[[', $description);
    }

    /**
     * No preference is exported when the user has not dismissed the notice.
     *
     * @return void
     */
    public function test_export_user_preferences_skips_unset_preference(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();

        provider::export_user_preferences($user->id);

        $writer = writer::with_context(\context_system::instance());
        self::assertFalse($writer->has_any_data());
    }
}
