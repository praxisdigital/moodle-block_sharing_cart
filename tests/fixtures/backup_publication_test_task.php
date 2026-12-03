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
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalNotNeeded -- Keep a guard on test fixtures.
defined('MOODLE_INTERNAL') || die();
// @codeCoverageIgnoreEnd

/**
 * Test task using a real controller, with injectable metadata preparation failures.
 *
 * @package block_sharing_cart
 * @copyright moxis
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_publication_test_task extends asynchronous_backup_task {
    /** @var int Temporary archive file ID. */
    public int $stagingfileid = 0;
    /** @var bool Whether the failing extractor was called. */
    public bool $titleextractionattempted = false;
    /** @var array|null Prepared optional titles. */
    public ?array $sectionnames = null;
    /** @var \backup_controller Controller for the real backup. */
    private \backup_controller $testcontroller;
    /** @var bool Whether extraction should throw. */
    private bool $failtitles;
    /** @var bool Whether required metadata preparation should throw. */
    private bool $failmetadata;

    /**
     * Set up the task with the test controller and extraction behavior.
     *
     * @param \backup_controller $testcontroller Controller for the real backup.
     * @param bool $failtitles Whether extraction should throw.
     * @param bool $failmetadata Whether required metadata preparation should throw.
     */
    public function __construct(\backup_controller $testcontroller, bool $failtitles, bool $failmetadata = false) {
        $this->testcontroller = $testcontroller;
        $this->failtitles = $failtitles;
        $this->failmetadata = $failmetadata;
        $this->output = false;
    }

    /**
     * Return the real test controller.
     *
     * @return \backup_controller|null
     */
    public function get_backup_controller(): ?\backup_controller {
        return $this->testcontroller;
    }

    /**
     * Prepare backup metadata, optionally injecting an error.
     *
     * @param \stored_file $file
     * @param entity $item
     * @param array $sectiontree
     * @return array
     */
    protected function prepare_backup_item_data(\stored_file $file, entity $item, array $sectiontree): array {
        $this->stagingfileid = (int)$file->get_id();
        if ($this->failmetadata) {
            throw new \RuntimeException('Simulated required metadata failure');
        }
        if ($this->failtitles) {
            $task = $this;
            $handler = new class ($this->factory(), $task) extends \block_sharing_cart\app\backup\handler {
                /** @var backup_publication_test_task Task recording the attempted extraction. */
                private backup_publication_test_task $task;

                /**
                 * Set up the handler with the task that records extraction attempts.
                 *
                 * @param factory $factory
                 * @param backup_publication_test_task $task
                 */
                public function __construct(factory $factory, backup_publication_test_task $task) {
                    parent::__construct($factory);
                    $this->task = $task;
                }

                /**
                 * Simulate an error while extracting section titles.
                 *
                 * @param \stored_file $file
                 * @param array $sectionids
                 * @return array
                 */
                public function get_section_custom_names(\stored_file $file, array $sectionids): array {
                    $this->task->titleextractionattempted = true;
                    throw new \Error('Simulated section title extraction failure');
                }
            };
            $data = $handler->prepare_backup_item_data($file, $sectiontree, $item->is_section());
        } else {
            $data = parent::prepare_backup_item_data($file, $item, $sectiontree);
        }
        $this->sectionnames = $data['section_names'];
        return $data;
    }
}
