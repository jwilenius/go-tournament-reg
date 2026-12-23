<?php
/**
 * Tests for the EGD lookup rate limit in GTR_Form_Handler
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

class EgdRateLimitTest extends TestCase {

    private const IP = '203.0.113.7';

    private $handler;
    private $rate_key;

    protected function setUp(): void {
        clear_mock_transients();
        GtrDatabaseStub::reset();
        $_SERVER['REMOTE_ADDR'] = self::IP;
        $this->handler = new GTR_Form_Handler();
        $this->rate_key = 'gtr_egd_rate_' . md5(self::IP);
    }

    protected function tearDown(): void {
        clear_mock_transients();
        GtrDatabaseStub::reset();
        unset($_SERVER['REMOTE_ADDR']);
    }

    private function checkRateLimit(): bool {
        return TestHelpers::callMethod($this->handler, 'check_egd_rate_limit');
    }

    public function testTenLookupsPerMinuteAreAllowed() {
        for ($i = 1; $i <= 10; $i++) {
            $this->assertTrue($this->checkRateLimit(), "Lookup $i should be allowed");
        }

        $this->assertSame(10, get_transient($this->rate_key));
    }

    public function testEleventhLookupIsRefused() {
        set_transient($this->rate_key, 10, 60);

        $this->assertFalse($this->checkRateLimit());
    }

    public function testConcurrentLookupCannotTakeTheLastSlot() {
        $results = array();
        $GLOBALS['mock_transients'] = new InterleavingTransientStore(
            array($this->rate_key => 9),
            function () use (&$results) {
                $results['second'] = $this->checkRateLimit();
            }
        );

        $results['first'] = $this->checkRateLimit();

        $allowed = count(array_filter($results));
        $this->assertSame(1, $allowed, "With 9 of 10 used, $allowed concurrent lookups were allowed");
    }

    public function testLookupIsRefusedWhileAnotherRequestHoldsTheLock() {
        GTR_Database::acquire_named_lock($this->rate_key, 0);

        $this->assertFalse($this->checkRateLimit());
        $this->assertFalse(get_transient($this->rate_key), 'A refused lookup must not count');
    }

    public function testLockIsReleasedAfterAllowedLookup() {
        $this->checkRateLimit();

        $this->assertSame(array(), GtrDatabaseStub::$held_locks);
    }

    public function testLockIsReleasedAfterRefusedLookup() {
        set_transient($this->rate_key, 10, 60);

        $this->checkRateLimit();

        $this->assertSame(array(), GtrDatabaseStub::$held_locks);
    }

    public function testLookupIsCountedWithoutLockWhenDatabaseRejectsNamedLocks() {
        GtrDatabaseStub::$has_named_locks = false;

        $log = $this->captureErrorLog(function () {
            $this->assertTrue($this->checkRateLimit());
        });

        $this->assertSame(1, get_transient($this->rate_key));
        $this->assertStringContainsString('GET_LOCK failed', $log);
    }

    public function testLimitStillAppliesWhenDatabaseRejectsNamedLocks() {
        GtrDatabaseStub::$has_named_locks = false;
        set_transient($this->rate_key, 10, 60);

        $this->captureErrorLog(function () {
            $this->assertFalse($this->checkRateLimit());
        });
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
