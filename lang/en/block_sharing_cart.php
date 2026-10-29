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

/**
 * English language strings for the Sharing Cart block.
 *
 * @package   block_sharing_cart
 * @copyright moxis
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['anonymize_user_data'] = 'Do you want to anonymize the user data?';
$string['as_new_section_after'] = 'as a new section after';
$string['as_new_section_in'] = 'as a new section in';
$string['atleast_one_course_module_must_be_included'] = 'At least one course module must be included,' .
    ' please select at least one course module to include.';
$string['backup_a_section'] = 'Copy a section';
$string['backup_failed'] = 'The backup failed. You can delete the item from the Sharing Cart and try again.';
$string['backup_item'] = 'Copy item';
$string['backup_settings'] = 'Copy settings';
$string['backup_without_user_data'] = 'Copy without user data.';
$string['basket_icons_notice'] = 'Sharing Cart basket icons are no longer shown by default.' .
    ' Starting with Moodle 6.0, the Sharing Cart basket icons will be deprecated.' .
    ' Drag an activity or section into the Sharing Cart to add it.' .
    ' Until then, an administrator can turn the icons back on in Sharing Cart settings.';
$string['bulk_delete'] = 'Bulk delete';
$string['cachedef_restore_outcomes'] = 'Recent Sharing Cart restore results';
$string['cachedef_section_names'] = 'Backed-up section titles';
$string['cancel_bulk_delete'] = 'Cancel';
$string['confirm_copy_item'] = 'Are you sure you want to copy this item?';
$string['confirm_copy_item_form_text'] = 'Are you sure you want to copy this item?' .
    ' Below you can select what to include in the copy.';
$string['confirm_delete_item'] = 'Are you sure you want to delete this item? All sub-items will also be deleted.';
$string['confirm_delete_items'] = 'Are you sure you want to delete these items? All sub-items will also be deleted.';
$string['copy'] = 'Copy';
$string['copy_here'] = 'Copy here';
$string['copy_into_destination'] = 'Copy into {$a}';
$string['copy_item'] = 'Copy item';
$string['copy_new_section'] = 'Copy as a new section in {$a}';
$string['copy_quiz_warning'] = 'Warning! - You are about to copy a quiz into the Sharing cart.' .
    ' This could take a while, if there are a lot of questions in the course.';
$string['copy_section'] = 'Copy section';
$string['copy_this_course'] = 'Copy this course';
$string['copy_to_course'] = 'Copy to course';
$string['copy_to_sharing_cart'] = 'Copy to Sharing Cart';
$string['copy_user_data'] = 'Do you want to include user data? (Eg. glossary/wiki/database entries)';
$string['copying_this_item'] = 'Copying this item';
$string['delete_item'] = 'Delete item';
$string['delete_items'] = 'Delete items';
$string['delete_marked_items'] = 'Delete marked items';
$string['deselect_all'] = 'Deselect all';
$string['dismiss_basket_icons_notice'] = 'Dismiss this notice';
$string['dismiss_basket_icons_notice_failed'] = 'The notice could not be dismissed. Please try again.';
$string['drop_here'] = 'Drop an activity or section here to add it to your Sharing Cart.';
$string['empty_section_restore'] = 'Something went wrong trying to copy the item from the Sharing Cart. The item was empty.';
$string['has_items'] = 'Click the <i class="fa fa-clone"></i> icon to copy items from the Sharing Cart to the course.';
$string['has_items_drag'] = 'Drag items from the Sharing Cart to the place in the course where you want them copied.';
$string['import_subsection_into_default_named_section_warning'] = 'You are about to copy a subsection into a section' .
    ' without a name. This will overwrite the section name.';
$string['into_section'] = 'into section';
$string['into_sharing_cart'] = 'into Sharing Cart';
$string['items'] = 'Items';
$string['legacy_section_info'] = 'This is a legacy section. The Sharing cart is unable to copy this section,' .
    ' but the individual activities are still available.';
$string['maybe_the_queue_is_stuck'] = 'If you would like to run the copy now, click the button above.';
$string['module_is_disabled_on_site'] = 'This module have been disabled on the site, you will be unable to copy it.';
$string['no_course_modules_in_section'] = 'No course modules in this section';
$string['no_course_modules_in_section_description'] = 'This section does not contain any course modules' .
    ' and you are therefore not able to copy it.';
$string['no_items'] = 'No items.<br><br>Drag and drop activities or sections into the Sharing Cart to add them.';
$string['no_restores'] = '<div class="no-restores fst-italic text-muted">No copies queued.</div>';
$string['nopermissions'] = 'You do not have permission to backup or restore items in this course.' .
    ' Please contact your administrator if you think this is a mistake.';
$string['old_version_module_info'] = 'This item was backed up using a previous version.';
$string['old_version_section_info'] = 'This section was backed up using a previous version.';
$string['original_course'] = 'Original course:';
$string['pluginname'] = 'Sharing Cart';
$string['privacy:erasurepending'] = 'Your Sharing Cart is unavailable while personal data is being erased. Please try again later.';
$string['privacy:metadata:core_files'] = 'Sharing Cart stores backup archives in the cart owner’s user context.' .
    ' Archives are not included in privacy exports because they may contain data about other users.';
$string['privacy:metadata:erasure:contextid'] = 'The original user context ID.';
$string['privacy:metadata:erasure:summary'] = 'Pending privacy erasure requests awaiting cleanup.';
$string['privacy:metadata:erasure:userid'] = 'The owner whose Sharing Cart data is being erased.';
$string['privacy:metadata:pending_restores:customdata'] = 'The task payload contains a snapshot of the cart item and' .
    ' backup or restore settings.' .
    ' The export includes only the task ID, destination course ID, item ID, name, type, and scheduled time.' .
    ' An erasure retry contains the user and original context IDs.';
$string['privacy:metadata:pending_restores:scheduled_time'] = 'When Moodle is scheduled to run the task.';
$string['privacy:metadata:pending_restores:summary'] = 'Pending Sharing Cart backups and restores are stored as asynchronous Moodle tasks.' .
    ' Their identifying metadata is included in the export, but the raw task payload is not.' .
    ' Erasure retries are also stored as tasks until cleanup succeeds.';
$string['privacy:metadata:pending_restores:task_id'] = 'The Moodle asynchronous task ID.';
$string['privacy:metadata:pending_restores:user_id'] = 'The ID of the user who requested the backup or restore.';
$string['privacy:metadata:restore_outcomes:copy_state'] = 'How far Moodle progressed when copying the item.';
$string['privacy:metadata:restore_outcomes:course_id'] = 'The destination course ID.';
$string['privacy:metadata:restore_outcomes:name'] = 'The item name shown for a failed copy.';
$string['privacy:metadata:restore_outcomes:refresh_course'] = 'Whether the destination course should be refreshed.';
$string['privacy:metadata:restore_outcomes:succeeded'] = 'Whether the copy completed successfully.';
$string['privacy:metadata:restore_outcomes:summary'] = 'Recent copy outcomes are kept in a user-scoped cache for up to 24 hours,' .
    ' with at most 50 outcomes per destination course.';
$string['privacy:metadata:restore_outcomes:task_id'] = 'The Moodle asynchronous task ID.';
$string['privacy:metadata:restore_outcomes:time'] = 'When the copy outcome was recorded.';
$string['privacy:metadata:restore_outcomes:to_section_id'] = 'The destination section ID.';
$string['privacy:metadata:preference:block_sharing_cart_basket_notice_dismissed'] =
    'Whether the user dismissed the notice about hidden Sharing Cart basket icons.';
$string['privacy:metadata:sharing_cart_items:file_id'] = 'The file ID of the backup';
$string['privacy:metadata:sharing_cart_items:name'] = 'The name of the item';
$string['privacy:metadata:sharing_cart_items:old_instance_id'] = 'The old instance ID of the item';
$string['privacy:metadata:sharing_cart_items:original_course_fullname'] = 'The full name of the original course';
$string['privacy:metadata:sharing_cart_items:parent_item_id'] = 'The parent item ID of the item';
$string['privacy:metadata:sharing_cart_items:sortorder'] = 'The sort order of the item';
$string['privacy:metadata:sharing_cart_items:status'] = 'The status of the item';
$string['privacy:metadata:sharing_cart_items:tabledesc'] = 'The table that stores Sharing cart items';
$string['privacy:metadata:sharing_cart_items:timecreated'] = 'The time this item was created';
$string['privacy:metadata:sharing_cart_items:timemodified'] = 'The time this item was modified';
$string['privacy:metadata:sharing_cart_items:type'] = 'The type of the item';
$string['privacy:metadata:sharing_cart_items:user_id'] = 'The user ID which the item belongs to';
$string['privacy:preference:block_sharing_cart_basket_notice_dismissed'] =
    'Whether you dismissed the notice about hidden Sharing Cart basket icons.';
$string['rename_item'] = 'Rename item';
$string['replace_section_details'] = 'Also replace the title and description of "{$a}" with those of the copied section';
$string['replace_section_details_help_text'] = 'If left unticked, the existing title and description are kept.' .
    ' The copied activities and subsections are added either way.';
$string['restore_destination_unavailable'] = 'The item or destination is no longer available. Reload the page and try again.';
$string['restore_failed'] = 'The restore failed (task id: {$a}). This message will disappear after a while.';
$string['restore_failure_notice'] = 'Couldn’t copy “{$a}” to this course. Try again, or contact your site administrator if the problem continues.';
$string['restore_post_copy_warning'] = '“{$a}” was copied, but some finishing steps failed. Check the destination before copying it again. Contact your site administrator if anything is missing or out of place.';
$string['restore_refresh_failed'] = 'The course view could not be updated. Reload the page to check the destination before copying again.';
$string['restore_selected_item_in_section'] = 'This item will be restored in {$a} because its parent section is unchecked.';
$string['restore_uncertain_warning'] = 'The copy of “{$a}” didn’t finish. Some content may already be in the course. Check the destination before copying it again.';
$string['restores'] = 'Copies queued';
$string['run_now'] = 'Run now';
$string['select_all'] = 'Select all';
$string['settings:enable_drop_zones'] = 'Enable drop zones';
$string['settings:enable_drop_zones_desc'] = 'Show the copy icon on Sharing Cart items, which marks drop zones in the course' .
    ' to click on. Items can always be dragged straight to a position in the course; turn this off to offer only that.' .
    ' On touch screens the copy icon stays available. Note that the drop zones are also the way to copy with a keyboard.';
$string['settings:show_copies_queued_segment_when_empty'] = 'Show "Copies queued" segment when it\'s empty';
$string['settings:show_copies_queued_segment_when_empty_desc'] = 'Show the "Copies queued" segment in the Sharing cart,' .
    ' even when there are no copies queued.';
$string['settings:show_copy_section_in_block'] = 'Show the "Copy section" in block';
$string['settings:show_copy_section_in_block_desc'] = 'Show the "Copy section" in the Sharing cart block,' .
    ' underneath all modules/activities';
$string['settings:show_sharing_cart_basket'] = 'Show the Sharing Cart basket';
$string['settings:show_sharing_cart_basket_desc'] = 'Show basket icons next to course activities and sections while editing.' .
    ' Users can click an icon to copy content into the Sharing Cart.' .
    ' The icons are hidden by default; users can still' .
    ' drag and drop activities and sections into the cart.';
$string['sharing_cart:addinstance'] = 'Add a new Sharing Cart block';
$string['sharing_cart:manual_run_task'] = 'Manually run the backup/restore task';
$string['task:privacy_erasure'] = 'Retry Sharing Cart privacy erasure';
$string['the_course'] = 'the course';
$string['you_do_not_have_permission_to_configure_restores'] = 'You do not have permission to configure restores.' .
    ' Please contact your administrator if you think this is a mistake.';
$string['you_may_need_to_reload_the_course_warning'] = 'Element(s) inserted. You may need to reload' .
    ' the course page to see the changes reflected correctly.';
