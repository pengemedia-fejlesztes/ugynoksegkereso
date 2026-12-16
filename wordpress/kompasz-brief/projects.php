<?php
namespace Kompasz\Brief;

defined('ABSPATH') || exit;

add_action('init', function () {
    if (native_quotes()) return;
    register_post_type('kbrief_project', [
        'label' => 'Kompasz projektek', 'public' => false, 'show_in_rest' => false,
        'supports' => ['author'], 'rewrite' => false, 'query_var' => false,
    ]);
});

function projects($owner) {
    $out = [];
    $ids = get_posts(['post_type' => 'kbrief_project', 'post_status' => 'private',
        'author' => $owner, 'numberposts' => 30, 'fields' => 'ids']);
    foreach ($ids as $id) {
        $p = get_post_meta($id, '_kbrief', true);
        if (!is_array($p)) continue;
        $out[] = ['title' => $p['title'], 'date' => get_the_date('Y-m-d', $id),
            'body' => message($p), 'status' => get_post_meta($id, '_kbrief_status', true)];
    }
    return $out;
}

function tr($lang, $hu, $de, $en) {
    return ['hu' => $hu, 'de' => $de, 'en' => $en][$lang];
}

function buyer_email($data) {
    $email = is_user_logged_in() ? wp_get_current_user()->user_email : field($data, 'email', 254);
    if (!is_email($email)) fail('invalid');
    return $email;
}

function send_code($data) {
    if (is_user_logged_in()) fail('expired', 403);
    $email = buyer_email($data);
    throttle('mail', 8, 3600);
    throttle('email', 3, 900, strtolower($email));
    if (email_exists($email)) fail('login', 409);
    $code = (string) random_int(100000, 999999);
    $challenge = wp_generate_password(40, false);
    $lang = $data['lang'];
    $subject = tr($lang, 'Kompasz megerősítő kód', 'Kompasz Bestätigungscode', 'Kompasz verification code');
    $message = tr($lang, 'A kód 10 percig használható. Ha nem te kérted, hagyd figyelmen kívül.',
        'Der Code ist 10 Minuten gültig. Falls nicht angefordert, bitte ignorieren.',
        'This code expires in 10 minutes. Ignore it if you did not request it.');
    set_transient('kbr_v_' . $challenge, wp_hash($challenge . $email . $code), 600);
    if (!wp_mail($email, $subject, "$code\n\n$message")) {
        delete_transient('kbr_v_' . $challenge);
        fail('mail', 503);
    }
    wp_send_json_success(['challenge' => $challenge]);
}

function verify_email($data, $email) {
    $challenge = field($data, 'challenge', 48);
    if (!preg_match('/^[a-zA-Z0-9]{40}$/', $challenge)) fail('code');
    $hash = get_transient('kbr_v_' . $challenge);
    if (!$hash) fail('code');
    throttle('attempt', 5, 600, $challenge);
    $code = field($data, 'code', 10);
    if (!hash_equals($hash, wp_hash($challenge . $email . $code))) fail('code');
    if (!delete_transient('kbr_v_' . $challenge)) fail('code');
}

function message($p) {
    $lang = $p['lang'];
    $labels = [
        'summary' => ['Feladat', 'Aufgabe', 'Request'],
        'goal' => ['Cél', 'Ziel', 'Goal'],
        'tasks' => ['Feladatok', 'Leistungen', 'Deliverables'],
        'questions' => ['Kérdések', 'Fragen', 'Questions'],
        'details' => ['Részletek', 'Details', 'Details'],
        'budgetText' => ['Keret', 'Budget', 'Budget'],
        'startText' => ['Kezdés', 'Start', 'Start'],
        'city' => ['Helyszín', 'Ort', 'City'],
        'min' => ['Minimum csapatlétszám', 'Mindestteamgröße', 'Minimum team size'],
        'max' => ['Maximum csapatlétszám', 'Maximale Teamgröße', 'Maximum team size'],
    ];
    $lines = [$p['title'], $p['serviceName']];
    foreach ($labels as $key => $languages) {
        if (!empty($p[$key])) $lines[] = tr($lang, ...$languages) . "\n" . $p[$key];
    }
    return implode("\n\n", $lines);
}

// Follow the existing CF7 policy for agencies without direct mail entitlement.
function dispatch($id, $p, $recipients) {
    $states = [];
    foreach ($recipients as $agency) {
        $aid = $agency['id'];
        $email = get_post_meta($aid, 'kompasz_email', true);
        $direct = is_email($email) && function_exists('kompasz_agency_has') && kompasz_agency_has($aid, 'email');
        $to = $direct ? $email : get_option('admin_email');
        $token = wp_generate_password(40, false);
        $key = '_kbrief_invite_' . $aid;
        update_post_meta($id, $key, [wp_hash($token), time() + 14 * DAY_IN_SECONDS]);
        $link = url() . '#interest/' . $id . '/' . $aid . '/' . $token;
        $cta = tr($p['lang'], 'Érdekel a projekt', 'Interesse am Projekt', 'Interested in this project');
        $body = $agency['name'] . "\n\n" . scrub(message($p)) . "\n\n$cta\n$link";
        $sent = wp_mail($to, '[Kompasz] ' . scrub(sanitize_text_field($p['title'])), $body);
        $states[$aid] = ['name' => $agency['name'], 'state' => $sent ? ($direct ? 'sent' : 'review') : 'failed'];
        if (!$sent) delete_post_meta($id, $key);
    }
    update_post_meta($id, '_kbrief_status', $states);
}

// A mail scanner opening the link cannot release contact details. Explicit POST only.
function interest($data) {
    $id = number($data, 'project');
    $aid = number($data, 'agency');
    $key = '_kbrief_invite_' . $aid;
    $invite = get_post_meta($id, $key, true);
    if (get_post_type($id) !== 'kbrief_project' || get_post_status($id) !== 'private'
        || !$invite || $invite[1] < time() || !hash_equals($invite[0], wp_hash(field($data, 'token')))) fail('expired', 403);
    $states = get_post_meta($id, '_kbrief_status', true);
    if (empty($states[$aid])) fail('expired', 403);
    $states[$aid]['state'] = 'interested';
    update_post_meta($id, '_kbrief_status', $states);
    wp_send_json_success(get_post_meta($id, '_kbrief_contact', true));
}

function submit($data) {
    $email = buyer_email($data);
    $p = criteria($data);
    $p['lang'] = $data['lang'];
    foreach (['title'=>120, 'summary'=>4000, 'goal'=>500, 'tasks'=>2000, 'questions'=>2000,
        'details'=>500, 'budgetText'=>120, 'startText'=>100, 'request'=>4000] as $key => $limit) {
        $p[$key] = field($data, $key, $limit);
    }
    $p['serviceName'] = services()[$p['service']]['name'];
    $p['market'] = market()['country'];
    $profile = [];
    foreach (['company','website','employees','industry','description','phone','position','name'] as $key) {
        $profile[$key] = field($data, $key, $key === 'description' ? 600 : 200);
    }
    if (!$profile['company'] || !$profile['name'] || mb_strlen($p['summary']) < 15 || !$p['title']
        || ($data['accepted'] ?? null) !== true || ($profile['website'] && !domain($profile['website']))) fail('invalid');
    $selection = $data['selection'] ?? [];
    if (!is_array($selection) || count($selection) < 1 || count($selection) > 5) fail('selection');
    $recipients = array_filter(matches($p), function ($row) use ($selection) {
        return in_array($row['id'], $selection, true);
    });
    if (count($recipients) !== count($selection)) fail('selection');
    $uid = get_current_user_id();
    $new = !$uid;
    if ($new) {
        if (email_exists($email)) fail('login', 409);
        verify_email($data, $email);
    }
    throttle('send', 5, HOUR_IN_SECONDS, $email);
    $lock = 'kbr_sent_' . wp_hash($email . wp_json_encode([$p, $selection]));
    if (!add_option($lock, 1, '', false)) fail('duplicate', 409);
    wp_schedule_single_event(time() + HOUR_IN_SECONDS, 'kbrief_unlock', [$lock]);
    if ($new) {
        $uid = wp_insert_user([
            'user_login' => 'buyer_' . wp_generate_password(18, false),
            'user_email' => $email, 'display_name' => $profile['name'],
            'user_pass' => wp_generate_password(32), 'role' => 'subscriber',
        ]);
        if (is_wp_error($uid)) {
            delete_option($lock);
            fail('login', 409);
        }
        wp_set_current_user($uid);
        wp_set_auth_cookie($uid, false, is_ssl());
    }
    update_user_meta($uid, '_kbrief_profile', wp_slash($profile));
    $contact = array_intersect_key($profile, array_flip(['company','name','phone','position','website'])) + ['email' => $email];
    $id = wp_insert_post(wp_slash([
        'post_type' => 'kbrief_project', 'post_author' => $uid, 'post_status' => 'private',
        'post_title' => 'Kompasz ' . current_time('mysql'),
        'meta_input' => ['_kbrief' => $p, '_kbrief_contact' => $contact, '_kbrief_approved' => $selection],
    ]), true);
    if (is_wp_error($id)) {
        delete_option($lock);
        fail('unavailable', 503);
    }
    dispatch($id, $p, $recipients);
    wp_send_json_success(['url' => url() . '#profile']);
}
add_action('kbrief_unlock', function ($key) {
    if (strpos($key, 'kbr_sent_') === 0) delete_option($key);
});
