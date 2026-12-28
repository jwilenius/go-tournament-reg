<?php
/**
 * Form handler for Go Tournament Registration
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

class GTR_Form_Handler {

    public const RATE_COUNTED = 'counted';
    public const RATE_LIMITED = 'limited';
    public const RATE_LOCK_BUSY = 'lock_busy';

    // Per IP. The key prefixes name existing transients, so keep them.
    private const RATE_LIMITS = array(
        'registration' => array('key_prefix' => 'gtr_rate_', 'per_window' => 20, 'window_seconds' => 600),
        'EGD lookup' => array('key_prefix' => 'gtr_egd_rate_', 'per_window' => 10, 'window_seconds' => 60),
    );
    private const RATE_LOCK_WAIT_SECONDS = 2;
    private const LOCK_FAILURE_LOG_INTERVAL_SECONDS = 3600;

    // Rejected submissions render in the same request. Never cache contact details.
    private $form_state = array();

    public function get_form_state(string $tournament_slug): array {
        return $this->form_state[$tournament_slug] ?? array();
    }

    public static function registration_nonce_action(string $tournament_slug, int $rounds): string {
        return "gtr_registration_form:$tournament_slug:$rounds";
    }

    public function __construct() {
        add_action('init', array($this, 'handle_form_submission'));
        add_action('wp_ajax_gtr_egd_lookup', array($this, 'handle_egd_lookup'));
        add_action('wp_ajax_nopriv_gtr_egd_lookup', array($this, 'handle_egd_lookup'));
    }

    /**
     * Count one request from this IP against a limit in `RATE_LIMITS`, under a named lock.
     * @return string `RATE_COUNTED`, `RATE_LIMITED`, or `RATE_LOCK_BUSY` when the lock wait timed out.
     */
    private function count_request(string $rate_limit_name): string {
        $rate_limit = self::RATE_LIMITS[$rate_limit_name];
        $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
        $transient_key = $rate_limit['key_prefix'] . md5($ip);

        // Without the lock, parallel requests all read the same count and all pass.
        $lock = GTR_Database::acquire_named_lock($transient_key, self::RATE_LOCK_WAIT_SECONDS);
        if ($lock === GTR_Database::LOCK_TIMED_OUT) {
            return self::RATE_LOCK_BUSY;
        }
        if ($lock === GTR_Database::LOCK_UNAVAILABLE) {
            // Refusing here would break every request on databases without named locks.
            $this->log_unlocked_rate_limit($rate_limit_name, $rate_limit);
            return $this->increment_request_count($transient_key, $rate_limit);
        }

        try {
            return $this->increment_request_count($transient_key, $rate_limit);
        } finally {
            GTR_Database::release_named_lock($transient_key);
        }
    }

    /**
     * @return string `RATE_COUNTED`, or `RATE_LIMITED` with the count unchanged.
     */
    private function increment_request_count(string $transient_key, array $rate_limit): string {
        $attempts = get_transient($transient_key);
        if ($attempts !== false && $attempts >= $rate_limit['per_window']) {
            return self::RATE_LIMITED;
        }

        set_transient($transient_key, ($attempts ?: 0) + 1, $rate_limit['window_seconds']);
        return self::RATE_COUNTED;
    }

    // Databases without named locks fail on every request, so log each limit at most once per interval.
    private function log_unlocked_rate_limit(string $rate_limit_name, array $rate_limit): void {
        // Read it before get_transient runs a query of its own.
        $database_error = GTR_Database::last_query_error();
        $logged_key = $rate_limit['key_prefix'] . 'lock_failure_logged';
        if (get_transient($logged_key) !== false) {
            return;
        }

        set_transient($logged_key, 1, self::LOCK_FAILURE_LOG_INTERVAL_SECONDS);
        $cause = $database_error !== '' ? $database_error : 'none reported';
        error_log("Go Tournament Registration: GET_LOCK failed, so the $rate_limit_name rate limit runs without a lock. This message repeats at most once an hour. Database error: $cause");
    }

    /**
     * Handle form submission
     */
    public function handle_form_submission() {
        if (!isset($_POST['gtr_submit']) || !isset($_POST['gtr_nonce'])) {
            return;
        }

        // WordPress adds backslashes to $_POST; remove them before validating or storing.
        $form_input = wp_unslash($_POST);
        $slug = $form_input['tournament_slug'] ?? 'default';
        $rounds = $form_input['tournament_rounds'] ?? '0';
        if (!is_string($slug) || !is_string($rounds) || !preg_match('/^[0-9]+$/D', $rounds) || (int) $rounds > 20) {
            wp_die('Invalid tournament settings.');
        }

        $tournament_rounds = (int) $rounds;
        $action = self::registration_nonce_action($slug, $tournament_rounds);
        if (!wp_verify_nonce($form_input['gtr_nonce'], $action)) {
            wp_die('Security check failed. Reload the registration page and try again.');
        }
        if ($tournament_rounds === 0) {
            unset($form_input['rounds']);
        }

        // Refuse submissions when the tournament has been locked or archived.
        // Archive is a stricter state but also implies the form is closed.
        $tournament_slug = sanitize_text_field($slug);
        if (GTR_Database::is_tournament_archived($tournament_slug)) {
            $this->form_state[$tournament_slug]['errors'] = array('archived' => 'This tournament has ended; registration is closed.');
            return;
        }
        if (GTR_Database::is_tournament_locked($tournament_slug)) {
            $this->form_state[$tournament_slug]['errors'] = array('locked' => 'Registration for this tournament is currently locked.');
            return;
        }

        $rate_limit = $this->count_request('registration');
        if ($rate_limit === self::RATE_LIMITED) {
            $this->form_state[$tournament_slug]['errors'] = array('rate_limit' => 'Too many submissions. Please try again later.');
            return;
        }
        if ($rate_limit === self::RATE_LOCK_BUSY) {
            $this->keep_rejected_form($tournament_slug, $form_input, array('busy' => 'The server is busy. Please submit the form again.'));
            return;
        }

        $errors = $this->validate_form_data($form_input, $tournament_slug, $tournament_rounds);
        if (empty($errors) && !GTR_Database::insert_registration($form_input)) {
            $errors['database'] = 'Failed to save registration. Please try again.';
        }

        if (!empty($errors)) {
            $this->keep_rejected_form($tournament_slug, $form_input, $errors);
            return;
        }

        if ($tournament_rounds > 0) {
            GTR_Database::set_tournament_rounds($tournament_slug, $tournament_rounds);
        }

        $receipt = wp_generate_uuid4();
        set_transient('gtr_form_success_' . $receipt, $tournament_slug, 45);
        $redirect_url = esc_url_raw($form_input['gtr_redirect_url'] ?? '');
        if (empty($redirect_url) || !wp_validate_redirect($redirect_url, false)) {
            $referer = wp_get_referer();
            $redirect_url = ($referer && wp_validate_redirect($referer, false)) ? $referer : home_url();
        }
        wp_redirect(add_query_arg('registered', $receipt, $redirect_url) . '#gtr-participants');
        exit;
    }

    /**
     * Show the errors with the form refilled, so the player can submit again without retyping.
     */
    private function keep_rejected_form(string $tournament_slug, array $form_input, array $errors): void {
        nocache_headers();
        $this->form_state[$tournament_slug]['errors'] = $errors;
        $this->form_state[$tournament_slug]['data'] = array(
            'first_name' => sanitize_text_field($form_input['first_name'] ?? ''),
            'last_name' => sanitize_text_field($form_input['last_name'] ?? ''),
            'player_strength' => sanitize_text_field($form_input['player_strength'] ?? ''),
            'country' => sanitize_text_field($form_input['country'] ?? ''),
            'email' => sanitize_email($form_input['email'] ?? ''),
            'egd_number' => sanitize_text_field($form_input['egd_number'] ?? ''),
            'gor' => !empty($form_input['gor']) && is_numeric($form_input['gor']) ? intval($form_input['gor']) : '',
            'phone_number' => sanitize_text_field($form_input['phone_number'] ?? ''),
            'rounds' => isset($form_input['rounds']) ? array_map('intval', (array) $form_input['rounds']) : array(),
        );
    }

    /**
     * Validate form data (public form submission).
     *
     * Normalizes $_POST into the shape the shared validator expects, then delegates.
     */
    private function validate_form_data($data, string $tournament_slug, int $tournament_rounds) {
        $rounds = array();
        if (isset($data['rounds'])) {
            $rounds = array_values(array_filter(array_map('intval', (array) $data['rounds'])));
        }

        $normalized = array(
            'first_name' => sanitize_text_field($data['first_name'] ?? ''),
            'last_name' => sanitize_text_field($data['last_name'] ?? ''),
            'player_strength' => $data['player_strength'] ?? '',
            'country' => $data['country'] ?? '',
            'email' => $data['email'] ?? '',
            'phone_number' => sanitize_text_field($data['phone_number'] ?? ''),
            'egd_number' => $data['egd_number'] ?? '',
            'rounds' => $rounds,
        );

        $options = array(
            'tournament_slug' => $tournament_slug,
            'tournament_rounds' => $tournament_rounds,
            'exclude_id' => null,
        );

        return GTR_Registration_Validator::validate($normalized, $options);
    }

    /**
     * Handle EGD lookup AJAX request
     */
    public function handle_egd_lookup() {
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'gtr_egd_lookup')) {
            wp_send_json_error(array('message' => 'Security check failed'), 403);
        }

        // A lock timeout is refused here too, as a lost lookup costs only a retry.
        if ($this->count_request('EGD lookup') !== self::RATE_COUNTED) {
            wp_send_json_error(array('message' => 'Too many requests. Please wait a moment.'), 429);
        }

        $first_name = isset($_POST['first_name']) ? $this->sanitize_egd_input($_POST['first_name']) : '';
        $last_name = isset($_POST['last_name']) ? $this->sanitize_egd_input($_POST['last_name']) : '';
        $country = isset($_POST['country']) ? $this->sanitize_country_code($_POST['country']) : '';

        if (empty($first_name) && empty($last_name) && empty($country)) {
            wp_send_json_error(array('message' => 'Please enter at least a name or select a country.'), 400);
        }

        $result = $this->lookup_with_fallback($last_name, $first_name, $country);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()), 500);
        }

        wp_send_json_success($result);
    }

    /**
     * Run the EGD lookup cascade for a name pair.
     *
     * EGD currently does loose prefix matching on the raw UTF-8 query bytes,
     * so a query like "?lastname=Ström" returns whatever happens to share a
     * leading-byte prefix ("Strmiska", etc.) — not real "Ström" people. Real
     * matches live only under the fold-form spellings ("Strom", "Stroem").
     * EGD also stores both fold conventions in production ("Lindstrom" and
     * "Lindstroem" are real Swedish surnames for different players), so the
     * only reliable answer is the union of all variants.
     *
     * Stages:
     *  1. Union of three queries: as-entered, simple fold (Å→A, ö→o, ü→u,
     *     é→e), and double-letter fold (Å→Aa, ö→oe, ü→ue, é→e). Deduped by
     *     PIN. Duplicate queries (e.g. plain ASCII input where all three
     *     reduce to the same string) are skipped.
     *  2. If 1 returns nothing, retry the same union using the first segment
     *     of each compound name ("Ågren-Thué" → "Ågren") to handle hyphenated
     *     or spaced surnames whose EGD record stores only one part.
     *
     * @return array|WP_Error EGD result payload, or a WP_Error from the
     *                        underlying HTTP/JSON layer if a query failed.
     */
    private function lookup_with_fallback($last_name, $first_name, $country) {
        $full = $this->fetch_union($last_name, $first_name, $country);
        if (is_wp_error($full) || !empty($full['players'])) {
            return $full;
        }

        $segment_last = $this->first_name_segment($last_name);
        $segment_first = $this->first_name_segment($first_name);
        if ($segment_last === $last_name && $segment_first === $first_name) {
            return $full;
        }

        $segment = $this->fetch_union($segment_last, $segment_first, $country);
        if (is_wp_error($segment) || !empty($segment['players'])) {
            return $segment;
        }
        return $full;
    }

    /**
     * Query EGD with as-entered + both fold variants and return the merged
     * union, deduped by Pin_Player. Variants that collapse to the same query
     * are issued only once.
     *
     * @return array|WP_Error
     */
    private function fetch_union($last_name, $first_name, $country) {
        $variants = array(
            array($last_name, $first_name),
            array($this->transliterate_simple($last_name), $this->transliterate_simple($first_name)),
            array($this->transliterate_double($last_name), $this->transliterate_double($first_name)),
        );

        $results = array();
        $seen_keys = array();
        foreach ($variants as $variant) {
            list($last, $first) = $variant;
            $key = $last . "\0" . $first;
            if (isset($seen_keys[$key])) {
                continue;
            }
            $seen_keys[$key] = true;

            $attempt = $this->fetch_egd_players($last, $first, $country);
            if (is_wp_error($attempt)) {
                return $attempt;
            }
            $results[] = $attempt;
        }

        return $this->merge_egd_results($results);
    }

    /**
     * Merge several EGD result payloads into one, deduplicating players by
     * Pin_Player. The merged list is capped at 10 to match the per-query cap;
     * if any source query overflowed, has_more is set and its search_url is
     * carried through so the user can click out to the EGD website.
     */
    private function merge_egd_results($results) {
        $players = array();
        $seen_pins = array();
        $has_more = false;
        $search_url = '';
        $total = 0;

        foreach ($results as $result) {
            if (!is_array($result)) {
                continue;
            }
            $total += isset($result['total']) ? (int) $result['total'] : 0;
            if (!empty($result['has_more'])) {
                $has_more = true;
                if (empty($search_url) && !empty($result['search_url'])) {
                    $search_url = $result['search_url'];
                }
            }
            $source_players = isset($result['players']) ? $result['players'] : array();
            foreach ($source_players as $player) {
                $pin = isset($player['pin']) ? $player['pin'] : '';
                if ($pin !== '' && isset($seen_pins[$pin])) {
                    continue;
                }
                if ($pin !== '') {
                    $seen_pins[$pin] = true;
                }
                $players[] = $player;
                if (count($players) >= 10) {
                    break 2;
                }
            }
        }

        return array(
            'players' => $players,
            'total' => $total,
            'has_more' => $has_more,
            'search_url' => $search_url,
        );
    }

    /**
     * Simple accent fold (Å→A, Ö→O, Ü→U, é→e, ø→o). Matches the EGD records
     * where users entered names without any expansion (e.g. "Lindstrom",
     * "Soderberg", "Agren_Thune").
     */
    private function transliterate_simple($name) {
        if ($name === '' || $name === null) {
            return $name;
        }
        if (function_exists('remove_accents')) {
            return remove_accents($name);
        }
        return $name;
    }

    /**
     * Double-letter fold for vowels that take an umlaut/ring/slash, matching
     * the German and Scandinavian conventions stored in EGD for names like
     * "Mueller", "Lindstroem", "Aagren". Acute accents (é, á, í, …) still fold
     * to their plain letter — confirmed against EGD's "Thune" record.
     */
    private function transliterate_double($name) {
        if ($name === '' || $name === null) {
            return $name;
        }
        $map = array(
            'Å' => 'Aa', 'å' => 'aa',
            'Ä' => 'Ae', 'ä' => 'ae',
            'Ö' => 'Oe', 'ö' => 'oe',
            'Ø' => 'Oe', 'ø' => 'oe',
            'Ü' => 'Ue', 'ü' => 'ue',
            'ß' => 'ss',
        );
        $expanded = strtr($name, $map);
        // Fold any remaining accents (acutes, graves, carons, tildes) the simple way.
        return $this->transliterate_simple($expanded);
    }

    /**
     * Return the first segment of a compound name, splitting on spaces or hyphens.
     * Used to broaden EGD lookups when the full compound form yields no matches
     * (e.g. "Ågren-Thué" or "Ågren Thué" → "Ågren").
     */
    private function first_name_segment($name) {
        if ($name === '' || $name === null) {
            return $name;
        }
        $parts = preg_split('/[\s\-]+/u', $name, 2);
        if (!is_array($parts) || $parts[0] === '') {
            return $name;
        }
        return $parts[0];
    }

    /**
     * Sanitize input for EGD API (allow Unicode letters, spaces, hyphens, apostrophes)
     */
    private function sanitize_egd_input($input) {
        $sanitized = sanitize_text_field($input);
        $sanitized = preg_replace('/[\r\n\t\x00-\x1F\x7F]/u', ' ', $sanitized);
        // EGD stores some surnames with underscores (e.g. "Agren_Thune"), so keep them.
        $sanitized = preg_replace('/[^\p{L}\s\-\'_]/u', '', $sanitized);
        $sanitized = preg_replace('/\s+/', ' ', $sanitized);
        return trim($sanitized);
    }

    /**
     * Sanitize and validate country code
     */
    private function sanitize_country_code($code) {
        $code = strtoupper(sanitize_text_field($code));
        $valid_countries = array_keys(self::get_country_list());
        return in_array($code, $valid_countries, true) ? $code : '';
    }

    /**
     * Fetch players from EGD API
     */
    private function fetch_egd_players($last_name, $first_name, $country) {
        $base_url = 'https://www.europeangodatabase.eu/EGD/GetPlayerDataByData.php';

        $params = array();
        if (!empty($last_name)) {
            $params['lastname'] = $last_name;
        }
        if (!empty($first_name)) {
            $params['name'] = $first_name;
        }
        if (!empty($country)) {
            $params['country_code'] = $country;
        }

        $url = add_query_arg($params, $base_url);

        $response = wp_remote_get($url, array(
            'timeout' => 10,
            'sslverify' => true,
        ));

        if (is_wp_error($response)) {
            return new WP_Error('egd_request_failed', 'Failed to connect to EGD database.');
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return new WP_Error('egd_invalid_response', 'Invalid response from EGD database.');
        }

        if (isset($data['retcode']) && $data['retcode'] === 'Ok' && empty($data['players'])) {
            return array(
                'players' => array(),
                'total' => 0,
                'search_url' => $this->get_egd_search_url($last_name, $first_name, $country),
            );
        }

        $players = isset($data['players']) ? $data['players'] : array();
        $total = count($players);
        $processed = array();
        $limit = ($total >= 10) ? 9 : $total;

        for ($i = 0; $i < $limit; $i++) {
            $player = $players[$i];
            $processed[] = array(
                'pin' => isset($player['Pin_Player']) ? sanitize_text_field($player['Pin_Player']) : '',
                'first_name' => isset($player['Name']) ? sanitize_text_field($player['Name']) : '',
                'last_name' => isset($player['Last_Name']) ? sanitize_text_field($player['Last_Name']) : '',
                'country' => isset($player['Country_Code']) ? sanitize_text_field($player['Country_Code']) : '',
                'club' => isset($player['Club_Name']) ? sanitize_text_field($player['Club_Name']) : '',
                'gor' => isset($player['Gor']) ? intval($player['Gor']) : 0,
                'strength' => isset($player['Grade']) ? sanitize_text_field($player['Grade']) : $this->gor_to_strength(isset($player['Gor']) ? intval($player['Gor']) : 0),
            );
        }

        return array(
            'players' => $processed,
            'total' => $total,
            'has_more' => $total >= 10,
            'search_url' => ($total >= 10) ? $this->get_egd_search_url($last_name, $first_name, $country) : '',
        );
    }

    /**
     * Convert GoR rating to kyu/dan strength format
     */
    private function gor_to_strength($gor) {
        if ($gor >= 2100) {
            $dan = floor(($gor - 2000) / 100);
            $dan = min(9, $dan);
            return $dan . 'd';
        } else {
            $kyu = floor((2100 - $gor) / 100);
            $kyu = max(1, min(30, $kyu));
            return $kyu . 'k';
        }
    }

    /**
     * Generate EGD website search URL for fallback
     */
    private function get_egd_search_url($last_name, $first_name, $country) {
        $base_url = 'https://www.europeangodatabase.eu/EGD/Find_Player.php';
        $params = array();

        if (!empty($last_name)) {
            $params['lastname'] = $last_name;
        }
        if (!empty($first_name)) {
            $params['name'] = $first_name;
        }
        if (!empty($country)) {
            $params['country_code'] = $country;
        }

        return add_query_arg($params, $base_url);
    }

    /**
     * Get ISO country list
     */
    public static function get_country_list() {
        return array(
            'AF' => 'Afghanistan',
            'AL' => 'Albania',
            'DZ' => 'Algeria',
            'AR' => 'Argentina',
            'AM' => 'Armenia',
            'AU' => 'Australia',
            'AT' => 'Austria',
            'AZ' => 'Azerbaijan',
            'BD' => 'Bangladesh',
            'BY' => 'Belarus',
            'BE' => 'Belgium',
            'BA' => 'Bosnia and Herzegovina',
            'BR' => 'Brazil',
            'BG' => 'Bulgaria',
            'CA' => 'Canada',
            'CL' => 'Chile',
            'CN' => 'China',
            'CO' => 'Colombia',
            'HR' => 'Croatia',
            'CU' => 'Cuba',
            'CY' => 'Cyprus',
            'CZ' => 'Czech Republic',
            'DK' => 'Denmark',
            'EG' => 'Egypt',
            'EE' => 'Estonia',
            'FI' => 'Finland',
            'FR' => 'France',
            'GE' => 'Georgia',
            'DE' => 'Germany',
            'GR' => 'Greece',
            'HK' => 'Hong Kong',
            'HU' => 'Hungary',
            'IS' => 'Iceland',
            'IN' => 'India',
            'ID' => 'Indonesia',
            'IR' => 'Iran',
            'IQ' => 'Iraq',
            'IE' => 'Ireland',
            'IL' => 'Israel',
            'IT' => 'Italy',
            'JP' => 'Japan',
            'KZ' => 'Kazakhstan',
            'KR' => 'Korea, Republic of',
            'KP' => 'Korea, Democratic People\'s Republic of',
            'LV' => 'Latvia',
            'LT' => 'Lithuania',
            'LU' => 'Luxembourg',
            'MY' => 'Malaysia',
            'MX' => 'Mexico',
            'MD' => 'Moldova',
            'MN' => 'Mongolia',
            'NL' => 'Netherlands',
            'NZ' => 'New Zealand',
            'NO' => 'Norway',
            'PK' => 'Pakistan',
            'PH' => 'Philippines',
            'PL' => 'Poland',
            'PT' => 'Portugal',
            'RO' => 'Romania',
            'RU' => 'Russian Federation',
            'RS' => 'Serbia',
            'SG' => 'Singapore',
            'SK' => 'Slovakia',
            'SI' => 'Slovenia',
            'ZA' => 'South Africa',
            'ES' => 'Spain',
            'SE' => 'Sweden',
            'CH' => 'Switzerland',
            'TW' => 'Taiwan',
            'TH' => 'Thailand',
            'TR' => 'Turkey',
            'UA' => 'Ukraine',
            'GB' => 'United Kingdom',
            'US' => 'United States',
            'UZ' => 'Uzbekistan',
            'VN' => 'Vietnam',
        );
    }
}
