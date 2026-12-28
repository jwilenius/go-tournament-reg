<?php
/**
 * Tests for the registration and EGD lookup rate limits in GTR_Form_Handler
 */

use PHPUnit\Framework\TestCase;

/**
 * Transient store that runs a callback between the first read of a value and
 * its return, as a concurrent request can between get_transient and set_transient.
 */
class InterleavingTransientStore implements ArrayAccess {
    private $values;
    private $concurrent_request;

    public function __construct(array $values, callable $concurrent_request) {
        $this->values = $values;
        $this->concurrent_request = $concurrent_request;
    }

    public function offsetExists($key): bool {
        return isset($this->values[$key]);
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($key) {
        $value = $this->values[$key];
        $concurrent_request = $this->concurrent_request;
        if ($concurrent_request !== null) {
            $this->concurrent_request = null;
            $concurrent_request();
        }
        return $value;
    }

    public function offsetSet($key, $value): void {
        $this->values[$key] = $value;
    }

    public function offsetUnset($key): void {
        unset($this->values[$key]);
    }
}

class RequestRateLimitTest extends TestCase {

    private const IP = '203.0.113.7';

    private $handler;
    private $rate_limit_name;
    private $rate_key;
    private $limit;
    private $window_seconds;

    public function rateLimits(): array {
        return array(
            'registration' => array('registration', 'gtr_rate_', 20, 600),
            'EGD lookup' => array('EGD lookup', 'gtr_egd_rate_', 10, 60),
        );
    }

    protected function setUp(): void {
        clear_mock_transients();
        GtrDatabaseStub::reset();
        $_SERVER['REMOTE_ADDR'] = self::IP;
        $this->handler = new GTR_Form_Handler();
    }

    protected function tearDown(): void {
        clear_mock_transients();
        GtrDatabaseStub::reset();
        unset($_SERVER['REMOTE_ADDR']);
    }

    private function useRateLimit(string $rate_limit_name, string $key_prefix, int $limit, int $window_seconds): void {
        $this->rate_limit_name = $rate_limit_name;
        $this->rate_key = $key_prefix . md5(self::IP);
        $this->limit = $limit;
        $this->window_seconds = $window_seconds;
    }

    private function countRequest(): string {
        return TestHelpers::callMethod($this->handler, 'count_request', array($this->rate_limit_name));
    }

    private function fillRateLimit(): void {
        set_transient($this->rate_key, $this->limit, $this->window_seconds);
    }

    /** @dataProvider rateLimits */
    public function testRequestsUpToTheLimitAreCounted(string $rate_limit_name, string $key_prefix, int $limit, int $window_seconds) {
        $this->useRateLimit($rate_limit_name, $key_prefix, $limit, $window_seconds);

        for ($i = 1; $i <= $limit; $i++) {
            $this->assertSame(GTR_Form_Handler::RATE_COUNTED, $this->countRequest(), "Request $i should be counted");
        }

        $this->assertSame($limit, get_transient($this->rate_key));
        $this->assertSame($window_seconds, $GLOBALS['mock_transient_expirations'][$this->rate_key]);
    }

    /** @dataProvider rateLimits */
    public function testRequestOverTheLimitIsRefused(string $rate_limit_name, string $key_prefix, int $limit, int $window_seconds) {
        $this->useRateLimit($rate_limit_name, $key_prefix, $limit, $window_seconds);
        $this->fillRateLimit();

        $this->assertSame(GTR_Form_Handler::RATE_LIMITED, $this->countRequest());
    }

    /** @dataProvider rateLimits */
    public function testConcurrentRequestCannotTakeTheLastSlot(string $rate_limit_name, string $key_prefix, int $limit, int $window_seconds) {
        $this->useRateLimit($rate_limit_name, $key_prefix, $limit, $window_seconds);
        $results = array();
        $GLOBALS['mock_transients'] = new InterleavingTransientStore(
            array($this->rate_key => $limit - 1),
            function () use (&$results) {
                $results['second'] = $this->countRequest();
            }
        );

        $results['first'] = $this->countRequest();

        $counted = count(array_keys($results, GTR_Form_Handler::RATE_COUNTED, true));
        $this->assertSame(1, $counted, "With one slot left, $counted concurrent requests were counted");
    }

    /** @dataProvider rateLimits */
    public function testRequestIsRefusedAsBusyWhileAnotherRequestHoldsTheLock(string $rate_limit_name, string $key_prefix, int $limit, int $window_seconds) {
        $this->useRateLimit($rate_limit_name, $key_prefix, $limit, $window_seconds);
        GTR_Database::acquire_named_lock($this->rate_key, 0);

        $this->assertSame(GTR_Form_Handler::RATE_LOCK_BUSY, $this->countRequest());
        $this->assertFalse(get_transient($this->rate_key), 'A refused request must not count');
    }

    /** @dataProvider rateLimits */
    public function testLockIsReleasedAfterCountedRequest(string $rate_limit_name, string $key_prefix, int $limit, int $window_seconds) {
        $this->useRateLimit($rate_limit_name, $key_prefix, $limit, $window_seconds);

        $this->countRequest();

        $this->assertSame(array(), GtrDatabaseStub::$held_locks);
    }

    /** @dataProvider rateLimits */
    public function testLockIsReleasedAfterRefusedRequest(string $rate_limit_name, string $key_prefix, int $limit, int $window_seconds) {
        $this->useRateLimit($rate_limit_name, $key_prefix, $limit, $window_seconds);
        $this->fillRateLimit();

        $this->countRequest();

        $this->assertSame(array(), GtrDatabaseStub::$held_locks);
    }

    /** @dataProvider rateLimits */
    public function testRequestIsCountedWithoutLockWhenDatabaseRejectsNamedLocks(string $rate_limit_name, string $key_prefix, int $limit, int $window_seconds) {
        $this->useRateLimit($rate_limit_name, $key_prefix, $limit, $window_seconds);
        GtrDatabaseStub::$has_named_locks = false;

        $log = $this->captureErrorLog(function () {
            $this->assertSame(GTR_Form_Handler::RATE_COUNTED, $this->countRequest());
        });

        $this->assertSame(1, get_transient($this->rate_key));
        $this->assertStringContainsString("GET_LOCK failed, so the $rate_limit_name rate limit", $log);
    }

    /** @dataProvider rateLimits */
    public function testLockFailureLogNamesTheDatabaseError(string $rate_limit_name, string $key_prefix, int $limit, int $window_seconds) {
        $this->useRateLimit($rate_limit_name, $key_prefix, $limit, $window_seconds);
        GtrDatabaseStub::$has_named_locks = false;
        GtrDatabaseStub::$last_query_error = 'FUNCTION wp.GET_LOCK does not exist';

        $log = $this->captureErrorLog(function () {
            $this->countRequest();
        });

        $this->assertStringContainsString('Database error: FUNCTION wp.GET_LOCK does not exist', $log);
    }

    /** @dataProvider rateLimits */
    public function testLockFailureIsLoggedOnceAnHour(string $rate_limit_name, string $key_prefix, int $limit, int $window_seconds) {
        $this->useRateLimit($rate_limit_name, $key_prefix, $limit, $window_seconds);
        GtrDatabaseStub::$has_named_locks = false;

        $log = $this->captureErrorLog(function () {
            $this->countRequest();
            $this->assertSame(GTR_Form_Handler::RATE_COUNTED, $this->countRequest());
        });

        $this->assertSame(1, substr_count($log, 'GET_LOCK failed'));
        $this->assertSame(2, get_transient($this->rate_key), 'An unlogged request must still count');
        $this->assertSame(3600, $GLOBALS['mock_transient_expirations'][$key_prefix . 'lock_failure_logged']);
    }

    public function testEachRateLimitLogsItsOwnLockFailure() {
        GtrDatabaseStub::$has_named_locks = false;

        $log = $this->captureErrorLog(function () {
            TestHelpers::callMethod($this->handler, 'count_request', array('registration'));
            TestHelpers::callMethod($this->handler, 'count_request', array('EGD lookup'));
        });

        $this->assertStringContainsString('the registration rate limit', $log);
        $this->assertStringContainsString('the EGD lookup rate limit', $log);
    }

    /** @dataProvider rateLimits */
    public function testLimitStillAppliesWhenDatabaseRejectsNamedLocks(string $rate_limit_name, string $key_prefix, int $limit, int $window_seconds) {
        $this->useRateLimit($rate_limit_name, $key_prefix, $limit, $window_seconds);
        GtrDatabaseStub::$has_named_locks = false;
        $this->fillRateLimit();

        $this->captureErrorLog(function () {
            $this->assertSame(GTR_Form_Handler::RATE_LIMITED, $this->countRequest());
        });
    }

    public function testEgdLookupAnswersTooManyRequestsWhileTheLockIsBusy() {
        GTR_Database::acquire_named_lock('gtr_egd_rate_' . md5(self::IP), 0);
        $_POST = array('nonce' => 'gtr_egd_lookup', 'last_name' => 'Smith');

        try {
            $this->handler->handle_egd_lookup();
            $this->fail('The lookup should end the request');
        } catch (RequestEndedException $end) {
            $this->assertStringContainsString('Too many requests', $end->getMessage());
        } finally {
            $_POST = array();
        }
    }

    private function captureErrorLog(callable $action): string {
        $log_file = tempnam(sys_get_temp_dir(), 'gtr-log');
        $previous_log = ini_set('error_log', $log_file);
        try {
            $action();
            return file_get_contents($log_file);
        } finally {
            ini_set('error_log', $previous_log);
            unlink($log_file);
        }
    }
}
