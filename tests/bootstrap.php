<?php
/**
 * PHPUnit Bootstrap for Go Tournament Registration tests
 *
 * Provides mock WordPress functions for unit testing without full WordPress environment
 */

// Mock ABSPATH constant
if (!defined('ABSPATH')) {
    define('ABSPATH', '/tmp/wordpress/');
}

// Mock GTR_TABLE_NAME constant
if (!defined('GTR_TABLE_NAME')) {
    define('GTR_TABLE_NAME', 'go_tournament_registrations');
}

/**
 * Mock WordPress sanitize_text_field function
 */
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($str) {
        return trim(strip_tags($str));
    }
}

/**
 * Mock WordPress sanitize_email function
 */
if (!function_exists('sanitize_email')) {
    function sanitize_email($email) {
        $email = trim($email);
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    }
}

/**
 * Mock WordPress is_email function
 */
if (!function_exists('is_email')) {
    function is_email($email) {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}

/**
 * Transient storage for testing
 */
global $mock_transients;
$mock_transients = [];

/** @var array<string, int> Expiration in seconds of each transient, as last set */
global $mock_transient_expirations;
$mock_transient_expirations = [];

/**
 * Mock WordPress get_transient function
 */
if (!function_exists('get_transient')) {
    function get_transient($key) {
        global $mock_transients;
        return $mock_transients[$key] ?? false;
    }
}

/**
 * Mock WordPress set_transient function
 */
if (!function_exists('set_transient')) {
    function set_transient($key, $value, $expiration = 0) {
        global $mock_transients, $mock_transient_expirations;
        $mock_transients[$key] = $value;
        $mock_transient_expirations[$key] = $expiration;
        return true;
    }
}

/**
 * Mock WordPress delete_transient function
 */
if (!function_exists('delete_transient')) {
    function delete_transient($key) {
        global $mock_transients;
        unset($mock_transients[$key]);
        return true;
    }
}

/**
 * Clear all mock transients (for test isolation)
 */
function clear_mock_transients() {
    global $mock_transients, $mock_transient_expirations;
    $mock_transients = [];
    $mock_transient_expirations = [];
}

/**
 * Mock WordPress home_url function
 */
if (!function_exists('home_url')) {
    function home_url($path = '') {
        return 'http://example.com' . $path;
    }
}

/**
 * Mock WordPress wp_validate_redirect function
 */
if (!function_exists('wp_validate_redirect')) {
    function wp_validate_redirect($location, $default = '') {
        // Simple validation: only allow same-origin URLs
        $home = parse_url(home_url());
        $redirect = parse_url($location);

        if (isset($redirect['host']) && $redirect['host'] !== $home['host']) {
            return $default;
        }

        return $location;
    }
}

/**
 * Mock WordPress wp_get_referer function
 */
if (!function_exists('wp_get_referer')) {
    function wp_get_referer() {
        return $_SERVER['HTTP_REFERER'] ?? false;
    }
}

/**
 * Mock WordPress wp_unslash function
 */
if (!function_exists('wp_unslash')) {
    function wp_unslash($value) {
        return is_array($value) ? array_map('wp_unslash', $value) : stripslashes($value);
    }
}

/**
 * Mock WordPress hook, permission, and URL functions used by the request handlers
 */
if (!function_exists('add_action')) {
    function add_action($hook, $callback) {
        return true;
    }
}

if (!function_exists('wp_verify_nonce')) {
    function wp_verify_nonce($nonce, $action) {
        return $nonce === $action ? 1 : false;
    }
}

if (!function_exists('wp_die')) {
    function wp_die($message) {
        throw new RequestEndedException($message);
    }
}

if (!function_exists('current_user_can')) {
    function current_user_can($capability) {
        return true;
    }
}

if (!function_exists('esc_url_raw')) {
    function esc_url_raw($url) {
        return $url;
    }
}

if (!function_exists('admin_url')) {
    function admin_url($path) {
        return home_url('/wp-admin/' . $path);
    }
}

if (!function_exists('add_query_arg')) {
    function add_query_arg($key, $value, $url = null) {
        if (is_array($key)) {
            return $value . '&' . http_build_query($key);
        }
        return $url . '?' . $key . '=' . $value;
    }
}

/**
 * Thrown by the mocks below in place of the exit that ends a real request
 */
class RequestEndedException extends Exception {}

if (!function_exists('nocache_headers')) {
    function nocache_headers() {}
}

if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4() {
        return '4569cdb6-3363-4282-85ca-97c64d802768';
    }
}

if (!function_exists('wp_redirect')) {
    function wp_redirect($location) {
        throw new RequestEndedException('redirect');
    }
}

if (!function_exists('wp_send_json_success')) {
    function wp_send_json_success($data = null) {
        throw new RequestEndedException('success');
    }
}

if (!function_exists('wp_send_json_error')) {
    function wp_send_json_error($data = null, $status_code = null) {
        throw new RequestEndedException('error: ' . json_encode($data));
    }
}

// Autoload test helpers
require_once __DIR__ . '/TestHelpers.php';

/**
 * Mockable GTR_Database stub so the validator can be unit-tested without WordPress.
 * Tests populate GtrDatabaseStub::$rows as ['email' => ..., 'tournament_slug' => ..., 'id' => ...]
 * entries; GTR_Database::email_exists matches against this list.
 */
if (!class_exists('GTR_Database')) {
    class GtrDatabaseStub {
        /** @var array<int, array{email:string,tournament_slug:string,id:int}> */
        public static $rows = array();

        /** @var array|null Data passed to the last insert_registration or update_registration call */
        public static $saved_registration = null;
        public static $insert_succeeds = true;
        public static $rounds = array();
        public static $deleted_tournament = null;

        /** @var object[] Rows returned by get_all_registrations */
        public static $registrations = array();

        /** @var array<string, true> Named locks currently held, keyed by name */
        public static $held_locks = array();

        /** @var bool False simulates a database that rejects GET_LOCK */
        public static $has_named_locks = true;

        /** @var string Error that the last lock query left, as wpdb's last_error */
        public static $last_query_error = '';

        public static function reset() {
            self::$rows = array();
            self::$saved_registration = null;
            self::$insert_succeeds = true;
            self::$rounds = array();
            self::$deleted_tournament = null;
            self::$registrations = array();
            self::$held_locks = array();
            self::$has_named_locks = true;
            self::$last_query_error = '';
        }
    }

    class GTR_Database {
        public static function delete_tournament($slug) {
            GtrDatabaseStub::$deleted_tournament = $slug;
            return 1;
        }

        public static function email_exists($email, $tournament_slug = 'default', $exclude_id = null) {
            if (empty($email)) {
                return false;
            }
            $email_lc = strtolower($email);
            foreach (GtrDatabaseStub::$rows as $row) {
                if (strtolower($row['email']) !== $email_lc) continue;
                if ($row['tournament_slug'] !== $tournament_slug) continue;
                if ($exclude_id !== null && (int) $row['id'] === (int) $exclude_id) continue;
                return true;
            }
            return false;
        }

        public static function insert_registration($data) {
            GtrDatabaseStub::$saved_registration = $data;
            return GtrDatabaseStub::$insert_succeeds;
        }

        public static function update_registration($id, $data) {
            GtrDatabaseStub::$saved_registration = $data;
            return true;
        }

        public static function get_registration($id) {
            return (object) array('id' => $id, 'tournament_slug' => 'default');
        }

        public static function get_all_registrations($tournament_slug = null) {
            return GtrDatabaseStub::$registrations;
        }

        public static function get_tournament_rounds($tournament_slug) {
            return GtrDatabaseStub::$rounds[$tournament_slug] ?? 0;
        }

        public static function set_tournament_rounds($tournament_slug, $rounds) {
            GtrDatabaseStub::$rounds[$tournament_slug] = $rounds;
        }

        public static function is_tournament_archived($tournament_slug) {
            return false;
        }

        public static function is_tournament_locked($tournament_slug) {
            return false;
        }

        public const LOCK_ACQUIRED = 'acquired';
        public const LOCK_TIMED_OUT = 'timed_out';
        public const LOCK_UNAVAILABLE = 'unavailable';

        // A held lock can never be released while one test thread waits, so waiting always times out.
        public static function acquire_named_lock(string $name, int $wait_seconds): string {
            if (!GtrDatabaseStub::$has_named_locks) {
                return self::LOCK_UNAVAILABLE;
            }
            if (isset(GtrDatabaseStub::$held_locks[$name])) {
                return self::LOCK_TIMED_OUT;
            }
            GtrDatabaseStub::$held_locks[$name] = true;
            return self::LOCK_ACQUIRED;
        }

        public static function release_named_lock(string $name): void {
            unset(GtrDatabaseStub::$held_locks[$name]);
        }

        public static function last_query_error(): string {
            return GtrDatabaseStub::$last_query_error;
        }
    }
}

require_once __DIR__ . '/../includes/class-registration-validator.php';
require_once __DIR__ . '/../includes/class-form-handler.php';
require_once __DIR__ . '/../includes/class-admin-ajax.php';
require_once __DIR__ . '/../includes/class-admin.php';
