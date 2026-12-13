<?php
/**
 * Tests for the CSV written by GTR_Admin::export_csv
 */

use PHPUnit\Framework\TestCase;

class CsvExportTest extends TestCase {

    /**
     * The export sends headers, which needs a process without earlier output.
     *
     * @runInSeparateProcess
     */
    public function testExportDoublesQuotesAfterBackslashWithoutDeprecation() {
        GtrDatabaseStub::$registrations = array((object) array(
            'id' => 1,
            'tournament_slug' => 'default',
            'first_name' => 'Pat',
            'last_name' => 'O\\"Brien',
            'player_strength' => '3d',
            'gor' => null,
            'country' => 'GB',
            'email' => 'pat@example.com',
            'egd_number' => null,
            'phone_number' => '123',
            'rounds' => null,
            'registration_date' => '2026-01-01 00:00:00',
        ));
        $deprecations = array();
        set_error_handler(function ($level, $message) use (&$deprecations) {
            $deprecations[] = $message;
            return true;
        }, E_DEPRECATED);

        ob_start();
        TestHelpers::callMethod(new GTR_Admin(), 'export_csv');
        $csv = ob_get_clean();
        restore_error_handler();

        $this->assertStringContainsString('Pat,"O\\""Brien",3d', $csv);
        $this->assertSame(array(), preg_grep('/fputcsv/', $deprecations));
    }
}
