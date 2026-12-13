<?php
/**
 * Tests that request handlers remove the backslashes WordPress adds to $_POST
 */

use PHPUnit\Framework\TestCase;

class SlashedInputTest extends TestCase {

    protected function setUp(): void {
        clear_mock_transients();
        GtrDatabaseStub::reset();
    }

    protected function tearDown(): void {
        $_POST = array();
    }

    public function testRegistrationSavesNameWithoutBackslash() {
        $_POST = $this->slashedRegistration();

        $result = $this->endOfRequest(array(new GTR_Form_Handler(), 'handle_form_submission'));

        $this->assertSame('redirect', $result);
        $this->assertSame("O'Brien", GtrDatabaseStub::$saved_registration['last_name']);
    }

    public function testRejectedFormRefillsNameWithoutBackslash() {
        $_POST = $this->slashedRegistration(array('player_strength' => '99k'));

        $handler = new GTR_Form_Handler();
        $handler->handle_form_submission();

        $this->assertNull(GtrDatabaseStub::$saved_registration);
        $this->assertFalse(get_transient('gtr_form_data'));
        $this->assertFalse(get_transient('gtr_form_errors'));
        $state = $handler->get_form_state('default');
        $this->assertSame("O'Brien", $state['data']['last_name']);
        $this->assertArrayHasKey('player_strength', $state['errors']);
        $this->assertSame(array(), $handler->get_form_state('other'));
        $this->assertSame(array(), (new GTR_Form_Handler())->get_form_state('default'));
    }

    public function testDatabaseFailureKeepsContactDetailsInThisRequestOnly() {
        GtrDatabaseStub::$insert_succeeds = false;
        $_POST = $this->slashedRegistration();
        $handler = new GTR_Form_Handler();
        $handler->handle_form_submission();

        $this->assertFalse(get_transient('gtr_form_data'));
        $state = $handler->get_form_state('default');
        $this->assertArrayHasKey('database', $state['errors']);
        $this->assertSame('pat@example.com', $state['data']['email']);
        $this->assertSame(array(), (new GTR_Form_Handler())->get_form_state('default'));
    }

    public function testNameLengthLimitIgnoresAddedBackslash() {
        $name_at_limit = "O'" . str_repeat('b', 28);
        $_POST = $this->slashedRegistration(array('last_name' => $name_at_limit));

        $this->endOfRequest(array(new GTR_Form_Handler(), 'handle_form_submission'));

        $this->assertSame($name_at_limit, GtrDatabaseStub::$saved_registration['last_name'] ?? null);
    }

    public function testInlineEditSavesNameWithoutBackslash() {
        $_POST = $this->slashedRegistration(array('id' => '7'));

        $result = $this->endOfRequest(array(new GTR_Admin_Ajax(), 'handle_update_registration'));

        $this->assertSame('success', $result);
        $this->assertSame("O'Brien", GtrDatabaseStub::$saved_registration['last_name']);
    }

    private function slashedRegistration(array $overrides = array()): array {
        return array_map('addslashes', array_merge(array(
            'gtr_submit' => '',
            'gtr_nonce' => 'nonce',
            'nonce' => 'nonce',
            'tournament_slug' => 'default',
            'first_name' => 'Pat',
            'last_name' => "O'Brien",
            'player_strength' => '3d',
            'country' => 'GB',
            'email' => 'pat@example.com',
            'phone_number' => '123',
        ), $overrides));
    }

    /**
     * Run a handler that ends the request, and return how it ended.
     */
    private function endOfRequest(callable $handler): string {
        try {
            $handler();
        } catch (RequestEndedException $end) {
            return $end->getMessage();
        }
        return 'not ended';
    }
}
