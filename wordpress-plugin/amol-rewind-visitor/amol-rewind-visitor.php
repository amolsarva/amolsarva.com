<?php
/**
 * Plugin Name: Amol 2026 Visitor Registry
 * Description: Private, email-only visitor notes for the 2026 lookback.
 * Version: 1.0.0
 * Author: Amol Sarva
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('rest_api_init', function () {
    register_rest_route('amol-rewind/v1', '/sign', array(
        'methods' => 'POST',
        'callback' => 'amol_rewind_sign',
        'permission_callback' => '__return_true',
    ));
});

function amol_rewind_sign(WP_REST_Request $request) {
    $origin = isset($_SERVER['HTTP_ORIGIN']) ? untrailingslashit((string) $_SERVER['HTTP_ORIGIN']) : '';
    if (!in_array($origin, array('https://amolsarva.com', 'https://www.amolsarva.com'), true)) {
        return new WP_Error('origin_forbidden', 'This form is only available on the 2026 page.', array('status' => 403));
    }

    if ((string) $request->get_param('website') !== '') {
        return new WP_REST_Response(array('ok' => true), 200); // Quietly discard bots.
    }

    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $key = 'amol_rewind_' . hash_hmac('sha256', $ip, wp_salt('nonce'));
    $attempts = (int) get_transient($key);
    if ($attempts >= 5) {
        return new WP_Error('too_many_visits', 'Please try again later.', array('status' => 429));
    }
    set_transient($key, $attempts + 1, HOUR_IN_SECONDS);

    $name = sanitize_text_field((string) $request->get_param('name'));
    $note = sanitize_textarea_field((string) $request->get_param('note'));
    $emoji = sanitize_text_field((string) $request->get_param('emoji'));
    $rank = filter_var($request->get_param('rank'), FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => 1000)));
    $allowed_emoji = array('❤️', '🎉', '👋', '🌱');
    if (!in_array($emoji, $allowed_emoji, true)) {
        $emoji = '';
    }
    if (mb_strlen($name) > 100 || mb_strlen($note) > 2000 || (!$name && !$note && !$emoji)) {
        return new WP_Error('invalid_visit', 'Add a name, emoji, or note (up to 2,000 characters).', array('status' => 400));
    }

    $counts = array();
    foreach (array('messages', 'emojis', 'pics') as $field) {
        $value = $request->get_param($field);
        $counts[$field] = (is_scalar($value) && preg_match('/^\d{1,7}$/', (string) $value)) ? (int) $value : null;
    }
    $body = implode("\n", array(
        '2026 visitor registry',
        'Rank: ' . ($rank ? '#' . $rank : 'unranked'),
        'Messages: ' . ($counts['messages'] === null ? 'not supplied' : $counts['messages']),
        'Emojis: ' . ($counts['emojis'] === null ? 'not supplied' : $counts['emojis']),
        'Pics: ' . ($counts['pics'] === null ? 'not supplied' : $counts['pics']),
        'Reaction: ' . ($emoji ?: 'none'),
        'Name: ' . ($name ?: 'anonymous'),
        '',
        $note,
    ));
    $sent = wp_mail('amol@lifex.vc', '2026 visit' . ($rank ? ' #' . $rank : ''), $body);
    if (!$sent) {
        return new WP_Error('mail_failed', 'The note could not be sent. Please try again later.', array('status' => 503));
    }
    return new WP_REST_Response(array('ok' => true), 200);
}
