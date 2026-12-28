<?php
/**
 * Tests for public registration and inline editing with WordPress request data.
 */

use PHPUnit\Framework\TestCase;

class RegistrationRequestTest extends TestCase {

    protected function setUp(): void {
        clear_mock_transients();
        GtrDatabaseStub::reset();
    }

    protected function tearDown(): void {
        $_POST = array();
        unset($_SERVER['REMOTE_ADDR']);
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

    public function testBusyRateLimitLockKeepsTheFormForAnotherTry() {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        GTR_Database::acquire_named_lock('gtr_rate_' . md5('203.0.113.9'), 0);
        $_POST = $this->slashedRegistration();
        $handler = new GTR_Form_Handler();

        $handler->handle_form_submission();

        $this->assertNull(GtrDatabaseStub::$saved_registration);
        $state = $handler->get_form_state('default');
        $this->assertSame(array('busy'), array_keys($state['errors']));
        $this->assertSame('pat@example.com', $state['data']['email']);
    }

    public function testNameLengthLimitIgnoresAddedBackslash() {
        $name_at_limit = "O'" . str_repeat('b', 28);
        $_POST = $this->slashedRegistration(array('last_name' => $name_at_limit));

        $this->endOfRequest(array(new GTR_Form_Handler(), 'handle_form_submission'));

        $this->assertSame($name_at_limit, GtrDatabaseStub::$saved_registration['last_name'] ?? null);
    }

    public function testRequiredFieldsMustContainTextAfterSanitization() {
        $_POST = $this->slashedRegistration(array(
            'first_name' => " \t ",
            'last_name' => '<i></i>',
            'phone_number' => "\u{00A0}",
        ));
        $handler = new GTR_Form_Handler();
        $handler->handle_form_submission();

        $this->assertNull(GtrDatabaseStub::$saved_registration);
        $errors = $handler->get_form_state('default')['errors'];
        $this->assertArrayHasKey('first_name', $errors);
        $this->assertArrayHasKey('last_name', $errors);
        $this->assertArrayHasKey('phone_number', $errors);
    }

    public function testInlineEditSavesNameWithoutBackslash() {
        $_POST = $this->slashedRegistration(array('id' => '7'));

        $result = $this->endOfRequest(array(new GTR_Admin_Ajax(), 'handle_update_registration'));

        $this->assertSame('success', $result);
        $this->assertSame("O'Brien", GtrDatabaseStub::$saved_registration['last_name']);
    }

    public function testFormCanSetTheConfiguredRoundCountOnFirstRegistration() {
        $_POST = $this->slashedRegistration(array(
            'gtr_nonce' => 'gtr_registration_form:default:3',
            'tournament_rounds' => '3',
        ));
        $_POST['rounds'] = array('1', '3');

        $result = $this->endOfRequest(array(new GTR_Form_Handler(), 'handle_form_submission'));

        $this->assertSame('redirect', $result);
        $this->assertSame(3, GTR_Database::get_tournament_rounds('default'));
    }

    public function testModifiedRoundCountOrTournamentCannotChangeSettings() {
        GtrDatabaseStub::$rounds = array('default' => 3);
        foreach (array(array('default', '20'), array('default', '0'), array('other', '3')) as [$slug, $count]) {
            $_POST = $this->slashedRegistration(array(
                'gtr_nonce' => 'gtr_registration_form:default:3',
                'tournament_rounds' => $count,
                'tournament_slug' => $slug,
            ));
            $_POST['rounds'] = array('1');

            $result = $this->endOfRequest(array(new GTR_Form_Handler(), 'handle_form_submission'));

            $this->assertStringContainsString('Security check failed', $result);
            $this->assertNull(GtrDatabaseStub::$saved_registration);
            $this->assertSame(array('default' => 3), GtrDatabaseStub::$rounds);
        }
    }

    public function testUnconfiguredTournamentIgnoresSubmittedRounds() {
        $_POST = $this->slashedRegistration();
        $_POST['rounds'] = array('3');

        $result = $this->endOfRequest(array(new GTR_Form_Handler(), 'handle_form_submission'));

        $this->assertSame('redirect', $result);
        $this->assertArrayNotHasKey('rounds', GtrDatabaseStub::$saved_registration);
    }

    private function slashedRegistration(array $overrides = array()): array {
        return array_map('addslashes', array_merge(array(
            'gtr_submit' => '',
            'gtr_nonce' => 'gtr_registration_form:default:0',
            'nonce' => 'gtr_update_registration',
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
