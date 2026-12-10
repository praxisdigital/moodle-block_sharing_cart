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

namespace block_sharing_cart\integration\app\backup;

use block_sharing_cart\app\backup\handler;
use block_sharing_cart\app\factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests archive metadata extraction.
 *
 * @package block_sharing_cart
 * @copyright moxis
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(handler::class)]
final class handler_test extends \advanced_testcase {
    /**
     * Titles are read from ZIP and TGZ backups without invoking unfiltered stored-file extraction.
     *
     * @param bool $usezip Whether to create a ZIP rather than a TGZ backup.
     */
    #[DataProvider('backup_formats')]
    public function test_section_names_use_filtered_archive_extraction(bool $usezip): void {
        global $CFG, $USER;
        $this->resetAfterTest();
        self::setAdminUser();
        $CFG->usezipbackups = $usezip;
        $tempdir = make_request_directory();
        $archive = $tempdir . '/backup.mbz';
        $packer = get_file_packer('application/vnd.moodle.backup');
        self::assertTrue($packer->archive_to_pathname([
            'sections/section_12/section.xml' => ['<section><name>Named section</name></section>'],
            'sections/section_13/section.xml' => ['<section><name>$@NULL@$</name></section>'],
            'files/unrelated-media.bin' => ['Unrelated media'],
        ], $archive));

        $file = get_file_storage()->create_file_from_pathname([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => file_get_unused_draft_itemid(),
            'filepath' => '/',
            'filename' => 'backup.mbz',
        ], $archive);

        // ZIP's stored_file delegation drops onlyfiles; accessing the real local path must avoid that route.
        $fileproxy = $this->getMockBuilder(\stored_file::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get_contenthash', 'get_content_file_handle', 'extract_to_pathname'])
            ->getMock();
        $fileproxy->method('get_contenthash')->willReturn($file->get_contenthash());
        $fileproxy->method('get_content_file_handle')->willReturnCallback(fn() => $file->get_content_file_handle());
        $fileproxy->expects(self::never())->method('extract_to_pathname');

        self::assertSame(
            [12 => 'Named section', 13 => ''],
            factory::make()->backup()->handler()->get_section_custom_names($fileproxy, [12, 13, 14])
        );

        // Verify the core packer honors this filter for the archive's local pathname.
        $extracted = $tempdir . '/filtered';
        mkdir($extracted);
        $packer->extract_to_pathname($archive, $extracted, ['sections/section_12/section.xml']);
        self::assertFileExists($extracted . '/sections/section_12/section.xml');
        self::assertFileDoesNotExist($extracted . '/sections/section_13/section.xml');
        self::assertFileDoesNotExist($extracted . '/files/unrelated-media.bin');
    }

    /**
     * Backup formats supported by Moodle.
     *
     * @return array<string, array{bool}>
     */
    public static function backup_formats(): array {
        return ['ZIP' => [true], 'TGZ' => [false]];
    }
}
