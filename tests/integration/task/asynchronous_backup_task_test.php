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

use block_sharing_cart\app\factory;
use block_sharing_cart\app\item\entity;
use block_sharing_cart\task\asynchronous_backup_task;

// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();
// @codeCoverageIgnoreEnd

require_once(__DIR__ . '/../../fixtures/backup_publication_test_task.php');
require_once(__DIR__ . '/../../fixtures/backup_contention_lock_factory.php');

/**
 * Async backup tests for the Sharing Cart block.
 *
 * @package   block_sharing_cart
 * @copyright moxis
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(asynchronous_backup_task::class)]
final class asynchronous_backup_task_test extends \advanced_testcase
{
    /** @var factory $factory */
    private factory $factory;

    /**
     * setUp
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->factory = factory::make();
    }

    /**
     * create_section
     *
     * @param int $courseid
     * @param array $record
     * @return object
     */
    private function create_section(int $courseid, array $record = []): object {
        $db = $this->factory->moodle()->db();

        $record['course'] = $courseid;

        if (!isset($record['section'])) {
            $lastsectionnumber = (int)$db->get_field(
                'course_sections',
                'MAX(section)',
                ['course' => $courseid]
            );
            $record['section'] = $lastsectionnumber + 1;
        }

        $section = self::getDataGenerator()->create_course_section($record);
        return $db->get_record(
            'course_sections',
            ['id' => $section->id],
            '*',
            MUST_EXIST
        );
    }

    /**
     * create_task
     *
     * @param asynchronous_backup_task $task
     * @param callable|null $beforefinalize Run immediately before backup finalization.
     * @return asynchronous_backup_task
     */
    private function create_task(asynchronous_backup_task $task, ?callable $beforefinalize = null): asynchronous_backup_task {
        return new class ($task, $beforefinalize) extends asynchronous_backup_task {
            /** @var asynchronous_backup_task $task */
            private asynchronous_backup_task $task;
            /** @var ?\Closure Callback run immediately before backup finalization. */
            private ?\Closure $beforefinalize;

            /**
             * __construct
             *
             * @param asynchronous_backup_task $task
             * @param callable|null $beforefinalize
             */
            public function __construct(asynchronous_backup_task $task, ?callable $beforefinalize = null) {
                $this->task = $task;
                $this->task->output = false;
                $this->beforefinalize = $beforefinalize === null ? null : \Closure::fromCallable($beforefinalize);
            }

            /**
             * factory
             *
             * @return factory
             */
            protected function factory(): factory {
                return $this->task->factory();
            }

            /**
             * db
             *
             * @return \moodle_database
             */
            protected function db(): \moodle_database {
                return $this->task->db();
            }

            /**
             * get_backup_id
             *
             * @return string
             */
            protected function get_backup_id(): string {
                return $this->task->get_backup_id();
            }

            /**
             * get_backup_controller
             *
             * @return ?\backup_controller
             */
            public function get_backup_controller(): ?\backup_controller {
                return $this->task->get_backup_controller();
            }

            /**
             * execute
             *
             * @return void
             */
            public function execute(): void {
                $this->task->execute();
            }

            /**
             * retry_until_success
             *
             * @return bool
             */
            public function retry_until_success(): bool {
                return $this->task->retry_until_success();
            }

            /**
             * before_backup_started_hook
             *
             * @param \backup_controller $backupcontroller
             * @return void
             */
            protected function before_backup_started_hook(\backup_controller $backupcontroller): void {
                $this->task->before_backup_started_hook($backupcontroller);
            }

            /**
             * after_backup_finished_hook
             *
             * @param \backup_controller $backupcontroller
             * @return void
             */
            protected function after_backup_finished_hook(\backup_controller $backupcontroller): void {
                if ($this->beforefinalize !== null) {
                    ($this->beforefinalize)();
                }
                $this->task->after_backup_finished_hook($backupcontroller);
            }

            /**
             * Call a method on the task under test.
             *
             * @param string $method
             * @param mixed ...$args
             * @return mixed
             */
            public function call(string $method, mixed ...$args): mixed {
                return $this->task->{$method}(...$args);
            }

            /**
             * Run the wrapped finalization hook, including the race-injection callback.
             *
             * @param \backup_controller $backupcontroller
             * @return void
             */
            public function finalize(\backup_controller $backupcontroller): void {
                $this->after_backup_finished_hook($backupcontroller);
            }
        };
    }

    /**
     * test_backup_section_with_quiz_expected_questionbank_setting_value_returns_true
     *
     * @return void
     */
    public function test_backup_section_with_quiz_expected_questionbank_setting_value_returns_true(): void {
        global $USER;
        self::setAdminUser();

        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $section = $this->create_section($course->id, [
            'name' => 'Test Section 1',
        ]);
        $generator->create_module('quiz', [
            'course' => $course->id,
            'section' => $section->section,
            'name' => 'Test Quiz 1',
        ]);
        $generator->create_module('label', [
            'course' => $course->id,
            'section' => $section->section,
            'name' => 'Test Label 1',
        ]);
        $generator->enrol_user($USER->id, $course->id, 'editingteacher');

        $item = $this->factory->item()->repository()->insert_section(
            $section,
            $USER->id,
            null,
            entity::STATUS_AWAITING_BACKUP
        );

        $handler = $this->factory->backup()->handler();
        $task = $this->create_task($handler->backup_section(
            $section,
            $item,
            [
                'users' => false,
                'anonymize' => false,
            ]
        )["task"]);

        $controller = $task->get_backup_controller();
        self::assertNotEmpty($controller);

        $plan = $controller->get_plan();

        if (!$plan->setting_exists('questionbank')) {
            self::markTestSkipped(
                "Skip the test because the 'questionbank' setting does not exist in the backup plan."
            );
        }

        $task->call('before_backup_started_hook', $controller);

        $setting = $plan->get_setting('questionbank');
        self::assertTrue(
            (bool)$setting->get_value(),
            'Expected questionbank setting to be true when quiz is present in the section backup'
        );
    }

    /**
     * test_backup_section_with_no_quiz_expected_questionbank_setting_value_returns_false
     *
     * @return void
     */
    public function test_backup_section_with_no_quiz_expected_questionbank_setting_value_returns_false(): void {
        global $USER;
        self::setAdminUser();

        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $section = $this->create_section($course->id, [
            'name' => 'Test Section 1',
        ]);
        $generator->create_module(
            'label', // Using label so questionbank setting is absent.
            [
                'course' => $course->id,
                'section' => $section->section,
                'name' => 'Test Label 1',
            ]
        );

        // Enroll the user as an editing teacher in the course.
        $generator->enrol_user($USER->id, $course->id, 'editingteacher');

        $item = $this->factory->item()->repository()->insert_section(
            $section,
            $USER->id,
            null,
            entity::STATUS_AWAITING_BACKUP
        );

        $handler = $this->factory->backup()->handler();
        $task = $this->create_task($handler->backup_section(
            $section,
            $item,
            [
                'users' => false,
                'anonymize' => false,
            ]
        )["task"]);

        $controller = $task->get_backup_controller();
        self::assertNotEmpty($controller);

        $plan = $controller->get_plan();
        if (!$plan->setting_exists('questionbank')) {
            self::markTestSkipped(
                "Skip the test because the 'questionbank' setting does not exist in the backup plan."
            );
        }

        $task->call('before_backup_started_hook', $controller);

        $setting = $plan->get_setting('questionbank');
        self::assertFalse(
            (bool)$setting->get_value(),
            'Expected questionbank setting to be false when no quiz is present in the section backup'
        );
    }

    /**
     * A subsection backup includes its quiz question bank and completes successfully.
     *
     * @return void
     */
    public function test_backup_subsection_with_quiz_executes_and_includes_questionbank(): void {
        global $DB, $USER;
        self::setAdminUser();

        if (!$DB->record_exists('modules', ['name' => 'subsection'])) {
            self::markTestSkipped('Subsections are not supported on this Moodle version.');
        }

        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $subsection = $generator->create_module('subsection', [
            'course' => $course->id,
            'section' => 1,
        ]);
        $subsectioncm = $DB->get_record(
            'course_modules',
            ['id' => $subsection->cmid],
            'id, instance',
            MUST_EXIST
        );
        $delegatedsection = $DB->get_record(
            'course_sections',
            [
                'course' => $course->id,
                'component' => 'mod_subsection',
                'itemid' => $subsectioncm->instance,
            ],
            '*',
            MUST_EXIST
        );

        $quiz = $generator->create_module('quiz', [
            'course' => $course->id,
            'section' => $delegatedsection->section,
            'name' => 'Quiz in subsection',
        ]);
        $questiongenerator = $generator->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category([
            'contextid' => \context_course::instance($course->id)->id,
        ]);
        $question = $questiongenerator->create_question(
            'shortanswer',
            null,
            ['category' => $category->id]
        );
        quiz_add_quiz_question($question->id, $quiz);

        $generator->enrol_user($USER->id, $course->id, 'editingteacher');
        $item = $this->factory->item()->repository()->insert_section(
            $delegatedsection,
            $USER->id,
            null,
            entity::STATUS_AWAITING_BACKUP
        );

        // Subsection backup uses a course backup with the delegated section selected.
        $handler = $this->factory->backup()->handler();
        $backup = $handler->backup_section(
            $delegatedsection,
            $item,
            [
                'users' => false,
                'anonymize' => false,
            ]
        );
        $task = $this->create_task($backup['task']);

        $controller = $backup['controller'];
        self::assertNotEmpty($controller);
        $plan = $controller->get_plan();
        $hasquestionbanksetting = $plan->setting_exists('questionbank');

        $task->call('before_backup_started_hook', $controller);
        if ($hasquestionbanksetting) {
            self::assertTrue(
                (bool)$plan->get_setting('questionbank')->get_value(),
                'Expected the quiz question bank to be included for a subsection backup'
            );
        }

        // Exercise the real asynchronous backup, including creation of the Sharing Cart backup file.
        $task->execute();

        $backedupitem = $this->factory->item()->repository()->get_by_id($item->get_id());
        self::assertSame(entity::STATUS_BACKEDUP, $backedupitem->get_status());
        self::assertNotEmpty($backedupitem->get_file_id());

        $childitems = $this->factory->item()->repository()->get_by_parent_item_id($item->get_id());
        self::assertCount(1, $childitems);
        self::assertSame('mod_quiz', $childitems->first()->get_type());
    }

    /**
     * Erasure can complete after archive preparation and before final publication without an archive being recreated.
     */
    public function test_erasure_during_backup_finalization_discards_prepared_archive(): void {
        global $DB, $USER;
        self::setAdminUser();

        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $section = $this->create_section($course->id, ['name' => 'Erased backup section']);
        $generator->create_module('page', [
            'course' => $course->id,
            'section' => $section->section,
            'name' => 'Erased backup page',
        ]);
        $item = $this->factory->item()->repository()->insert_section(
            $section,
            $USER->id,
            null,
            entity::STATUS_AWAITING_BACKUP
        );

        $backup = $this->factory->backup()->handler()->backup_section(
            $section,
            $item,
            ['users' => false, 'anonymize' => false]
        );
        $usercontext = \core\context\user::instance((int)$USER->id);
        $erasurecompletedbeforepublication = false;
        $task = new class ($this->factory, function () use ($usercontext, &$erasurecompletedbeforepublication): void {
            \block_sharing_cart\privacy\provider::delete_data_for_all_users_in_context($usercontext);
            $erasurecompletedbeforepublication = true;
        }) extends asynchronous_backup_task {
            /** @var factory Test factory. */
            private factory $testfactory;
            /** @var \Closure Callback run after archive metadata preparation, before lock acquisition. */
            private \Closure $afterprepare;

            /**
             * Constructor.
             *
             * @param factory $testfactory
             * @param callable $afterprepare
             */
            public function __construct(factory $testfactory, callable $afterprepare) {
                $this->testfactory = $testfactory;
                $this->afterprepare = \Closure::fromCallable($afterprepare);
                $this->output = false;
            }

            /**
             * Return the test factory.
             *
             * @return factory
             */
            protected function factory(): factory {
                return $this->testfactory;
            }

            /**
             * Prepare metadata, then run erasure before the finalization lock is acquired.
             *
             * @param \stored_file $file
             * @param entity $item
             * @param array $sectiontree
             * @return array
             */
            protected function prepare_backup_item_data(\stored_file $file, entity $item, array $sectiontree): array {
                $backupdata = parent::prepare_backup_item_data($file, $item, $sectiontree);
                ($this->afterprepare)();
                return $backupdata;
            }

            /**
             * Run the pre-backup hook for the test controller.
             *
             * @param \backup_controller $controller
             * @return void
             */
            public function prepare(\backup_controller $controller): void {
                $this->before_backup_started_hook($controller);
            }

            /**
             * Run the finalization hook for the completed test backup.
             *
             * @param \backup_controller $controller
             * @return void
             */
            public function finalize(\backup_controller $controller): void {
                $this->after_backup_finished_hook($controller);
            }
        };
        $task->set_custom_data($backup['task']->get_custom_data());
        $task->set_userid((int)$USER->id);
        $task->set_id((int)$backup['task']->get_id());

        $controller = $backup['controller'];
        $task->prepare($controller);
        \backup_controller_dbops::apply_version_and_release();
        $controller->execute_plan();
        $task->finalize($controller);
        $controller->destroy();

        self::assertTrue($erasurecompletedbeforepublication);
        self::assertFalse($DB->record_exists('block_sharing_cart_items', ['id' => $item->get_id()]));
        self::assertEmpty(get_file_storage()->get_area_files(
            $usercontext->id,
            'block_sharing_cart',
            'backup',
            $item->get_id(),
            false
        ));
    }

    /**
     * A queued erasure must block a prepared backup even before its cart row is deleted.
     */
    public function test_pending_erasure_prevents_backup_publication(): void {
        global $DB, $USER;

        self::setAdminUser();
        $this->expectOutputRegex('/.*/');
        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $section = $this->create_section($course->id, ['name' => 'Pending erasure']);
        $generator->create_module('page', ['course' => $course->id, 'section' => $section->section, 'name' => 'Page']);
        $item = $this->factory->item()->repository()->insert_section(
            $section,
            (int)$USER->id,
            null,
            entity::STATUS_AWAITING_BACKUP
        );
        $this->factory->backup()->handler()->backup_section(
            $section,
            $item,
            ['users' => false, 'anonymize' => false]
        );
        $context = \core\context\user::instance((int)$USER->id);
        (new \block_sharing_cart\app\restore\erasure())->queue_retry((int)$USER->id, $context->id);
        $this->runAdhocTasks(asynchronous_backup_task::class);

        self::assertTrue($DB->record_exists('block_sharing_cart_items', ['id' => $item->get_id()]));
        self::assertEmpty(get_file_storage()->get_area_files($context->id, 'block_sharing_cart', 'backup', false, 'id', false));
        self::assertNotEquals(
            entity::STATUS_BACKEDUP,
            $this->factory->item()->repository()->get_by_id($item->get_id())->get_status()
        );
        $this->runAdhocTasks(\block_sharing_cart\task\privacy_erasure_task::class);
        self::assertFalse($DB->record_exists('block_sharing_cart_items', ['id' => $item->get_id()]));
    }

    /**
     * An erased cart item must not be queued after a slow backup controller was prepared.
     */
    public function test_backup_queue_rejects_an_item_erased_before_queueing(): void {
        global $USER;

        self::setAdminUser();
        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $section = $this->create_section($course->id, ['name' => 'Erased before queueing']);
        $generator->create_module('page', ['course' => $course->id, 'section' => $section->section, 'name' => 'Page']);
        $item = $this->factory->item()->repository()->insert_section(
            $section,
            (int)$USER->id,
            null,
            entity::STATUS_AWAITING_BACKUP
        );
        \block_sharing_cart\privacy\provider::delete_data_for_all_users_in_context(
            \core\context\user::instance((int)$USER->id)
        );
        try {
            $this->factory->backup()->handler()->backup_section(
                $section,
                $item,
                ['users' => false, 'anonymize' => false]
            );
            self::fail('An erased item must not create another backup task.');
        } catch (\moodle_exception $exception) {
            self::assertContains($exception->errorcode, ['invalidrecord', 'privacy:erasurepending']);
        }
        self::assertEmpty(\core\task\manager::get_adhoc_tasks(asynchronous_backup_task::class));
    }

    /**
     * Erasure cancels only the controller referenced by the owner's queued task.
     */
    public function test_erasure_cancels_only_matching_queued_backup_controller(): void {
        global $CFG, $DB, $USER;

        self::setAdminUser();
        set_config('enableasyncbackup', 1);
        $userid = (int)$USER->id;
        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $foreigncourse = $generator->create_course();
        $otheruser = $generator->create_user();
        $generator->enrol_user($otheruser->id, $foreigncourse->id, 'editingteacher');
        $section = $this->create_section($course->id);
        $item = $this->factory->item()->repository()->insert_section(
            $section,
            $userid,
            null,
            entity::STATUS_AWAITING_BACKUP
        );
        $backupfactory = $this->factory->backup();
        $backup = $backupfactory->handler()->backup_section($section, $item);
        $backupid = $backup['controller']->get_backupid();
        $backup['controller']->destroy();

        // A separate controller of the same owner, and one belonging to somebody else, must survive.
        $othercontroller = $backupfactory->backup_controller(\backup::TYPE_1COURSE, $othercourse->id, $userid);
        $otherid = $othercontroller->get_backupid();
        $othercontroller->destroy();
        $foreigncontroller = $backupfactory->backup_controller(\backup::TYPE_1COURSE, $foreigncourse->id, $otheruser->id);
        $foreignid = $foreigncontroller->get_backupid();
        $foreigncontroller->destroy();

        // Even a task owned by this user must not cancel another user's controller.
        $mismatchedtask = new asynchronous_backup_task();
        $mismatchedtask->set_userid($userid);
        $mismatchedtask->set_custom_data(['backupid' => $foreignid]);
        $mismatchedtaskid = \core\task\manager::queue_adhoc_task($mismatchedtask);
        self::assertNotEmpty($mismatchedtaskid);
        $malformedtask = new asynchronous_backup_task();
        $malformedtask->set_userid($userid);
        $malformedtask->set_custom_data(['backupid' => ['not-a-backup-id']]);
        $malformedtaskid = \core\task\manager::queue_adhoc_task($malformedtask);
        self::assertNotEmpty($malformedtaskid);

        $DB->insert_record('backup_logs', (object)[
            'backupid' => $backupid,
            'loglevel' => \backup::LOG_INFO,
            'message' => 'Queued backup log',
            'timecreated' => time(),
        ]);
        $backupdir = make_backup_temp_directory($backupid);
        file_put_contents($backupdir . '/pending.txt', 'Pending backup data');
        $logfile = $CFG->backuptempdir . '/' . $backupid . '.log';
        file_put_contents($logfile, 'Queued backup log', FILE_APPEND);
        $foreignlogid = $DB->insert_record('backup_logs', (object)[
            'backupid' => $foreignid,
            'loglevel' => \backup::LOG_INFO,
            'message' => 'Unrelated backup log',
            'timecreated' => time(),
        ]);
        $foreigndir = make_backup_temp_directory($foreignid);
        file_put_contents($foreigndir . '/pending.txt', 'Unrelated backup data');
        self::assertFileExists($logfile);
        self::assertTrue(\async_helper::is_async_pending($course->id, \backup::TYPE_1COURSE, \backup::OPERATION_BACKUP));
        self::assertTrue(\async_helper::is_async_pending($othercourse->id, \backup::TYPE_1COURSE, \backup::OPERATION_BACKUP));
        self::setUser($otheruser);
        self::assertTrue(\async_helper::is_async_pending($foreigncourse->id, \backup::TYPE_1COURSE, \backup::OPERATION_BACKUP));
        self::setAdminUser();

        (new \block_sharing_cart\app\restore\erasure())->delete($userid, \context_user::instance($userid)->id);

        self::assertFalse(\async_helper::is_async_pending($course->id, \backup::TYPE_1COURSE, \backup::OPERATION_BACKUP));
        self::assertTrue(\async_helper::is_async_pending($othercourse->id, \backup::TYPE_1COURSE, \backup::OPERATION_BACKUP));
        self::assertFalse($DB->record_exists('task_adhoc', ['id' => $backup['task']->get_id()]));
        self::assertFalse($DB->record_exists('task_adhoc', ['id' => $mismatchedtaskid]));
        self::assertFalse($DB->record_exists('task_adhoc', ['id' => $malformedtaskid]));
        self::assertFalse($DB->record_exists('backup_controllers', ['backupid' => $backupid]));
        self::assertFalse($DB->record_exists('backup_logs', ['backupid' => $backupid]));
        self::assertDirectoryDoesNotExist($backupdir);
        self::assertFileDoesNotExist($logfile);
        self::assertTrue($DB->record_exists('backup_controllers', ['backupid' => $otherid]));
        self::assertTrue($DB->record_exists('backup_controllers', ['backupid' => $foreignid]));
        self::assertTrue($DB->record_exists('backup_logs', ['id' => $foreignlogid]));
        self::assertFileExists($foreigndir . '/pending.txt');
        self::setUser($otheruser);
        self::assertTrue(\async_helper::is_async_pending($foreigncourse->id, \backup::TYPE_1COURSE, \backup::OPERATION_BACKUP));
        remove_dir($foreigndir);
    }

    /**
     * Failed artifact cleanup must leave both the queued task and its controller available for retry.
     */
    public function test_erasure_retries_when_backup_artifact_cleanup_fails(): void {
        global $CFG, $DB, $USER;

        self::setAdminUser();
        set_config('enableasyncbackup', 1);
        $userid = (int)$USER->id;
        $course = self::getDataGenerator()->create_course();
        $section = $this->create_section($course->id);
        $item = $this->factory->item()->repository()->insert_section(
            $section,
            $userid,
            null,
            entity::STATUS_AWAITING_BACKUP
        );
        $backup = $this->factory->backup()->handler()->backup_section($section, $item);
        $backupid = $backup['controller']->get_backupid();
        $backup['controller']->destroy();
        $logfile = $CFG->backuptempdir . '/' . $backupid . '.log';
        if (file_exists($logfile)) {
            unlink($logfile);
        }
        mkdir($logfile);
        $erasure = new \block_sharing_cart\app\restore\erasure();
        $contextid = \context_user::instance($userid)->id;
        try {
            try {
                $erasure->delete($userid, $contextid);
                self::fail('Cleanup must fail when the backup log cannot be removed.');
            } catch (\moodle_exception $exception) {
                self::assertSame('error', $exception->errorcode);
            }
            self::assertTrue($DB->record_exists('task_adhoc', ['id' => $backup['task']->get_id()]));
            self::assertTrue($DB->record_exists('backup_controllers', ['backupid' => $backupid]));
            self::assertTrue(\async_helper::is_async_pending($course->id, \backup::TYPE_1COURSE, \backup::OPERATION_BACKUP));
        } finally {
            rmdir($logfile);
        }

        $erasure->delete($userid, $contextid);
        self::assertFalse($DB->record_exists('task_adhoc', ['id' => $backup['task']->get_id()]));
        self::assertFalse($DB->record_exists('backup_controllers', ['backupid' => $backupid]));
        self::assertFalse(\async_helper::is_async_pending($course->id, \backup::TYPE_1COURSE, \backup::OPERATION_BACKUP));
    }

    /**
     * An interrupted worker can leave an executing controller after its task becomes available again.
     */
    public function test_erasure_cancels_interrupted_executing_backup_controller(): void {
        global $DB, $USER;

        self::setAdminUser();
        set_config('enableasyncbackup', 1);
        $course = self::getDataGenerator()->create_course();
        $section = $this->create_section($course->id);
        $item = $this->factory->item()->repository()->insert_section(
            $section,
            (int)$USER->id,
            null,
            entity::STATUS_AWAITING_BACKUP
        );
        $backup = $this->factory->backup()->handler()->backup_section($section, $item);
        $backupid = $backup['controller']->get_backupid();
        $backup['controller']->destroy();
        $DB->set_field('backup_controllers', 'status', \backup::STATUS_EXECUTING, ['backupid' => $backupid]);
        self::assertTrue(\async_helper::is_async_pending($course->id, \backup::TYPE_1COURSE, \backup::OPERATION_BACKUP));

        (new \block_sharing_cart\app\restore\erasure())->delete((int)$USER->id, \context_user::instance($USER->id)->id);

        self::assertFalse($DB->record_exists('task_adhoc', ['id' => $backup['task']->get_id()]));
        self::assertFalse($DB->record_exists('backup_controllers', ['backupid' => $backupid]));
        self::assertFalse(\async_helper::is_async_pending($course->id, \backup::TYPE_1COURSE, \backup::OPERATION_BACKUP));
    }

    /**
     * A failure reading optional titles must not prevent a completed archive from becoming ready.
     */
    public function test_title_extraction_failure_still_publishes_backup(): void {
        global $USER;
        self::setAdminUser();
        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $section = $this->create_section($course->id, ['name' => 'Section with a title']);
        $generator->create_module('page', ['course' => $course->id, 'section' => $section->section]);
        $repository = $this->factory->item()->repository();
        $item = $repository->insert_section($section, $USER->id, null, entity::STATUS_AWAITING_BACKUP);
        $backup = $this->factory->backup()->handler()->backup_section(
            $section,
            $item,
            ['users' => false, 'anonymize' => false]
        );

        $task = new backup_publication_test_task($backup['controller'], true);
        $task->set_custom_data($backup['task']->get_custom_data());
        $task->set_userid((int)$USER->id);
        $this->expectOutputRegex('/Could not read Sharing Cart section titles: Simulated section title extraction failure/');
        $task->execute();

        self::assertTrue($task->titleextractionattempted);
        self::assertNull($task->sectionnames);
        $readyitem = $repository->get_by_id($item->get_id());
        self::assertSame(entity::STATUS_BACKEDUP, $readyitem->get_status());
        $file = $repository->get_stored_file_by_item($readyitem);
        self::assertNotNull($file);
        self::assertFalse(get_file_storage()->get_file_by_id($task->stagingfileid));
        self::assertNull($this->factory->backup()->handler()->get_section_custom_name($file, (int)$section->id));
        self::assertCount(1, $repository->get_by_parent_item_id($item->get_id()));
    }

    /**
     * Failure to prepare required metadata removes the core staging archive and fails the cart item.
     */
    public function test_metadata_preparation_failure_discards_staging_archive(): void {
        global $USER;
        self::setAdminUser();
        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $section = $this->create_section($course->id, ['name' => 'Metadata failure']);
        $generator->create_module('page', ['course' => $course->id, 'section' => $section->section]);
        $repository = $this->factory->item()->repository();
        $item = $repository->insert_section($section, $USER->id, null, entity::STATUS_AWAITING_BACKUP);
        $backup = $this->factory->backup()->handler()->backup_section(
            $section,
            $item,
            ['users' => false, 'anonymize' => false]
        );

        $task = new backup_publication_test_task($backup['controller'], false, true);
        $task->set_custom_data($backup['task']->get_custom_data());
        $task->set_userid((int)$USER->id);
        try {
            $task->execute();
        } finally {
            $backup['controller']->destroy();
        }

        self::assertGreaterThan(0, $task->stagingfileid);
        self::assertFalse(get_file_storage()->get_file_by_id($task->stagingfileid));
        $faileditem = $repository->get_by_id($item->get_id());
        self::assertSame(entity::STATUS_BACKUP_FAILED, $faileditem->get_status());
        self::assertNull($repository->get_stored_file_by_item($faileditem));
    }

    /**
     * A child insertion failure rolls back the partial tree and removes the unpublished cart archive.
     */
    public function test_child_insertion_failure_rolls_back_backup_publication(): void {
        global $DB, $USER;
        // The task handles its own rollback; a test transaction would defer it until test teardown.
        $this->preventResetByRollback();
        self::assertFalse($DB->is_transaction_started());
        self::setAdminUser();
        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $section = $this->create_section($course->id, ['name' => 'Partial publication']);
        $page = $generator->create_module('page', ['course' => $course->id, 'section' => $section->section]);
        $repository = $this->factory->item()->repository();
        $item = $repository->insert_section($section, $USER->id, null, entity::STATUS_AWAITING_BACKUP);
        $backup = $this->factory->backup()->handler()->backup_section(
            $section,
            $item,
            ['users' => false, 'anonymize' => false]
        );

        $task = new class ($backup['controller'], false) extends backup_publication_test_task {
            /** @var bool Whether a real activity precedes the invalid one in the prepared metadata. */
            public bool $hasfirstactivity = false;

            /**
             * Add an activity that no longer exists after the valid activity from the real archive.
             *
             * @param \stored_file $file
             * @param entity $item
             * @param array $sectiontree
             * @return array
             */
            protected function prepare_backup_item_data(\stored_file $file, entity $item, array $sectiontree): array {
                $data = parent::prepare_backup_item_data($file, $item, $sectiontree);
                $section = $data['sections'][$item->get_old_instance_id()];
                $this->hasfirstactivity = !empty($section->activities);
                $section->activities[] = (object)['moduleid' => 2147483647, 'modulename' => 'page'];
                return $data;
            }
        };
        $task->set_custom_data($backup['task']->get_custom_data());
        $task->set_userid((int)$USER->id);
        try {
            $task->execute();
        } finally {
            $backup['controller']->destroy();
        }

        self::assertTrue($task->hasfirstactivity);
        self::assertTrue($DB->record_exists('course_modules', ['id' => $page->cmid]));
        self::assertFalse(get_file_storage()->get_file_by_id($task->stagingfileid));
        $faileditem = $repository->get_by_id($item->get_id());
        self::assertSame(entity::STATUS_BACKUP_FAILED, $faileditem->get_status());
        self::assertNull($faileditem->get_file_id());
        self::assertCount(0, $repository->get_by_parent_item_id($item->get_id()));
        self::assertEmpty(get_file_storage()->get_area_files(
            \context_user::instance((int)$USER->id)->id,
            'block_sharing_cart',
            'backup',
            $item->get_id(),
            includedirs: false
        ));
    }

    /**
     * Contention at finalization removes the temporary archive and leaves no ready cart item.
     */
    public function test_finalization_lock_timeout_discards_staging_archive(): void {
        global $CFG, $USER;
        self::setAdminUser();
        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $section = $this->create_section($course->id, ['name' => 'Locked backup']);
        $generator->create_module('page', ['course' => $course->id, 'section' => $section->section]);
        $repository = $this->factory->item()->repository();
        $item = $repository->insert_section($section, $USER->id, null, entity::STATUS_AWAITING_BACKUP);
        $backup = $this->factory->backup()->handler()->backup_section(
            $section,
            $item,
            ['users' => false, 'anonymize' => false]
        );

        $lockfactory = new \core\lock\file_lock_factory('block_sharing_cart_backup_finalization');
        $lock = $lockfactory->get_lock('user_' . $USER->id, 0);
        self::assertInstanceOf(\core\lock\lock::class, $lock);
        $oldlockfactory = $CFG->lock_factory ?? null;
        $CFG->lock_factory = backup_contention_lock_factory::class;
        try {
            $task = new backup_publication_test_task($backup['controller'], false);
            $task->set_custom_data($backup['task']->get_custom_data());
            $task->set_userid((int)$USER->id);
            $task->execute();
        } finally {
            $lock->release();
            $backup['controller']->destroy();
            if ($oldlockfactory === null) {
                unset($CFG->lock_factory);
            } else {
                $CFG->lock_factory = $oldlockfactory;
            }
        }

        self::assertGreaterThan(0, $task->stagingfileid);
        self::assertFalse(get_file_storage()->get_file_by_id($task->stagingfileid));
        $faileditem = $repository->get_by_id($item->get_id());
        self::assertSame(entity::STATUS_BACKUP_FAILED, $faileditem->get_status());
        self::assertNull($repository->get_stored_file_by_item($faileditem));
    }

    /**
     * test_backup_quiz_activity_expected_questionbank_setting_value_returns_true
     *
     * @return void
     */
    public function test_backup_quiz_activity_expected_questionbank_setting_value_returns_true(): void {
        global $USER;
        self::setAdminUser();

        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $section = $this->create_section($course->id, [
            'name' => 'Test Section 1',
        ]);
        $activity = $generator->create_module(
            // Using quiz to ensure questionbank setting is present.
            'quiz',
            [
                'course' => $course->id,
                'section' => $section->section,
                'name' => 'Test Quiz 1',
            ]
        );

        // Enroll the user as an editing teacher in the course.
        $generator->enrol_user($USER->id, $course->id, 'editingteacher');

        $item = $this->factory->item()->repository()->insert_activity(
            $activity->cmid,
            $USER->id,
            null,
            entity::STATUS_AWAITING_BACKUP
        );

        $handler = $this->factory->backup()->handler();
        $task = $this->create_task($handler->backup_course_module(
            $activity->cmid,
            $item,
            [
                'users' => false,
                'anonymize' => false,
            ]
        ));

        $controller = $task->get_backup_controller();
        self::assertNotEmpty($controller);

        $plan = $controller->get_plan();
        if (!$plan->setting_exists('questionbank')) {
            self::markTestSkipped(
                "Skip the test because the 'questionbank' setting does not exist in the backup plan."
            );
        }

        $task->call('before_backup_started_hook', $controller);

        $setting = $plan->get_setting('questionbank');
        self::assertTrue(
            (bool)$setting->get_value(),
            'Expected questionbank setting to be true when quiz is present in the course module backup'
        );
    }

    /**
     * test_backup_label_activity_expected_questionbank_setting_value_returns_false
     *
     * @return void
     */
    public function test_backup_label_activity_expected_questionbank_setting_value_returns_false(): void {
        global $USER;
        self::setAdminUser();

        $generator = self::getDataGenerator();
        $course = $generator->create_course();
        $section = $this->create_section($course->id, [
            'name' => 'Test Section 1',
        ]);
        $activity = $generator->create_module(
            'label', // Using label so questionbank setting is absent.
            [
                'course' => $course->id,
                'section' => $section->section,
                'name' => 'Test Label 1',
            ]
        );

        // Enroll the user as an editing teacher in the course.
        $generator->enrol_user($USER->id, $course->id, 'editingteacher');

        $item = $this->factory->item()->repository()->insert_activity(
            $activity->cmid,
            $USER->id,
            null,
            entity::STATUS_AWAITING_BACKUP
        );

        $handler = $this->factory->backup()->handler();
        $task = $this->create_task($handler->backup_course_module(
            $activity->cmid,
            $item,
            [
                'users' => false,
                'anonymize' => false,
            ]
        ));

        $controller = $task->get_backup_controller();
        self::assertNotEmpty($controller);

        $plan = $controller->get_plan();
        if (!$plan->setting_exists('questionbank')) {
            self::markTestSkipped(
                "Skip the test because the 'questionbank' setting does not exist in the backup plan."
            );
        }

        $task->call('before_backup_started_hook', $controller);

        $setting = $plan->get_setting('questionbank');
        self::assertFalse(
            (bool)$setting->get_value(),
            'Expected questionbank setting to be false when no quiz is present in the course module backup'
        );
    }
}
