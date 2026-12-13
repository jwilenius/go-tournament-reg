<?php
/**
 * Admin-only AJAX handlers for Go Tournament Registration.
 */

if (!defined('ABSPATH')) {
    exit;
}

class GTR_Admin_Ajax {

    public function __construct() {
        add_action('wp_ajax_gtr_update_registration', array($this, 'handle_update_registration'));
    }

    /**
     * Handle an inline-edit save from the admin registrations table.
     *
     * Expects POST: id, nonce, first_name, last_name, player_strength, gor, country,
     * email, egd_number, phone_number, rounds (CSV string like "1,2,4").
     */
    public function handle_update_registration() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Insufficient permissions.'), 403);
        }

        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'gtr_update_registration')) {
            wp_send_json_error(array('message' => 'Security check failed.'), 403);
        }

        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if ($id <= 0) {
            wp_send_json_error(array('message' => 'Missing registration id.'), 400);
        }

        $existing = GTR_Database::get_registration($id);
        if (!$existing) {
            wp_send_json_error(array('message' => 'Registration not found.'), 404);
        }

        $tournament_slug = (string) $existing->tournament_slug;
        $tournament_rounds = GTR_Database::get_tournament_rounds($tournament_slug);

        // WordPress adds backslashes to $_POST; remove them before validating or storing.
        $form_input = wp_unslash($_POST);

        $rounds_csv = isset($form_input['rounds']) ? (string) $form_input['rounds'] : '';
        $rounds = GTR_Registration_Validator::parse_rounds_csv($rounds_csv);

        $input = array(
            'first_name' => isset($form_input['first_name']) ? sanitize_text_field($form_input['first_name']) : '',
            'last_name' => isset($form_input['last_name']) ? sanitize_text_field($form_input['last_name']) : '',
            'player_strength' => isset($form_input['player_strength']) ? sanitize_text_field($form_input['player_strength']) : '',
            'country' => isset($form_input['country']) ? sanitize_text_field($form_input['country']) : '',
            'email' => isset($form_input['email']) ? sanitize_email($form_input['email']) : '',
            'egd_number' => isset($form_input['egd_number']) ? sanitize_text_field($form_input['egd_number']) : '',
            'gor' => isset($form_input['gor']) ? sanitize_text_field($form_input['gor']) : '',
            'phone_number' => isset($form_input['phone_number']) ? sanitize_text_field($form_input['phone_number']) : '',
            'rounds' => $rounds,
        );

        $errors = GTR_Registration_Validator::validate($input, array(
            'tournament_slug' => $tournament_slug,
            'tournament_rounds' => $tournament_rounds,
            'exclude_id' => $id,
        ));

        if (!empty($errors)) {
            wp_send_json_error(array('errors' => $errors), 422);
        }

        $success = GTR_Database::update_registration($id, $input);
        if (!$success) {
            wp_send_json_error(array('message' => 'Failed to update registration.'), 500);
        }

        $row = GTR_Database::get_registration($id);
        wp_send_json_success(array('registration' => $row));
    }
}
