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

use async_helper;
use block_sharing_cart\app\factory as basefactory;
use block_sharing_cart\app\restore\outcome_repository;
use block_sharing_cart\app\restore\section_plan;
use block_sharing_cart\app\restore\selection;
use block_sharing_cart\hook\restore\after_sections_restored;
use block_sharing_cart\hook\restore\before_sections_restored;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * asynchronous_restore_task task.
 *
 * @package   block_sharing_cart
 * @copyright moxis
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class asynchronous_restore_task extends \core\task\adhoc_task
{
    /** @var int|null Section created by this task for a section dropped between two sections. */
    private ?int $createdsectionid = null;

    /** @var section_plan|null Where the restored sections go; null when the restore has no target section. */
    private ?section_plan $sectionplan = null;

    /** @var int Section with a prepared replacement snapshot; 0 when none. */
    private int $replacedsectionid = 0;

    /** @var bool Whether the destination details may have been cleared. */
    private bool $sectionblankingstarted = false;

    /**
     * Factory used by the task; overridable in tests.
     *
     * @return basefactory
     */
    protected function factory(): basefactory {
        return basefactory::make();
    }

    /**
     * Should always resemble
     * @see \core\task\asynchronous_restore_task::execute
     * with the addition of calling
     * @see self::before_restore_finished_hook
     * and
     * @see self::after_restore_finished_hook
     *
     * Controller and backup tempdir are created here (worker), not at queue time,
     * so multi-frontend sites do not depend on a shared backuptempdir.
     */
    public function execute(): void {
        $factory = $this->factory();
        $customdata = $this->get_custom_data();
        $courseid = (int)($customdata->courseid ?? 0);
        $userid = (int)$this->get_userid();

        if (empty($customdata->item) || $courseid <= 0 || $userid <= 0) {
            mtrace('Sharing cart restore task missing item, course_id, or userid; ending restore execution.');
            return;
        }

        $restorehandler = $factory->restore()->handler();
        // A waiting restore must not occupy a cron runner while another restore owns this user's lock.
        $lock = $restorehandler->acquire_user_lifecycle_lock($userid, 0);
        if (!$lock) {
            $this->defer_for_contention();
            return;
        }

        try {
            // Privacy erasure may have removed a queued row after Moodle loaded this task object.
            if (
                (new \block_sharing_cart\app\restore\erasure())->is_pending($userid) ||
                !$restorehandler->is_pending_restore((int)$this->get_id(), $userid)
            ) {
                mtrace('Sharing cart restore task was cancelled before execution.');
                return;
            }

            // Planning and core restore both allocate section numbers shared by the entire course.
            $courselock = $restorehandler->acquire_course_restore_lock($courseid);
            if (!$courselock) {
                $this->defer_for_contention();
                return;
            }
            try {
                $settings = $customdata->backup_settings ?? (object)[];
                $sectionid = (int)($settings->move_to_section_id ?? 0);
                $replacementlock = null;
                // Even a non-replacement restore can write into a destination while its details are temporarily blank.
                if ($sectionid > 0 && empty($settings->insert_after_section_id)) {
                    $replacementlock = $restorehandler->acquire_section_replacement_lock($sectionid);
                    if (!$replacementlock) {
                        $this->defer_for_contention();
                        return;
                    }
                }
                try {
                    $this->execute_with_lifecycle_lock($factory, $customdata, $courseid, $userid);
                } finally {
                    $replacementlock?->release();
                }
            } finally {
                $courselock->release();
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Release the cron runner without counting lock contention as a failed restore.
     *
     * @return void
     */
    private function defer_for_contention(): void {
        $this->set_attempts_available($this->get_attempts_available() + 1);
        if (method_exists($this, 'set_soft_retry_delay')) {
            $this->set_soft_retry_delay(60);
            return;
        }
        $this->set_fail_delay(0);
        throw new \moodle_exception('locktimeout');
    }

    /**
     * Run the restore while holding the user's lifecycle lock.
     *
     * @param basefactory $factory Plugin factory.
     * @param object $customdata Restore task data.
     * @param int $courseid Destination course ID.
     * @param int $userid Restore task owner.
     * @return void
     */
    private function execute_with_lifecycle_lock(
        basefactory $factory,
        object $customdata,
        int $courseid,
        int $userid
    ): void {
        $db = $factory->moodle()->db();
        $restorehandler = $factory->restore()->handler();
        $started = time();
        $rc = null;
        $succeeded = false;
        $copystate = outcome_repository::COPY_NOT_STARTED;
        try {
            $item = $factory->item()->entity((object)$customdata->item);
            $backupfile = $factory->item()->repository()->get_stored_file_by_item($item);
            if (!$backupfile) {
                mtrace('Sharing cart backup file not found for item (id: ' . $item->get_id() . ').');
                return;
            }
            $selection = $factory->restore()->selection();
            if ($selection->needs_archive_module_id($item)) {
                $selection->require_own_archive($item, $backupfile);
            }

            mtrace(implode(' | ', [
                'hostname=' . (gethostname() ?: 'unknown-host'),
                'itemid=' . $item->get_id(),
                'fileid=' . $backupfile->get_id(),
                'courseid=' . $courseid,
                'userid=' . $userid,
            ]));

            $rc = $factory->restore()->restore_controller($backupfile, $courseid, $userid);
            $restoreid = $rc->get_restoreid();
            mtrace('Processing asynchronous restore for id: ' . $restoreid);

            $restorerecord = $db->get_record(
                'backup_controllers',
                ['backupid' => $restoreid],
                'id, controller',
                MUST_EXIST
            );

            if (!$rc->execute_precheck(true)) {
                $results = $rc->get_precheck_results();
                if (!empty($results['errors'])) {
                    throw new \Exception("Errors found during restore precheck:\n" . implode("\n", $results['errors']));
                }
            }

            $rc->set_progress(new \core\progress\db_updater($restorerecord->id, 'backup_controllers', 'progress'));

            // Do some preflight checks on the restore.
            $status = $rc->get_status();
            $execution = $rc->get_execution();

            // Check that the restore is in the correct status and.
            // That is set for asynchronous execution.
            if ($status == \backup::STATUS_AWAITING && $execution == \backup::EXECUTION_DELAYED) {
                $this->before_restore_finished_hook($rc, $backupfile);

                // Erasure can cancel the queue row while the preflight hook is preparing the destination.
                if (
                    (new \block_sharing_cart\app\restore\erasure())->is_pending($userid) ||
                    !$restorehandler->is_pending_restore((int)$this->get_id(), $userid)
                ) {
                    mtrace('Sharing cart restore task was cancelled during preflight.');
                    $this->cleanup_cancelled_preflight($rc, $courseid);
                    return;
                }

                // Core can persist content even if the plan or a later format hook throws.
                $copystate = outcome_repository::COPY_UNCERTAIN;
                $rc->execute_plan();
                if ($rc->get_status() === \backup::STATUS_FINISHED_OK) {
                    $copystate = outcome_repository::COPY_COMPLETED;
                }

                $this->after_restore_finished_hook($rc);

                $this->discard_replaced_section_details($rc);

                // Send message to user if enabled.
                $messageenabled = (bool)get_config('backup', 'backup_async_message_users');
                if ($messageenabled && $rc->get_status() == \backup::STATUS_FINISHED_OK) {
                    $asynchelper = new async_helper('restore', $restoreid);
                    $asynchelper->send_message();
                }
            } else {
                // If status isn't 700, it means the process has failed.
                // Retrying isn't going to fix it, so marked operation as failed.
                $rc->set_status(\backup::STATUS_FINISHED_ERR);
                mtrace('Bad backup controller status, is: ' . $status . ' should be 700, marking job as failed.');
            }

            $finished = time();
            $duration = $finished - $started;
            mtrace('Restore completed in: ' . $duration . ' seconds');

            $this->trigger_restored_event(
                $rc,
                $started,
                $finished
            );
            $succeeded = $rc->get_status() === \backup::STATUS_FINISHED_OK;
        } catch (\Throwable $e) {
            // Core marks the plan complete before notifying course_restored observers.
            $abortedbeforecopy = $e instanceof \restore_controller_exception
                && $e->errorcode === 'restore_not_executable_course_to_be_deleted';
            if ($abortedbeforecopy) {
                // Moodle 5.3 marks the controller finished before aborting on a destination course deletion.
                $copystate = outcome_repository::COPY_NOT_STARTED;
            } else if ($rc?->get_status() === \backup::STATUS_FINISHED_OK) {
                $copystate = outcome_repository::COPY_COMPLETED;
            }
            if ($copystate !== outcome_repository::COPY_COMPLETED) {
                $this->delete_created_section_if_empty($courseid);
            }
            if ($rc !== null) {
                if ($copystate !== outcome_repository::COPY_COMPLETED && $this->sectionblankingstarted) {
                    $this->rollback_replaced_section_details($rc);
                } else {
                    $this->discard_replaced_section_details($rc);
                }
                if ($copystate !== outcome_repository::COPY_COMPLETED) {
                    $this->mark_controller_failed($rc, $copystate);
                }
            }

            // Retrying isn't going to fix this, so add a no-retry flag to customdata.
            // We can cancel the task in the task manager.
            $customdata->noretry = true;
            $this->set_custom_data($customdata);

            mtrace('Exception thrown during restore execution, marking job as failed.');
            mtrace($e->getMessage());
        } finally {
            try {
                $rc?->destroy();
            } finally {
                $this->record_outcome($userid, $courseid, $succeeded, $copystate);
            }
        }
    }

    /**
     * Undo preflight-only changes when privacy erasure cancels a restore before execute_plan().
     *
     * @param \restore_controller $controller Prepared restore controller.
     * @param int $courseid Destination course ID.
     * @return void
     */
    private function cleanup_cancelled_preflight(\restore_controller $controller, int $courseid): void {
        $this->delete_created_section_if_empty($courseid);
        if ($this->sectionblankingstarted) {
            $this->rollback_replaced_section_details($controller);
        } else {
            $this->discard_replaced_section_details($controller);
        }
        $this->mark_controller_failed($controller, outcome_repository::COPY_NOT_STARTED);
    }

    /**
     * Mark the Moodle restore failed without letting bookkeeping hide the original error.
     *
     * @param \restore_controller $controller Live controller
     * @param string $copystate How far Moodle got in copying the content
     */
    private function mark_controller_failed(\restore_controller $controller, string $copystate): void {
        try {
            if ($copystate === outcome_repository::COPY_UNCERTAIN) {
                // Do not serialise a partially executed plan, which can retain live XML parser state.
                $savedcontroller = \restore_controller::load_controller($controller->get_restoreid());
                try {
                    $savedcontroller->set_status(\backup::STATUS_FINISHED_ERR);
                } finally {
                    $savedcontroller->destroy();
                }
            } else {
                $controller->set_status(\backup::STATUS_FINISHED_ERR);
            }
        } catch (\Throwable $error) {
            mtrace('Could not mark the Moodle restore controller as failed: ' . $error->getMessage());
        }
    }

    /**
     * Publish the result without retrying a completed restore if notification storage is unavailable.
     *
     * @param int $userid Task owner
     * @param int $courseid Destination course
     * @param bool $succeeded Whether the restore completed
     * @param string $copystate How far Moodle got in copying the content
     */
    private function record_outcome(int $userid, int $courseid, bool $succeeded, string $copystate): void {
        $taskid = (int)$this->get_id();
        if ($taskid <= 0) {
            return;
        }
        try {
            $data = $this->get_custom_data();
            $name = (string)($data->item->name ?? '');
            $name = \core_text::substr(clean_param($name, PARAM_TEXT), 0, 100);
            $restore = $this->factory()->restore();
            $destination = $restore::refresh_destination($data->backup_settings ?? null, $data->item->type ?? '');
            if ($copystate === outcome_repository::COPY_COMPLETED && $this->createdsectionid !== null) {
                $destination['to_section_id'] = $this->createdsectionid;
            }
            if (
                !$restore->outcomes()->save_if_pending_restore(
                    $userid,
                    $courseid,
                    $taskid,
                    $succeeded,
                    $name,
                    $destination,
                    $copystate
                )
            ) {
                mtrace(
                    'Sharing Cart restore outcome was not recorded for task ' . $taskid .
                        ' (task was cancelled or unavailable).'
                );
            }
        } catch (\Exception $e) {
            mtrace('Could not record Sharing Cart restore outcome for task ' . $taskid . ': ' . $e->getMessage());
        }
    }

    /**
     * retry_until_success
     *
     * @return bool
     */
    public function retry_until_success(): bool {
        return false;
    }

    /**
     * Runs before execute_plan(): decides which sections are restored and where, and lets the course format prepare.
     *
     * @param \restore_controller $restorecontroller
     * @param \stored_file $backupfile Archive opened by the worker
     * @return void
     */
    private function before_restore_finished_hook(\restore_controller $restorecontroller, \stored_file $backupfile): void {
        try {
            mtrace('Executing before_restore_finished_hook...');

            $customdata = $this->get_custom_data();
            $backupsettings = $customdata->backup_settings ?? (object)[];
            $item = $this->factory()->item()->repository()->get_by_id((int)($customdata->item->id ?? 0));
            if (!$item) {
                throw new \moodle_exception('invalidrecord', 'error');
            }
            // Repeat queue-time validation before creating sections or changing the destination.
            $selection = $this->factory()->restore()->selection();
            if ($selection->needs_archive_module_id($item)) {
                $selection->require_own_archive($item, $backupfile);
            }
            $normalized = $selection->normalize((array)$backupsettings);
            $coursemodulestoinclude = $selection->module_ids($item, $normalized, $restorecontroller->get_info());
            $insertaftersectionid = (int)($backupsettings->insert_after_section_id ?? 0);
            if ($insertaftersectionid) {
                $movetosectionid = $this->create_section_after($restorecontroller->get_courseid(), $insertaftersectionid);
                $backupsettings->move_to_section_id = $movetosectionid;
                $backupsettings->move_to_course_id = (int)$restorecontroller->get_courseid();
                $customdata->backup_settings = $backupsettings;
                $this->set_custom_data($customdata);
            }

            $moduleselectionexplicit = !empty($backupsettings->module_selection_explicit);
            $planner = $this->factory()->restore()->section_planner();
            $activityuserinfo = $planner->activity_userinfo_settings($restorecontroller);
            $movetosectionid = (int)($backupsettings->move_to_section_id ?? 0);
            $insertasnewsection = !empty($backupsettings->insert_as_new_section);
            if ($movetosectionid > 0 || $insertasnewsection) {
                $this->sectionplan = $planner->plan(
                    $restorecontroller,
                    $item,
                    $movetosectionid,
                    $insertasnewsection,
                    $normalized['sections_to_include'],
                    // Keep legacy section-list intent: default descendants must not become explicit flatten requests.
                    $item->is_section()
                        ? $normalized['course_modules_to_include']
                        : $coursemodulestoinclude,
                    $moduleselectionexplicit
                );
                if ($item->is_subsection()) {
                    // The owner module is implicit in a subsection copy and must never be disabled first.
                    $coursemodulestoinclude = $this->sectionplan->coursemodulestoinclude;
                }
            }
            $this->only_include_specified_course_modules($restorecontroller, $coursemodulestoinclude);

            if ($this->sectionplan !== null) {
                $replacesectiondetails = !empty($backupsettings->replace_section_details)
                    && $this->sectionplan->merges_into_target();

                $beforessectionsrestored = new before_sections_restored(
                    restoreid: $restorecontroller->get_restoreid(),
                    courseid: (int)$restorecontroller->get_courseid(),
                    targetsectionid: $this->sectionplan->targetsectionid,
                    plannedsections: array_values($this->sectionplan->sections),
                    replacesectiondetails: $replacesectiondetails,
                    rootoldsectionid: $this->sectionplan->rootoldsectionid,
                );
                \core\di::get(\core\hook\manager::class)->dispatch($beforessectionsrestored);

                if (!$beforessectionsrestored->managessectionhierarchy) {
                    $planner->omit_empty_sections(
                        $restorecontroller,
                        $this->sectionplan,
                        $this->createdsectionid !== null
                    );
                }

                $planner->apply($restorecontroller, $this->sectionplan, $activityuserinfo);

                if ($replacesectiondetails) {
                    $this->snapshot_and_blank_section_details($restorecontroller);
                }
            }

            $hasatleastonecoursemoduleincluded = false;
            foreach ($restorecontroller->get_plan()->get_tasks() as $task) {
                if (($task instanceof \restore_activity_task) && $task->get_setting('included')->get_value()) {
                    $hasatleastonecoursemoduleincluded = true;
                    break;
                }
            }

            if (!$hasatleastonecoursemoduleincluded && !($this->sectionplan?->has_sections() ?? false)) {
                throw new \Exception('No course modules were included in the restore.');
            }

            mtrace('Executing before_restore_finished_hook completed, continuing with restore');
        } catch (\Exception $e) {
            mtrace("An error occurred: " . $e->getMessage());
            mtrace($e->getTraceAsString());

            // Uh uhh, something went wrong.
            throw $e;
        }
    }

    /**
     * Creates the empty section a section item dropped between two sections is restored into.
     *
     * The position is taken from the anchor section when the task runs, not when it was queued, so sections added,
     * moved or deleted in the meantime are respected. If the anchor is gone the section is added at the end.
     *
     * @param int $courseid
     * @param int $aftersectionid
     * @return int The new section id.
     */
    private function create_section_after(int $courseid, int $aftersectionid): int {
        $db = $this->factory()->moodle()->db();

        $anchor = $db->get_record(
            'course_sections',
            ['id' => $aftersectionid, 'course' => $courseid],
            'id, section, component'
        );
        $position = ($anchor && empty($anchor->component)) ? (int)$anchor->section + 1 : 0;

        $section = \core_courseformat\formatactions::section($courseid)->create($position);
        $this->createdsectionid = (int)$section->id;

        mtrace("Created section (id: {$section->id}) at position {$section->section}");

        return $this->createdsectionid;
    }

    /**
     * Removes the section create_section_after made when it is left empty.
     *
     * @param int $courseid
     * @return void
     */
    private function delete_created_section_if_empty(int $courseid): void {
        if (!$this->createdsectionid) {
            return;
        }

        try {
            rebuild_course_cache($courseid, true);
            $sectioninfo = get_fast_modinfo($courseid)->get_section_info_by_id($this->createdsectionid);
            if ($sectioninfo && empty($sectioninfo->sequence)) {
                \core_courseformat\formatactions::section($courseid)->delete($sectioninfo, false);
                mtrace("Deleted the empty section (id: {$this->createdsectionid}) created before the restore");
            }
        } catch (\Exception $e) {
            mtrace('Could not delete the task-created empty section: ' . $e->getMessage());
        }
    }

    /**
     * Moves the restored activities before the course module the item was dropped in front of.
     *
     * Only activities that ended up directly in the target section are moved; the content of a restored subsection
     * stays inside it. Positioning is cosmetic, so a failure is logged without failing the finished restore.
     *
     * @param \restore_controller $restorecontroller
     * @param int $sectionid
     * @param int $beforecmid
     * @return void
     */
    private function move_restored_course_modules_before(
        \restore_controller $restorecontroller,
        int $sectionid,
        int $beforecmid
    ): void {
        $courseid = $restorecontroller->get_courseid();

        try {
            rebuild_course_cache($courseid, true);
            $cms = get_fast_modinfo($courseid)->get_cms();

            // The course module may have been moved or deleted while the restore was queued.
            if (!isset($cms[$beforecmid]) || (int)$cms[$beforecmid]->section !== $sectionid) {
                mtrace("Course module (id: $beforecmid) is no longer in the target section; leaving activities at the end");
                return;
            }

            $cmactions = \core_courseformat\formatactions::cm($courseid);
            foreach ($restorecontroller->get_plan()->get_tasks() as $task) {
                if (!($task instanceof \restore_activity_task) || !$task->get_setting('included')->get_value()) {
                    continue;
                }

                $cmid = (int)$task->get_moduleid();
                if (!isset($cms[$cmid]) || (int)$cms[$cmid]->section !== $sectionid) {
                    continue;
                }

                // Moving each one before the same course module keeps their original order.
                $cmactions->move_before($cmid, $beforecmid);
                mtrace("Moved course module (id: $cmid) before course module (id: $beforecmid)");
            }
        } catch (\Exception $e) {
            mtrace('Could not position the restored activities: ' . $e->getMessage());
        }
    }

    /**
     * Runs after execute_plan(): places nested sections, positions activities, and lets the course format attach
     * restored sections to its hierarchy.
     *
     * @param \restore_controller $restorecontroller
     * @return void
     */
    private function after_restore_finished_hook(\restore_controller $restorecontroller): void {
        try {
            mtrace('Executing after_restore_finished_hook...');
            $backupsettings = $this->get_custom_data()->backup_settings ?? (object)[];

            if ($this->sectionplan !== null) {
                $planner = $this->factory()->restore()->section_planner();
                $courseid = (int)$restorecontroller->get_courseid();
                $targetsectionid = $this->sectionplan->targetsectionid;

                $restoredsections = $planner->resolve_restored_sections($restorecontroller, $this->sectionplan);

                mtrace('Placing ' . count($restoredsections) . ' restored nested section(s) after the target section...');
                $planner->place_after_target($courseid, $targetsectionid, $restoredsections);
                $planner->place_flattened_activities($restorecontroller, $this->sectionplan);

                \core\di::get(\core\hook\manager::class)->dispatch(new after_sections_restored(
                    courseid: $courseid,
                    targetsectionid: $targetsectionid,
                    restoredsections: $restoredsections,
                    insertaftersectionid: $this->createdsectionid === $targetsectionid && !$this->sectionplan->rootomitted
                        ? (int)($backupsettings->insert_after_section_id ?? 0) : 0,
                ));

                if ($this->createdsectionid && $this->sectionplan->rootomitted) {
                    $this->delete_created_section_if_empty($courseid);
                    $this->createdsectionid = null;
                }

                rebuild_course_cache($courseid, true);
            }

            $beforecmid = (int)($backupsettings->before_cm_id ?? 0);
            $movetosectionid = (int)($backupsettings->move_to_section_id ?? 0);
            if ($beforecmid && $movetosectionid) {
                $this->move_restored_course_modules_before($restorecontroller, $movetosectionid, $beforecmid);
            }

            mtrace('Executing after_restore_finished_hook completed...');
        } catch (\Exception $e) {
            mtrace("An error occurred: " . $e->getMessage());
            mtrace($e->getTraceAsString());

            // Uh uhh, something went wrong.
            throw $e;
        }
    }

    /**
     * Capture the latest target details immediately before clearing them for replacement.
     *
     * @param \restore_controller $restorecontroller
     * @return void
     */
    private function snapshot_and_blank_section_details(\restore_controller $restorecontroller): void {
        $sectionid = $this->sectionplan->targetsectionid;
        $courseid = (int)$restorecontroller->get_courseid();
        mtrace("...Preparing replacement of the title and description of section (id: $sectionid)");

        $replacement = $this->factory()->restore()->section_details_replacement();
        $replacement->snapshot($courseid, $sectionid, (int)$this->get_id());
        $this->replacedsectionid = $sectionid;
        // Set this before the first write, since blanking can itself fail partway through.
        $this->sectionblankingstarted = true;
        $replacement->blank($courseid, $sectionid, (int)$this->get_id());
    }

    /**
     * Drops the replacement snapshot once the restore succeeded.
     *
     * @param \restore_controller $restorecontroller
     * @return void
     */
    private function discard_replaced_section_details(\restore_controller $restorecontroller): void {
        if ($this->replacedsectionid === 0) {
            return;
        }

        $this->factory()->restore()->section_details_replacement()->discard(
            (int)$restorecontroller->get_courseid(),
            $this->replacedsectionid,
            (int)$this->get_id()
        );
        $this->replacedsectionid = 0;
        $this->sectionblankingstarted = false;
    }

    /**
     * Puts back the target section's title and description after a failed restore.
     *
     * @param \restore_controller $restorecontroller
     * @return void
     */
    private function rollback_replaced_section_details(\restore_controller $restorecontroller): void {
        if ($this->replacedsectionid === 0) {
            return;
        }

        try {
            mtrace("Restore failed, putting back the title and description of section (id: {$this->replacedsectionid})...");
            $this->factory()->restore()->section_details_replacement()->rollback(
                (int)$restorecontroller->get_courseid(),
                $this->replacedsectionid,
                (int)$this->get_id()
            );
        } catch (\Exception $e) {
            mtrace('Could not put back the section details: ' . $e->getMessage());
        }
        $this->replacedsectionid = 0;
        $this->sectionblankingstarted = false;
    }

    /**
     * only_include_specified_course_modules
     *
     * @param \restore_controller $restorecontroller
     * @param array $coursemodulestoinclude
     * @return void
     */
    private function only_include_specified_course_modules(
        \restore_controller $restorecontroller,
        array $coursemodulestoinclude
    ): void {
        mtrace("Excluding/Including activities...");

        foreach ($restorecontroller->get_plan()->get_tasks() as $task) {
            if ($task instanceof \restore_activity_task) {
                $cmid = (int)$task->get_old_moduleid();

                $includeactivity = in_array($cmid, $coursemodulestoinclude, true);
                mtrace(
                    '...' . ($includeactivity ? "Including activity: (id: $cmid)" : "Excluding activity: (id: $cmid)")
                );
                selection::apply_inclusion($task->get_setting('included'), $includeactivity);
            }
        }
    }

    /**
     * trigger_restored_event
     *
     * @param \restore_controller $controller
     * @param int $started
     * @param int $finished
     * @return void
     */
    private function trigger_restored_event(
        \restore_controller $controller,
        int $started,
        int $finished
    ): void {
        foreach ($controller->get_plan()->get_tasks() as $task) {
            if ($task instanceof \restore_activity_task) {
                if (!$task->get_setting('included')->get_value()) {
                    continue;
                }
                $this->trigger_restore_course_module_event($task, $started, $finished);
                continue;
            }

            if ($task instanceof \restore_section_task) {
                if (!$task->get_setting('included')->get_value()) {
                    continue;
                }
                $this->trigger_restore_section_event($task, $started, $finished);
            }
        }
    }

    /**
     * trigger_restore_course_module_event
     *
     * @param \restore_activity_task $task
     * @param int $started
     * @param int $finished
     * @return void
     */
    private function trigger_restore_course_module_event(
        \restore_activity_task $task,
        int $started,
        int $finished
    ): void {
        if ($task->get_moduleid() === 0) {
            mtrace("Course module id was 0. Skipping event creation for this module.");
            return;
        }

        $event = \block_sharing_cart\event\restored_course_module::create_by_course_module(
            $task->get_courseid(),
            $task->get_moduleid(),
            $task->get_modulename(),
            $task->get_userid(),
            $started,
            $finished
        );
        $event->trigger();
    }

    /**
     * trigger_restore_section_event
     *
     * @param \restore_section_task $task
     * @param int $started
     * @param int $finished
     * @return void
     */
    private function trigger_restore_section_event(
        \restore_section_task $task,
        int $started,
        int $finished
    ): void {
        $event = \block_sharing_cart\event\restored_section::create_by_section(
            $task->get_courseid(),
            $task->get_sectionid(),
            $task->get_userid(),
            $started,
            $finished
        );
        $event->trigger();
    }

    /**
     * get_name
     *
     * @return string
     */
    public function get_name(): string {
        return parent::get_name() . ' (block_sharing_cart)';
    }
}
