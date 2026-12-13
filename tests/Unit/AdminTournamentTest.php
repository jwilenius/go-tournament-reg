<?php

use PHPUnit\Framework\TestCase;

class AdminTournamentTest extends TestCase {

    protected function setUp(): void {
        GtrDatabaseStub::reset();
        $_GET = array(
            'action' => 'delete_tournament',
            '_wpnonce' => 'gtr_delete_tournament',
            'tournament' => addslashes('O\'Brien "Open"'),
        );
    }

    protected function tearDown(): void {
        $_GET = array();
    }

    public function testDeleteUsesTheOriginalQuotedSlug() {
        $_GET['confirm'] = $_GET['tournament'];

        try {
            (new GTR_Admin())->handle_admin_actions();
            $this->fail('Expected a redirect after deleting the tournament.');
        } catch (RequestEndedException $end) {
            $this->assertSame('redirect', $end->getMessage());
        }
        $this->assertSame('O\'Brien "Open"', GtrDatabaseStub::$deleted_tournament);
    }

    public function testConfirmationMustMatchQuotesExactly() {
        $_GET['confirm'] = 'OBrien Open';

        try {
            (new GTR_Admin())->handle_admin_actions();
            $this->fail('Expected a confirmation error.');
        } catch (RequestEndedException $end) {
            $this->assertStringContainsString('Confirmation slug did not match', $end->getMessage());
        }
        $this->assertNull(GtrDatabaseStub::$deleted_tournament);
    }
}
