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

// @codeCoverageIgnoreStart
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalNotNeeded -- Keep a guard on test classes.
defined('MOODLE_INTERNAL') || die();
// @codeCoverageIgnoreEnd

/**
 * Verify that existing privacy retries retain their deletion barrier through upgrade.
 *
 * @package block_sharing_cart
 * @copyright moxis
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\block_sharing_cart\app\restore\erasure::class)]
final class erasure_upgrade_test extends \advanced_testcase {
    /**
     * An existing installation without the table gains the table and owner index during upgrade.
     */
    public function test_upgrade_creates_erasure_table(): void {
        global $CFG, $DB;

        $this->preventResetByRollback();
        $this->resetAfterTest();
        self::setAdminUser();
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/blocks/sharing_cart/db/upgrade.php');
        $xml = new \xmldb_file($CFG->dirroot . '/blocks/sharing_cart/db/install.xml');
        self::assertTrue($xml->loadXMLStructure());
        $table = $xml->getStructure()->getTable('block_sharing_cart_erasure');
        self::assertNotNull($table);
        $dbman = $DB->get_manager();
        $dbman->drop_table($table);
        try {
            self::assertFalse($dbman->table_exists($table));
            set_config('version', 2026111099, 'block_sharing_cart');
            self::assertTrue(xmldb_block_sharing_cart_upgrade(2026111099));
            self::assertTrue($dbman->table_exists($table));
            $index = new \xmldb_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
            self::assertTrue($dbman->index_exists($table, $index));
        } finally {
            // Keep the isolated PHPUnit database usable even if an assertion fails midway.
            if (!$dbman->table_exists($table)) {
                $dbman->create_table($table);
            }
        }
    }

    /**
     * A 5.3 release 1 database can have passed the original guard before the table migration was available.
     */
    public function test_release_1_upgrade_repairs_missing_erasure_table_and_pending_retry(): void {
        global $CFG, $DB;

        $this->preventResetByRollback();
        $this->resetAfterTest();
        self::setAdminUser();
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/blocks/sharing_cart/db/upgrade.php');
        $xml = new \xmldb_file($CFG->dirroot . '/blocks/sharing_cart/db/install.xml');
        self::assertTrue($xml->loadXMLStructure());
        $table = $xml->getStructure()->getTable('block_sharing_cart_erasure');
        self::assertNotNull($table);
        $dbman = $DB->get_manager();
        $dbman->drop_table($table);

        $user = self::getDataGenerator()->create_user();
        $context = \core\context\user::instance($user->id);
        $task = new \block_sharing_cart\task\privacy_erasure_task();
        $task->set_userid((int)$user->id);
        $task->set_custom_data([
            'userid' => (int)$user->id,
            'contextid' => (int)$context->id,
        ]);
        $taskid = (int)\core\task\manager::queue_adhoc_task($task);

        try {
            self::assertFalse($dbman->table_exists($table));
            set_config('version', 2026121100, 'block_sharing_cart');
            self::assertTrue(xmldb_block_sharing_cart_upgrade(2026121100));
            self::assertTrue($dbman->table_exists($table));
            $index = new \xmldb_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
            self::assertTrue($dbman->index_exists($table, $index));
            self::assertNull($DB->get_field('task_adhoc', 'userid', ['id' => $taskid]));

            $customdata = json_decode($DB->get_field('task_adhoc', 'customdata', ['id' => $taskid], MUST_EXIST));
            self::assertNotEmpty($customdata->intentid);
            self::assertTrue($DB->record_exists('block_sharing_cart_erasure', [
                'id' => (int)$customdata->intentid,
                'userid' => (int)$user->id,
                'contextid' => (int)$context->id,
            ]));
        } finally {
            // Keep the isolated PHPUnit database usable even if an assertion fails midway.
            if (!$dbman->table_exists($table)) {
                $dbman->create_table($table);
            }
        }
    }

    /**
     * Previously queued retry tasks gain separate indexed intents and remain executable.
     */
    public function test_upgrade_migrates_existing_retry_tasks(): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        self::setAdminUser();
        $user = self::getDataGenerator()->create_user();
        $context = \core\context\user::instance($user->id);
        $ids = [];
        for ($i = 0; $i < 2; $i++) {
            $task = new \block_sharing_cart\task\privacy_erasure_task();
            $task->set_userid((int)$user->id);
            $task->set_custom_data(['userid' => (int)$user->id, 'contextid' => (int)$context->id]);
            $ids[] = (int)\core\task\manager::queue_adhoc_task($task);
        }
        set_config('version', 2026111099, 'block_sharing_cart');
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/blocks/sharing_cart/db/upgrade.php');
        self::assertTrue(xmldb_block_sharing_cart_upgrade(2026111099));
        self::assertSame(2, $DB->count_records('block_sharing_cart_erasure', ['userid' => $user->id]));
        $intentids = [];
        foreach ($ids as $id) {
            $data = json_decode($DB->get_field('task_adhoc', 'customdata', ['id' => $id], MUST_EXIST));
            self::assertNull($DB->get_field('task_adhoc', 'userid', ['id' => $id]));
            self::assertTrue($DB->record_exists('block_sharing_cart_erasure', [
                'id' => $data->intentid, 'userid' => $user->id, 'contextid' => $context->id,
            ]));
            $intentids[] = (int)$data->intentid;
        }
        self::assertCount(2, array_unique($intentids));
        $this->runAdhocTasks(\block_sharing_cart\task\privacy_erasure_task::class);
        self::assertFalse((new \block_sharing_cart\app\restore\erasure())->is_pending((int)$user->id));
    }

    /**
     * A stale retry whose intent was already deleted does not block the migration.
     */
    public function test_upgrade_ignores_stale_retry_with_missing_intent(): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        self::setAdminUser();
        $user = self::getDataGenerator()->create_user();
        $context = \core\context\user::instance($user->id);
        $intentid = (int)$DB->insert_record('block_sharing_cart_erasure', (object)[
            'userid' => (int)$user->id,
            'contextid' => (int)$context->id,
        ]);
        $DB->delete_records('block_sharing_cart_erasure', ['id' => $intentid]);

        $task = new \block_sharing_cart\task\privacy_erasure_task();
        $task->set_custom_data([
            'userid' => (int)$user->id,
            'contextid' => (int)$context->id,
            'intentid' => $intentid,
        ]);
        $taskid = (int)\core\task\manager::queue_adhoc_task($task);

        set_config('version', 2026111099, 'block_sharing_cart');
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/blocks/sharing_cart/db/upgrade.php');

        self::assertTrue(xmldb_block_sharing_cart_upgrade(2026111099));
        self::assertTrue($DB->record_exists('task_adhoc', ['id' => $taskid]));
        self::assertFalse($DB->record_exists('block_sharing_cart_erasure', ['id' => $intentid]));
    }
}
