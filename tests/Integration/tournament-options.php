<?php
/**
 * Run on a disposable WordPress site with the plugin active:
 * wp eval-file wp-content/plugins/go-tournament-reg/tests/Integration/tournament-options.php
 */

if (!defined('WP_CLI') || !WP_CLI) {
    exit;
}

$slug = "O'Brien-" . wp_generate_uuid4();
$legacy = sanitize_key($slug);
$registration = array(
    'first_name' => 'Pat',
    'last_name' => 'Test',
    'player_strength' => '3d',
    'country' => 'GB',
    'email' => 'pat@example.com',
    'phone_number' => '123',
);

try {
    GTR_Database::insert_registration(array('tournament_slug' => $slug) + $registration);
    GTR_Database::set_tournament_rounds($legacy, 5);
    GTR_Database::set_tournament_locked($legacy, true);
    GTR_Database::set_tournament_archived($legacy, true);
    GTR_Database::set_tournament_final_count($legacy, 7);
    if (GTR_Database::get_tournament_rounds($slug) !== 0 || GTR_Database::is_tournament_locked($slug)
        || GTR_Database::is_tournament_archived($slug) || GTR_Database::get_tournament_final_count($slug) !== null) {
        throw new RuntimeException('The quoted ID inherited settings from an empty archived tournament.');
    }

    GTR_Database::insert_registration(array('tournament_slug' => $legacy) + $registration);
    if (GTR_Database::get_tournament_rounds($slug) !== 0 || GTR_Database::is_tournament_locked($slug)) {
        throw new RuntimeException('The quoted ID inherited settings from another registered tournament.');
    }

    GTR_Database::set_tournament_locked($slug, false);
    GTR_Database::copy_legacy_settings($slug);
    if (GTR_Database::get_tournament_rounds($slug) !== 5 || GTR_Database::is_tournament_locked($slug)
        || !GTR_Database::is_tournament_archived($slug) || GTR_Database::get_tournament_final_count($slug) !== 7) {
        throw new RuntimeException('The confirmed copy must restore only missing settings.');
    }

    GTR_Database::set_tournament_rounds($slug, 3);
    if (GTR_Database::get_tournament_rounds($slug) !== 3 || GTR_Database::get_tournament_rounds($legacy) !== 5) {
        throw new RuntimeException('Changing the quoted ID affected the other tournament.');
    }
    if (GTR_Database::delete_tournament($slug) !== 1 || in_array($slug, GTR_Database::get_all_tournaments(), true)
        || GTR_Database::get_registration_count($legacy) !== 1 || GTR_Database::get_tournament_rounds($legacy) !== 5) {
        throw new RuntimeException('Deletion did not isolate the quoted tournament.');
    }
} finally {
    GTR_Database::delete_tournament($slug);
    GTR_Database::delete_tournament($legacy);
}

WP_CLI::success('Quoted tournament IDs retain legacy settings and allow independent edits and deletion.');
