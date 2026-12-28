<?php
/**
 * Database operations for Go Tournament Registration
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

class GTR_Database {

    private const TOURNAMENT_OPTION_PREFIXES = array(
        'gtr_tournament_final_count_',
        'gtr_tournament_archived_',
        'gtr_tournament_locked_',
        'gtr_tournament_rounds_',
    );

    public const LOCK_ACQUIRED = 'acquired';
    public const LOCK_TIMED_OUT = 'timed_out';
    public const LOCK_UNAVAILABLE = 'unavailable';

    /**
     * Create the registrations table
     */
    public static function create_table() {
        global $wpdb;

        $table_name = $wpdb->prefix . GTR_TABLE_NAME;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            tournament_slug varchar(50) NOT NULL DEFAULT 'default',
            first_name varchar(30) NOT NULL,
            last_name varchar(30) NOT NULL,
            player_strength varchar(4) NOT NULL,
            country varchar(2) NOT NULL,
            email varchar(100) NOT NULL,
            egd_number varchar(20) DEFAULT NULL,
            gor int DEFAULT NULL,
            phone_number varchar(20) NOT NULL,
            rounds varchar(100) DEFAULT NULL,
            registration_date datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
            PRIMARY KEY  (id),
            KEY tournament_slug (tournament_slug)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }

    /**
     * Insert a new registration
     */
    public static function insert_registration($data) {
        global $wpdb;

        $table_name = $wpdb->prefix . GTR_TABLE_NAME;

        // Sanitize rounds - only allow comma-separated numbers
        $rounds = null;
        if (!empty($data['rounds']) && is_array($data['rounds'])) {
            $valid_rounds = array_filter(array_map('intval', $data['rounds']), function($r) {
                return $r > 0 && $r <= 20;
            });
            if (!empty($valid_rounds)) {
                sort($valid_rounds);
                $rounds = implode(',', $valid_rounds);
            }
        }

        // Sanitize GoR - must be a positive integer or null
        $gor = null;
        if (!empty($data['gor']) && is_numeric($data['gor'])) {
            $gor = max(0, intval($data['gor']));
        }

        $result = $wpdb->insert(
            $table_name,
            array(
                'tournament_slug' => sanitize_text_field($data['tournament_slug'] ?? 'default'),
                'first_name' => sanitize_text_field($data['first_name']),
                'last_name' => sanitize_text_field($data['last_name']),
                'player_strength' => sanitize_text_field($data['player_strength']),
                'country' => sanitize_text_field($data['country']),
                'email' => sanitize_email($data['email']),
                'egd_number' => !empty($data['egd_number']) ? sanitize_text_field($data['egd_number']) : null,
                'gor' => $gor,
                'phone_number' => sanitize_text_field($data['phone_number']),
                'rounds' => $rounds,
            ),
            array('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s')
        );

        return $result !== false;
    }

    /**
     * Update an existing registration.
     *
     * Only editable fields are written. `id`, `tournament_slug`, and `registration_date`
     * are never touched here.
     *
     * @param int $id Registration id
     * @param array $data Same shape as insert_registration (rounds may be an array of ints)
     * @return bool
     */
    public static function update_registration($id, $data) {
        global $wpdb;

        $table_name = $wpdb->prefix . GTR_TABLE_NAME;

        $rounds = null;
        if (!empty($data['rounds']) && is_array($data['rounds'])) {
            $valid_rounds = array_filter(array_map('intval', $data['rounds']), function ($r) {
                return $r > 0 && $r <= 20;
            });
            if (!empty($valid_rounds)) {
                sort($valid_rounds);
                $rounds = implode(',', $valid_rounds);
            }
        }

        $gor = null;
        if (isset($data['gor']) && $data['gor'] !== '' && is_numeric($data['gor'])) {
            $gor = max(0, intval($data['gor']));
        }

        $result = $wpdb->update(
            $table_name,
            array(
                'first_name' => sanitize_text_field($data['first_name']),
                'last_name' => sanitize_text_field($data['last_name']),
                'player_strength' => sanitize_text_field($data['player_strength']),
                'country' => sanitize_text_field($data['country']),
                'email' => sanitize_email($data['email']),
                'egd_number' => !empty($data['egd_number']) ? sanitize_text_field($data['egd_number']) : null,
                'gor' => $gor,
                'phone_number' => sanitize_text_field($data['phone_number']),
                'rounds' => $rounds,
            ),
            array('id' => (int) $id),
            array('%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s'),
            array('%d')
        );

        return $result !== false;
    }

    /**
     * Fetch a single registration by id, or null if not found.
     */
    public static function get_registration($id) {
        global $wpdb;

        $table_name = $wpdb->prefix . GTR_TABLE_NAME;

        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM $table_name WHERE id = %d", (int) $id)
        );

        return $row ?: null;
    }

    /**
     * Get all registrations
     * @param string|null $tournament_slug Filter by tournament (null = all tournaments)
     */
    public static function get_all_registrations($tournament_slug = null) {
        global $wpdb;

        $table_name = $wpdb->prefix . GTR_TABLE_NAME;

        if ($tournament_slug !== null) {
            return $wpdb->get_results(
                $wpdb->prepare("SELECT * FROM $table_name WHERE tournament_slug = %s ORDER BY id DESC", $tournament_slug)
            );
        }

        return $wpdb->get_results("SELECT * FROM $table_name ORDER BY id DESC");
    }

    /**
     * Get registrations for display (sorted by player strength)
     * @param string $tournament_slug Filter by tournament
     */
    public static function get_sorted_registrations($tournament_slug = 'default') {
        global $wpdb;

        $table_name = $wpdb->prefix . GTR_TABLE_NAME;
        $results = $wpdb->get_results(
            $wpdb->prepare("SELECT first_name, last_name, player_strength, gor, country FROM $table_name WHERE tournament_slug = %s", $tournament_slug)
        );

        // Sort using custom logic
        usort($results, array('GTR_Database', 'compare_player_strength'));

        return $results;
    }

    /**
     * Custom comparison function for player strength
     * Kyu: 30k to 1k (high to low number)
     * Dan: 1d to 9d (low to high number)
     * Dan ranks higher than kyu
     */
    public static function compare_player_strength($a, $b) {
        $strength_a = $a->player_strength;
        $strength_b = $b->player_strength;

        // Parse strength values
        preg_match('/(\d+)([kd])/i', $strength_a, $matches_a);
        preg_match('/(\d+)([kd])/i', $strength_b, $matches_b);

        $num_a = (int)$matches_a[1];
        $type_a = strtolower($matches_a[2]);

        $num_b = (int)$matches_b[1];
        $type_b = strtolower($matches_b[2]);

        // Dan is better than kyu
        if ($type_a === 'd' && $type_b === 'k') {
            return -1;
        }
        if ($type_a === 'k' && $type_b === 'd') {
            return 1;
        }

        // Both are dan: higher number is stronger (9d > 1d), so sort descending
        if ($type_a === 'd' && $type_b === 'd') {
            return $num_b - $num_a;
        }

        // Both are kyu: lower number is stronger (1k > 30k), so sort ascending
        if ($type_a === 'k' && $type_b === 'k') {
            return $num_a - $num_b;
        }

        return 0;
    }

    /**
     * Check if EGD number already exists in a tournament
     * @param string $egd_number The EGD number to check
     * @param string $tournament_slug The tournament to check within
     */
    public static function egd_number_exists($egd_number, $tournament_slug = 'default') {
        if (empty($egd_number)) {
            return false;
        }

        global $wpdb;

        $table_name = $wpdb->prefix . GTR_TABLE_NAME;

        $count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM $table_name WHERE egd_number = %s AND tournament_slug = %s",
                $egd_number,
                $tournament_slug
            )
        );

        return $count > 0;
    }

    /**
     * Check if email already exists in a tournament
     * @param string $email The email to check
     * @param string $tournament_slug The tournament to check within
     * @param int|null $exclude_id Optionally skip this registration id (used when editing a row)
     */
    public static function email_exists($email, $tournament_slug = 'default', $exclude_id = null) {
        if (empty($email)) {
            return false;
        }

        global $wpdb;

        $table_name = $wpdb->prefix . GTR_TABLE_NAME;

        if ($exclude_id !== null) {
            $count = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM $table_name WHERE email = %s AND tournament_slug = %s AND id <> %d",
                    $email,
                    $tournament_slug,
                    (int) $exclude_id
                )
            );
        } else {
            $count = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM $table_name WHERE email = %s AND tournament_slug = %s",
                    $email,
                    $tournament_slug
                )
            );
        }

        return $count > 0;
    }

    /**
     * Delete a registration by ID
     */
    public static function delete_registration($id) {
        global $wpdb;

        $table_name = $wpdb->prefix . GTR_TABLE_NAME;

        return $wpdb->delete(
            $table_name,
            array('id' => $id),
            array('%d')
        );
    }

    /**
     * Get registration count
     * @param string|null $tournament_slug Filter by tournament (null = all tournaments)
     */
    public static function get_registration_count($tournament_slug = null) {
        global $wpdb;

        $table_name = $wpdb->prefix . GTR_TABLE_NAME;

        if ($tournament_slug !== null) {
            return (int) $wpdb->get_var(
                $wpdb->prepare("SELECT COUNT(*) FROM $table_name WHERE tournament_slug = %s", $tournament_slug)
            );
        }

        return (int) $wpdb->get_var("SELECT COUNT(*) FROM $table_name");
    }

    /**
     * Delete all registrations for a tournament
     * @param string $tournament_slug The tournament to delete
     */
    public static function delete_all_by_tournament($tournament_slug) {
        global $wpdb;

        $table_name = $wpdb->prefix . GTR_TABLE_NAME;

        return $wpdb->delete(
            $table_name,
            array('tournament_slug' => $tournament_slug),
            array('%s')
        );
    }

    /**
     * Get all known tournament slugs — the union of slugs that have at least
     * one registration AND slugs that only exist as metadata (rounds, lock,
     * archive, final-count options). The metadata side lets archived or
     * emptied tournaments stay visible in the admin list after their
     * registrations have been removed.
     */
    public static function get_all_tournaments() {
        global $wpdb;

        $table_name = $wpdb->prefix . GTR_TABLE_NAME;
        $from_registrations = $wpdb->get_col("SELECT DISTINCT tournament_slug FROM $table_name");

        // Pull slugs out of any gtr_tournament_*_<slug> option name. The order
        // of the alternation defines the order each prefix is stripped, so
        // longer prefixes go first to avoid leaving a residual fragment.
        $option_rows = $wpdb->get_col(
            "SELECT option_name FROM $wpdb->options
             WHERE option_name LIKE 'gtr_tournament_%'"
        );
        $from_options = array();
        foreach ($option_rows as $option_name) {
            foreach (self::TOURNAMENT_OPTION_PREFIXES as $prefix) {
                if (strpos($option_name, $prefix) === 0) {
                    $slug = substr($option_name, strlen($prefix));
                    if ($slug !== '') {
                        $from_options[] = $slug;
                    }
                    break;
                }
            }
        }

        $all = array_unique(array_merge((array) $from_registrations, $from_options));
        sort($all);
        return $all;
    }

    private static function tournament_key(string $slug): string {
        // Legacy registrations can contain quotes. Stripping them would target another tournament's options.
        return strpbrk($slug, "'\"\\") === false ? sanitize_key($slug) : $slug;
    }

    public static function missing_legacy_settings(string $slug): array {
        $legacy_key = sanitize_key($slug);
        $key = self::tournament_key($slug);
        if ($legacy_key === $key) {
            return array();
        }

        $missing = array();
        foreach (self::TOURNAMENT_OPTION_PREFIXES as $prefix) {
            $value = get_option($prefix . $legacy_key);
            if ($value !== false && get_option($prefix . $key) === false) {
                $missing[$prefix] = (int) $value;
            }
        }
        return $missing;
    }

    public static function copy_legacy_settings(string $slug): void {
        // An empty archived tournament may still own the old keys. Copy only on admin confirmation.
        foreach (self::missing_legacy_settings($slug) as $prefix => $value) {
            add_option($prefix . self::tournament_key($slug), $value);
        }
    }

    /**
     * Store the number of rounds for a tournament
     * @param string $tournament_slug Tournament identifier
     * @param int $rounds Number of rounds
     */
    public static function set_tournament_rounds($tournament_slug, $rounds) {
        $rounds = max(0, intval($rounds));
        if ($rounds > 0) {
            update_option('gtr_tournament_rounds_' . self::tournament_key($tournament_slug), $rounds);
        }
    }

    /**
     * Get the number of rounds for a tournament
     * @param string $tournament_slug Tournament identifier
     * @return int Number of rounds (0 if not set)
     */
    public static function get_tournament_rounds($tournament_slug) {
        return intval(get_option('gtr_tournament_rounds_' . self::tournament_key($tournament_slug), 0));
    }

    /**
     * Remove all trace of a tournament: registrations and every
     * per-tournament option key. Irreversible. Use the admin "Delete
     * Tournament" action which gates this behind a typed-slug confirmation.
     *
     * @return int Number of registration rows removed.
     */
    public static function delete_tournament($tournament_slug) {
        $removed = self::delete_all_by_tournament($tournament_slug);
        $key = self::tournament_key($tournament_slug);
        foreach (self::TOURNAMENT_OPTION_PREFIXES as $prefix) {
            delete_option($prefix . $key);
        }
        return (int) $removed;
    }

    /**
     * Set the locked flag for a tournament. When locked, new public
     * registrations are refused.
     */
    public static function set_tournament_locked($tournament_slug, $locked) {
        update_option(
            'gtr_tournament_locked_' . self::tournament_key($tournament_slug),
            $locked ? 1 : 0
        );
    }

    /**
     * @return bool True if the tournament has been locked by an admin.
     */
    public static function is_tournament_locked($tournament_slug) {
        return (bool) get_option('gtr_tournament_locked_' . self::tournament_key($tournament_slug), 0);
    }

    /**
     * Set the archived flag for a tournament. Archived implies locked at the
     * submission gate; in addition, the public participant list is hidden
     * and an "ended" banner is shown.
     */
    public static function set_tournament_archived($tournament_slug, $archived) {
        update_option(
            'gtr_tournament_archived_' . self::tournament_key($tournament_slug),
            $archived ? 1 : 0
        );
    }

    /**
     * @return bool True if the tournament has been archived by an admin.
     */
    public static function is_tournament_archived($tournament_slug) {
        return (bool) get_option('gtr_tournament_archived_' . self::tournament_key($tournament_slug), 0);
    }

    /**
     * Snapshot the number of participants at the moment a tournament is
     * archived, so the "ended with N participants" banner survives later
     * "Delete All Registrations" actions.
     */
    public static function set_tournament_final_count($tournament_slug, $count) {
        update_option(
            'gtr_tournament_final_count_' . self::tournament_key($tournament_slug),
            max(0, intval($count))
        );
    }

    /**
     * @return int|null Snapshot count if one was recorded, otherwise null.
     *                  Callers should fall back to the live registration
     *                  count when this returns null.
     */
    public static function get_tournament_final_count($tournament_slug) {
        $value = get_option('gtr_tournament_final_count_' . self::tournament_key($tournament_slug), null);
        return $value === null || $value === false ? null : intval($value);
    }

    /**
     * Take a MySQL named lock for this site, waiting up to `$wait_seconds`
     * for another connection to release it. The lock ends with the
     * connection if `release_named_lock` is never called.
     *
     * @return string `LOCK_ACQUIRED`, `LOCK_TIMED_OUT`, or `LOCK_UNAVAILABLE`
     *                when the database rejects `GET_LOCK`, as Galera clusters
     *                and the SQLite drop-in do. wpdb does not log the error;
     *                `last_query_error` returns it.
     */
    public static function acquire_named_lock(string $name, int $wait_seconds): string {
        global $wpdb;

        // With WP_DEBUG_DISPLAY on, a printed error breaks the redirect or JSON reply that follows.
        $were_errors_suppressed = $wpdb->suppress_errors();
        $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', self::site_lock_name($name), $wait_seconds));
        $wpdb->suppress_errors($were_errors_suppressed);
        if ($result === '1') {
            return self::LOCK_ACQUIRED;
        }
        if ($result === '0') {
            return self::LOCK_TIMED_OUT;
        }
        return self::LOCK_UNAVAILABLE;
    }

    public static function release_named_lock(string $name): void {
        global $wpdb;

        $were_errors_suppressed = $wpdb->suppress_errors();
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::site_lock_name($name)));
        $wpdb->suppress_errors($were_errors_suppressed);
        if ($wpdb->last_error !== '') {
            error_log("Go Tournament Registration: RELEASE_LOCK failed, so the lock stays until the database connection closes. Database error: $wpdb->last_error");
        }
    }

    public static function last_query_error(): string {
        global $wpdb;

        return $wpdb->last_error;
    }

    /**
     * Named locks are shared by every database on the MySQL server. Separate
     * installs mostly keep the `wp_` prefix, so the name needs both the
     * database and the prefix. The hash keeps it within MySQL's 64 characters.
     */
    private static function site_lock_name(string $name): string {
        global $wpdb;

        return 'gtr_' . md5(DB_NAME . '|' . $wpdb->prefix . '|' . $name);
    }
}
