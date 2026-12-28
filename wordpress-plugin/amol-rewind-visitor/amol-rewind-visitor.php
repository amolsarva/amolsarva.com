<?php
/**
 * Plugin Name: Amol 2026 Visitor Registry
 * Description: Visitor notes and personal-link visit alerts for the 2026 lookback. Visit table: Tools > 2026 visits.
 * Version: 1.3.0
 * Update URI: false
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
    register_rest_route('amol-rewind/v1', '/visit', array(
        'methods' => 'POST',
        'callback' => 'amol_rewind_visit',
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

    // Behind Cloudflare REMOTE_ADDR is an edge address shared by many visitors.
    $ip = isset($_SERVER['HTTP_CF_CONNECTING_IP']) ? (string) $_SERVER['HTTP_CF_CONNECTING_IP'] : '';
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    }
    $total = (int) get_transient('amol_rewind_total');
    if ($total >= 1000) {
        return new WP_Error('too_many_visits', 'Please try again later.', array('status' => 429));
    }
    set_transient('amol_rewind_total', $total + 1, HOUR_IN_SECONDS);
    $key = 'amol_rewind_' . hash_hmac('sha256', $ip, wp_salt('nonce'));
    $attempts = (int) get_transient($key);
    if ($attempts >= 5) {
        return new WP_Error('too_many_visits', 'Please try again later.', array('status' => 429));
    }
    set_transient($key, $attempts + 1, HOUR_IN_SECONDS);

    $name = sanitize_text_field((string) $request->get_param('name'));
    $note = sanitize_textarea_field((string) $request->get_param('note'));
    $emoji = sanitize_text_field((string) $request->get_param('emoji'));
    $rank = filter_var($request->get_param('rank'), FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => 99999)));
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
    // SMTP applies to this message only; other WordPress mail is unaffected.
    add_action('phpmailer_init', 'amol_rewind_smtp', 999);
    $sent = wp_mail('a@sarva.co', '2026 visit' . ($rank ? ' #' . $rank : ''), $body);
    remove_action('phpmailer_init', 'amol_rewind_smtp', 999);
    if (!$sent) {
        return new WP_Error('mail_failed', 'The note could not be sent. Please try again later.', array('status' => 503));
    }
    return new WP_REST_Response(array('ok' => true), 200);
}

// Credentials live only on the server, in smtp-config.php beside this file. Never commit it.
function amol_rewind_smtp($mailer) {
    // The plugin folder is a host directory, so this survives a container rebuild; the web root may not.
    $file = __DIR__ . '/smtp-config.php';
    if (!is_readable($file)) {
        $file = ABSPATH . 'amol-smtp-config.php';
    }
    $config = is_readable($file) ? include $file : null;
    if (!is_array($config)) {
        return;
    }
    $mailer->isSMTP();
    $mailer->Host = $config['host'];
    $mailer->Port = (int) $config['port'];
    $mailer->SMTPAuth = true;
    $mailer->SMTPSecure = 'tls';
    $mailer->Username = $config['username'];
    $mailer->Password = $config['password'];
    $mailer->Timeout = 15;
    $mailer->setFrom($config['from'], '2026 visitor registry', true);
}

function amol_rewind_table() {
    global $wpdb;
    return $wpdb->prefix . 'amol_rewind_visits';
}

// A personal link was opened: log it and send a one-line alert. Refreshes within 30 minutes count once.
function amol_rewind_visit(WP_REST_Request $request) {
    global $wpdb;
    $ok = new WP_REST_Response(array('ok' => true), 200);
    $origin = isset($_SERVER['HTTP_ORIGIN']) ? untrailingslashit((string) $_SERVER['HTTP_ORIGIN']) : '';
    if (!in_array($origin, array('https://amolsarva.com', 'https://www.amolsarva.com'), true)) {
        return new WP_Error('origin_forbidden', 'Not available here.', array('status' => 403));
    }
    $rank = filter_var($request->get_param('rank'), FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => 99999)));
    if (!$rank) {
        return new WP_Error('invalid_visit', 'Unknown visit.', array('status' => 400));
    }
    $name = mb_substr(sanitize_text_field((string) $request->get_param('name')), 0, 40);
    $seen = 'amol_rewind_seen_' . md5($rank . '|' . $name);
    $total = (int) get_transient('amol_rewind_visit_total');
    if (get_transient($seen) || $total >= 10000) {
        return $ok;
    }
    set_transient($seen, 1, 30 * MINUTE_IN_SECONDS);
    set_transient('amol_rewind_visit_total', $total + 1, HOUR_IN_SECONDS);

    $via = (string) $request->get_param('via');
    $via = in_array($via, array('imessage', 'email', 'whatsapp'), true) ? $via : '';
    $table = amol_rewind_table();
    if (get_option('amol_rewind_db') !== '2') {
        $wpdb->query("CREATE TABLE IF NOT EXISTS $table (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, visited datetime NOT NULL, visitor_rank int NOT NULL, name varchar(40) NOT NULL DEFAULT '', KEY visitor_rank (visitor_rank)) " . $wpdb->get_charset_collate());
        if (!$wpdb->get_var("SHOW COLUMNS FROM $table LIKE 'via'")) {
            $wpdb->query("ALTER TABLE $table ADD COLUMN via varchar(10) NOT NULL DEFAULT ''");
        }
        update_option('amol_rewind_db', '2', false);
    }
    $wpdb->insert($table, array('visited' => gmdate('Y-m-d H:i:s'), 'visitor_rank' => $rank, 'name' => $name, 'via' => $via), array('%s', '%d', '%s', '%s'));
    if ($total >= 500) {
        return $ok; // Still logged; only the alert email is skipped in a rush.
    }
    $visits = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE visitor_rank = %d AND name = %s", $rank, $name));

    $who = $name ? "$name (#$rank)" : "#$rank";
    add_action('phpmailer_init', 'amol_rewind_smtp', 999);
    wp_mail('a@sarva.co', "2026 click: $who", "$who opened your 2026 page. Visit $visits from this link.");
    remove_action('phpmailer_init', 'amol_rewind_smtp', 999);
    return $ok;
}

add_action('admin_menu', function () {
    add_management_page('2026 visits', '2026 visits', 'manage_options', 'amol-rewind-visits', 'amol_rewind_admin');
});

function amol_rewind_admin() {
    global $wpdb;
    $rows = array();
    if (get_option('amol_rewind_db') === '2') {
        $table = amol_rewind_table();
        $rows = $wpdb->get_results("SELECT visitor_rank, name, MAX(via) AS via, COUNT(*) AS visits, MIN(visited) AS first_visit, MAX(visited) AS last_visit FROM $table GROUP BY visitor_rank, name ORDER BY last_visit DESC");
    }
    echo '<div class="wrap"><h1>2026 visits</h1><p>' . count($rows) . ' visitors, ' . array_sum(wp_list_pluck($rows, 'visits')) . ' visits. Times are New York.</p>';
    echo '<table class="widefat striped"><thead><tr><th>Rank</th><th>Name</th><th>Channel</th><th>Visits</th><th>First</th><th>Last</th></tr></thead><tbody>';
    $tz = new DateTimeZone('America/New_York');
    foreach ($rows as $row) {
        echo '<tr><td>#' . (int) $row->visitor_rank . '</td><td>' . esc_html($row->name) . '</td><td>' . esc_html($row->via) . '</td><td>' . (int) $row->visits . '</td>';
        foreach (array($row->first_visit, $row->last_visit) as $time) {
            echo '<td>' . esc_html(wp_date('M j, g:i a', strtotime($time . ' UTC'), $tz)) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}
