<?php
// Projekt-brief: külön oldal (/projekt-inditas/), REST-végpontok, mentés, ügyfélfiók (jelszó nélküli belépés),
// e-mail-megerősítés, moderálás, kiküldés az ügynökségeknek (elérhetőség csak érdeklődés után), „Projektjeim” oldal.
if (!defined('ABSPATH')) exit;

const KOMPASZ_BRIEF_TYPE = 'kompasz_projekt';
const KOMPASZ_CLIENT_ROLE = 'kompasz_ugyfel';

function kompasz_brief_page_slug() { return 'projekt-inditas'; }
function kompasz_projects_page_slug() { return 'projektjeim'; }
function kompasz_brief_url($args = []) { return add_query_arg($args, home_url('/' . kompasz_brief_page_slug() . '/')); }
function kompasz_projects_url() { return home_url('/' . kompasz_projects_page_slug() . '/'); }

/** Státuszok: a megrendelő és az admin is ezeket látja */
function kompasz_brief_statuses() {
    return ['unconfirmed' => 'E-mail-megerősítésre vár', 'moderation' => 'Ellenőrzés alatt', 'sent' => 'Kiküldve az ügynökségeknek', 'rejected' => 'Elutasítva', 'closed' => 'Lezárva'];
}

/* ---------- Adattípus, szerepkör ---------- */

add_action('init', function () {
    register_post_type(KOMPASZ_BRIEF_TYPE, [
        'labels' => ['name' => 'Projektek (ajánlatkérések)', 'singular_name' => 'Projekt', 'menu_name' => 'Projektek', 'edit_item' => 'Projekt'],
        'public' => false, 'show_ui' => true, 'show_in_menu' => 'kompasz', 'supports' => ['title'], 'capability_type' => 'post',
        'capabilities' => ['create_posts' => 'do_not_allow'], 'map_meta_cap' => true,
    ]);
    if (!get_role(KOMPASZ_CLIENT_ROLE)) add_role(KOMPASZ_CLIENT_ROLE, 'Megrendelő (projektfiók)', ['read' => true]);
});

function kompasz_is_client($user_id = null) {
    $u = $user_id ? get_userdata($user_id) : wp_get_current_user();
    return $u && $u->exists() && in_array(KOMPASZ_CLIENT_ROLE, (array) $u->roles, true) && empty($u->allcaps['edit_posts']);
}

// A megrendelő nem lát admin felületet: a Projektjeim oldalra kerül, admin sáv nélkül
add_action('admin_init', function () {
    if (kompasz_is_client() && !wp_doing_ajax()) { wp_safe_redirect(kompasz_projects_url()); exit; }
});
add_filter('show_admin_bar', function ($show) { return kompasz_is_client() ? false : $show; });

/** A két oldal létrehozása (migráció 8); meglévő oldalt nem ír felül */
function kompasz_brief_install_pages() {
    $made = [];
    foreach ([kompasz_brief_page_slug() => ['Projekt indítása', ''], kompasz_projects_page_slug() => ['Projektjeim', '[kompasz_projektjeim]']] as $slug => [$title, $content]) {
        if (get_page_by_path($slug)) continue;
        $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_name' => $slug, 'post_title' => $title, 'post_content' => $content]);
        if ($id && !is_wp_error($id)) $made[] = $slug;
    }
    if (!get_role(KOMPASZ_CLIENT_ROLE)) add_role(KOMPASZ_CLIENT_ROLE, 'Megrendelő (projektfiók)', ['read' => true]);
    update_option('kompasz_flush_rules', 1);
    return ['oldalak' => $made];
}

/* ---------- Saját oldal: teljes képernyős beszélgetés, a téma fejléce nélkül ---------- */

add_filter('template_include', function ($tpl) {
    if (is_page(kompasz_brief_page_slug())) return KOMPASZ_CORE_DIR . 'templates/brief.php';
    return $tpl;
}, 99);

add_action('wp_enqueue_scripts', function () {
    if (!is_page(kompasz_brief_page_slug()) && !is_page(kompasz_projects_page_slug())) return;
    $v = KOMPASZ_CORE_VERSION . '.' . filemtime(KOMPASZ_CORE_DIR . 'assets/brief.js');
    wp_enqueue_style('kompasz-brief', KOMPASZ_CORE_URL . 'assets/brief.css', [], $v);
    if (!is_page(kompasz_brief_page_slug())) return;
    wp_enqueue_script('kompasz-brief', KOMPASZ_CORE_URL . 'assets/brief.js', [], $v, ['in_footer' => true]);
    $pre = absint($_GET['ceg'] ?? 0);
    $svc = absint($_GET['szolg'] ?? 0);
    $user = wp_get_current_user();
    wp_localize_script('kompasz-brief', 'KOMPASZ_BRIEF', [
        'api' => esc_url_raw(rest_url('kompasz/v1/projekt/')),
        'nonce' => wp_create_nonce('wp_rest'),
        'preselect' => $pre && get_post_type($pre) === 'ugynokseg' && get_post_status($pre) === 'publish' ? ['id' => $pre, 'name' => get_the_title($pre)] : null,
        'service' => $svc && isset(kompasz_brief_services()[(string) $svc]) ? (string) $svc : '',
        'options' => kompasz_brief_options(),
        'services' => kompasz_brief_services(),
        'languages' => kompasz_brief_languages(),
        'terms' => esc_url_raw(kompasz_page_url('aszf')),
        'privacy' => esc_url_raw(kompasz_page_url('adatvedelem')),
        'projects' => esc_url_raw(kompasz_projects_url()),
        'home' => esc_url_raw(home_url('/')),
        'user' => $user->exists() ? ['name' => $user->display_name, 'email' => $user->user_email] : null,
        'ai' => kompasz_ai_key() !== '' || has_filter('kompasz_ai_mock'),
    ]);
});

/* ---------- REST ---------- */

add_action('rest_api_init', function () {
    $open = function () { return true; };
    register_rest_route('kompasz/v1', '/projekt/lepes', ['methods' => 'POST', 'callback' => 'kompasz_brief_rest_step', 'permission_callback' => $open]);
    register_rest_route('kompasz/v1', '/projekt/kuldes', ['methods' => 'POST', 'callback' => 'kompasz_brief_rest_submit', 'permission_callback' => $open]);
});

/**
 * Egy beszélgetési lépés. Bemenet: fields (állapot), history (üzenetek), action: start | text | choice | skip | company | brief | agencies.
 * Kimenet: fields (frissítve), messages (az asszisztens új üzenetei), step, prompt (gombok/beviteli mód), matches (ha az ügynökségválasztás jön).
 */
function kompasz_brief_rest_step(WP_REST_Request $req) {
    $p = $req->get_json_params() ?: [];
    if (!empty($p['website_hp'])) return new WP_REST_Response(['error' => 'spam'], 400);
    $f = kompasz_brief_clean_fields($p['fields'] ?? []);
    $history = array_slice(array_values(array_filter((array) ($p['history'] ?? []), 'is_array')), -30);
    $action = sanitize_key($p['action'] ?? 'start');
    $value = $p['value'] ?? '';
    $step = kompasz_brief_next_step($f);
    $say = []; $notice = '';

    switch ($action) {
        case 'start':
            break;
        case 'text':
            $text = trim((string) $value);
            if ($text === '') break;
            if ($step === 'describe' && mb_strlen($text) < 15 && !$f['followups']) { $say[] = 'Írj egy kicsit többet: mivel foglalkozik a céged, és miben kérsz segítséget?'; break; }
            [$f, $ack, $followup, $err] = kompasz_brief_apply_text($f, $step, $text);
            if ($err) $notice = 'ai_off';
            if ($ack !== '') $say[] = $ack;
            if ($followup !== '') { $say[] = $followup; return kompasz_brief_reply($f, $say, 'describe', ['input' => 'text'], $notice); }
            break;
        case 'choice':
            $o = kompasz_brief_options();
            if ($step === 'services') {
                $f['services'] = kompasz_brief_clean_fields(['services' => (array) $value])['services'];
                if (!$f['services']) { $say[] = 'Válassz legalább egy szolgáltatást.'; }
            } elseif (isset($o[$step]) && isset($o[$step][(string) $value])) {
                $f[$step] = (string) $value;
            } elseif ($step === 'company_confirm') {
                if ($value === 'yes') $f['company']['confirmed'] = true;
                else { $f['company'] = kompasz_brief_empty_fields()['company']; $say[] = 'Rendben, add meg a cég nevét vagy a weboldalát.'; }
            }
            break;
        case 'skip':
            if (in_array($step, ['goals', 'stage', 'billing', 'company'], true)) $f['skipped'][] = $step;
            break;
        case 'company':
            $c = (array) $value;
            if (isset($c['lookup'])) {
                $r = kompasz_brief_lookup_company((string) $c['lookup'], $f);
                if ($r['email']) $f['email'] = $r['email'];
                if ($r['note'] === 'freemail') { $say[] = 'Ez magán e-mail-cím, így ebből nem tudom azonosítani a céget. Add meg a céged weboldalát vagy a nevét.'; break; }
                $f['company'] = $r['company'];
                if ($r['note'] === 'nosite') $say[] = 'A weboldalt nem tudtam elérni, de a domain alapján felvettem a céget. A következő lépésben javíthatod.';
            } else {
                $o = kompasz_brief_options();
                $f['company'] = array_merge($f['company'], [
                    'name' => mb_substr(sanitize_text_field((string) ($c['name'] ?? '')), 0, 160),
                    'industry' => mb_substr(sanitize_text_field((string) ($c['industry'] ?? '')), 0, 120),
                    'size' => isset($o['size'][(string) ($c['size'] ?? '')]) ? (string) $c['size'] : '',
                    'confirmed' => trim((string) ($c['name'] ?? '')) !== '',
                ]);
            }
            break;
        case 'brief':
            $b = (array) $value;
            $f = kompasz_brief_clean_fields(array_merge($f, [
                'title' => $b['title'] ?? $f['title'], 'summary' => kompasz_brief_scrub($b['summary'] ?? $f['summary']),
                'goals' => (array) ($b['goals'] ?? $f['goals']), 'deliverables' => (array) ($b['deliverables'] ?? $f['deliverables']), 'questions' => (array) ($b['questions'] ?? $f['questions']),
            ]));
            if ($f['title'] !== '' && mb_strlen($f['summary']) >= 30) $f['brief_ok'] = true;
            else $say[] = 'A briefhez kell egy cím és legalább pár mondatos leírás.';
            break;
        case 'agencies':
            $ok = wp_list_pluck(kompasz_brief_match($f, 12), 'id');
            $f['agencies'] = array_slice(array_values(array_intersect(array_map('absint', (array) $value), $ok)), 0, 5);
            if (!$f['agencies']) $say[] = 'Jelölj be legalább egy ügynökséget (legfeljebb 5-öt).';
            break;
    }

    $next = kompasz_brief_next_step($f);
    // A brief megfogalmazása egyszer, amikor odaérünk
    if ($next === 'brief' && $action !== 'brief' && empty($p['composed'])) $f = kompasz_brief_compose($f, $history);
    $prompt = kompasz_brief_step_prompt($next, $f);
    $say[] = $prompt['text'];
    $extra = [];
    if ($next === 'agencies') {
        $extra['matches'] = kompasz_brief_match($f);
        if (!$extra['matches']) {
            $say[count($say) - 1] = 'Ehhez a szolgáltatáshoz most nem találtam ügynökséget. Válassz másik szolgáltatást, vagy írj nekünk.';
        }
    }
    if ($next === 'brief') $extra['composed'] = true;
    return kompasz_brief_reply($f, $say, $next, $prompt, $notice, $extra);
}

function kompasz_brief_reply(array $f, array $say, $step, array $prompt, $notice = '', array $extra = []) {
    $progress = ['describe' => 5, 'services' => 15, 'goals' => 25, 'stage' => 35, 'budget' => 45, 'start' => 52, 'billing' => 58, 'place' => 64, 'city' => 66,
        'company' => 72, 'company_confirm' => 76, 'brief' => 84, 'agencies' => 92, 'contact' => 97][$step] ?? 0;
    return new WP_REST_Response(array_merge([
        'fields' => $f, 'messages' => array_values(array_filter($say)), 'step' => $step, 'prompt' => $prompt, 'progress' => $progress, 'notice' => $notice,
    ], $extra));
}

/** Beküldés: fiók létrehozása (vagy a meglévő használata), a projekt mentése, megerősítő e-mail belépőlinkkel */
function kompasz_brief_rest_submit(WP_REST_Request $req) {
    $p = $req->get_json_params() ?: [];
    if (!empty($p['website_hp'])) return new WP_REST_Response(['error' => 'spam'], 400);
    if (!kompasz_ai_rate_ok('submit', 6)) return new WP_REST_Response(['error' => 'Túl sok beküldés. Próbáld újra egy óra múlva.'], 429);
    $f = kompasz_brief_clean_fields($p['fields'] ?? []);
    $c = (array) ($p['contact'] ?? []);
    $name = mb_substr(sanitize_text_field((string) ($c['name'] ?? '')), 0, 120);
    $email = sanitize_email((string) ($c['email'] ?? ''));
    $phone = mb_substr(sanitize_text_field((string) ($c['phone'] ?? '')), 0, 40);
    $position = mb_substr(sanitize_text_field((string) ($c['position'] ?? '')), 0, 120);
    $company = mb_substr(sanitize_text_field((string) ($c['company'] ?? $f['company']['name'])), 0, 160);
    $errors = [];
    if ($name === '') $errors[] = 'Add meg a neved.';
    if (!is_email($email)) $errors[] = 'Adj meg egy érvényes e-mail-címet.';
    if (empty($c['consent'])) $errors[] = 'Az ÁSZF és az adatkezelési tájékoztató elfogadása kötelező.';
    if (!$f['services'] || $f['title'] === '' || mb_strlen($f['summary']) < 30) $errors[] = 'A projekt adatai hiányosak – lépj vissza a briefhez.';
    $valid = wp_list_pluck(kompasz_brief_match($f, 12), 'id');
    $agencies = array_slice(array_values(array_intersect($f['agencies'], $valid)), 0, 5);
    if (!$agencies) $errors[] = 'Válassz legalább egy ügynökséget.';
    if ($errors) return new WP_REST_Response(['error' => implode(' ', $errors)], 400);

    [$user_id, $is_new] = kompasz_brief_client_user($email, $name, $company, $phone);
    if (is_wp_error($user_id)) return new WP_REST_Response(['error' => $user_id->get_error_message()], 400);

    $f['agencies'] = $agencies;
    $post_id = wp_insert_post(['post_type' => KOMPASZ_BRIEF_TYPE, 'post_status' => 'publish', 'post_title' => $f['title'], 'post_author' => $user_id], true);
    if (is_wp_error($post_id)) return new WP_REST_Response(['error' => 'A mentés nem sikerült.'], 500);
    $token = wp_generate_password(32, false);
    update_post_meta($post_id, 'kq_fields', wp_slash(wp_json_encode($f, JSON_UNESCAPED_UNICODE)));
    update_post_meta($post_id, 'kq_contact', wp_slash(wp_json_encode(compact('name', 'email', 'phone', 'position', 'company'), JSON_UNESCAPED_UNICODE)));
    update_post_meta($post_id, 'kq_status', 'unconfirmed');
    update_post_meta($post_id, 'kq_confirm', wp_hash_password($token));
    update_post_meta($post_id, 'kq_agency_state', wp_slash(wp_json_encode(array_fill_keys(array_map('strval', $agencies), ['state' => 'waiting']))));
    update_post_meta($post_id, 'kq_ip', substr(md5(($_SERVER['REMOTE_ADDR'] ?? '') . wp_salt('nonce')), 0, 16));
    $history = array_slice(array_values(array_filter((array) ($p['history'] ?? []), 'is_array')), -40);
    update_post_meta($post_id, 'kq_history', wp_slash(wp_json_encode(array_map(function ($m) {
        return ['role' => ($m['role'] ?? '') === 'user' ? 'user' : 'assistant', 'text' => mb_substr(sanitize_textarea_field((string) ($m['text'] ?? '')), 0, 3000)];
    }, $history), JSON_UNESCAPED_UNICODE)));

    $link = add_query_arg(['kompasz_projekt' => $post_id, 't' => $token], home_url('/'));
    $intro = $is_new ? "Létrehoztuk a fiókodat a Kompaszon. " : '';
    wp_mail($email, 'Erősítsd meg az ajánlatkérésedet: ' . $f['title'],
        "Szia {$name}!\n\n{$intro}Az ajánlatkérésed („{$f['title']}”) akkor megy ki az ügynökségeknek, ha megerősíted az e-mail-címedet:\n\n{$link}\n\n"
        . "A link egyben belépés is: a Projektjeim oldalon követheted, melyik ügynökség érdeklődik. A link 7 napig érvényes.\n\nKompasz");
    return new WP_REST_Response(['ok' => true, 'id' => $post_id, 'email' => $email, 'new_account' => $is_new]);
}

/** Megrendelői fiók: új felhasználó „Megrendelő” szerepkörrel, vagy a meglévő. Visszaad: [user_id, új-e] */
function kompasz_brief_client_user($email, $name, $company, $phone) {
    $u = get_user_by('email', $email);
    if ($u) return [$u->ID, false];
    $login = sanitize_user(current(explode('@', $email)), true) ?: 'ugyfel';
    $base = $login; $i = 1;
    while (username_exists($login)) $login = $base . ++$i;
    $parts = preg_split('/\s+/u', trim($name), 2);
    $id = wp_insert_user(['user_login' => $login, 'user_email' => $email, 'user_pass' => wp_generate_password(24), 'display_name' => $name,
        'first_name' => $parts[1] ?? $parts[0], 'last_name' => isset($parts[1]) ? $parts[0] : '', 'role' => KOMPASZ_CLIENT_ROLE]);
    if (is_wp_error($id)) return [new WP_Error('user', 'A fiókot nem sikerült létrehozni.'), false];
    update_user_meta($id, 'kompasz_company', $company);
    update_user_meta($id, 'kompasz_phone', $phone);
    return [$id, true];
}

/* ---------- Megerősítés + belépés (egy link), ügynökségi érdeklődés ---------- */

add_action('template_redirect', function () {
    if (isset($_GET['kompasz_projekt'], $_GET['t'])) kompasz_brief_handle_confirm(absint($_GET['kompasz_projekt']), (string) $_GET['t']);
    if (isset($_GET['kompasz_erdeklodes'], $_GET['a'], $_GET['t'])) kompasz_brief_handle_agency(absint($_GET['kompasz_erdeklodes']), absint($_GET['a']), (string) $_GET['t']);
    if (isset($_GET['kompasz_belepes'], $_GET['t'])) kompasz_brief_handle_login(absint($_GET['kompasz_belepes']), (string) $_GET['t']);
});

function kompasz_brief_handle_confirm($post_id, $token) {
    $hash = (string) get_post_meta($post_id, 'kq_confirm', true);
    $post = get_post($post_id);
    if (!$post || $post->post_type !== KOMPASZ_BRIEF_TYPE || !$hash || !wp_check_password($token, $hash) || time() - strtotime($post->post_date_gmt . ' UTC') > 7 * DAY_IN_SECONDS) {
        wp_die('A link érvénytelen vagy lejárt. Kérj új belépőlinket a Projektjeim oldalon.', 'Kompasz', ['response' => 403, 'link_url' => kompasz_projects_url(), 'link_text' => 'Projektjeim']);
    }
    if (get_post_meta($post_id, 'kq_status', true) === 'unconfirmed') {
        update_post_meta($post_id, 'kq_status', 'moderation');
        update_post_meta($post_id, 'kq_confirmed_at', time());
        if (!get_option('kompasz_brief_moderation', '1')) kompasz_brief_dispatch($post_id);
        else wp_mail(get_option('admin_email'), 'Új projekt ellenőrzésre: ' . $post->post_title, "Jóváhagyás és kiküldés:\n" . admin_url('post.php?post=' . $post_id . '&action=edit'));
    }
    kompasz_brief_login_user((int) $post->post_author);
    wp_safe_redirect(add_query_arg('megerositve', $post_id, kompasz_projects_url()));
    exit;
}

/** Csak megrendelői fiókba léptet be link alapján; szerkesztői/admin fiókba soha */
function kompasz_brief_login_user($user_id) {
    if (!$user_id || !kompasz_is_client($user_id) || get_current_user_id() === $user_id) return;
    wp_set_current_user($user_id);
    wp_set_auth_cookie($user_id, true, is_ssl());
}

/** Új belépőlink kérése (a Projektjeim oldalon): e-mailben, 1 óráig érvényes */
function kompasz_brief_send_login($email) {
    $u = get_user_by('email', sanitize_email($email));
    if (!$u || !kompasz_is_client($u->ID)) return;
    $t = wp_generate_password(32, false);
    update_user_meta($u->ID, 'kompasz_login_token', ['hash' => wp_hash_password($t), 'exp' => time() + HOUR_IN_SECONDS]);
    wp_mail($u->user_email, 'Belépés a Kompaszra', "Belépés a Projektjeim oldalra (1 óráig érvényes):\n\n" . add_query_arg(['kompasz_belepes' => $u->ID, 't' => $t], home_url('/')) . "\n\nKompasz");
}

function kompasz_brief_handle_login($user_id, $token) {
    $m = get_user_meta($user_id, 'kompasz_login_token', true);
    if (!is_array($m) || ($m['exp'] ?? 0) < time() || !wp_check_password($token, (string) ($m['hash'] ?? ''))) {
        wp_die('A belépőlink érvénytelen vagy lejárt.', 'Kompasz', ['response' => 403, 'link_url' => kompasz_projects_url(), 'link_text' => 'Új link kérése']);
    }
    delete_user_meta($user_id, 'kompasz_login_token');
    kompasz_brief_login_user($user_id);
    wp_safe_redirect(kompasz_projects_url());
    exit;
}

/** Kiküldés: minden kiválasztott ügynökség e-mailt kap a briefről (elérhetőség nélkül) és egy „Érdekel / Nem érdekel” linket */
function kompasz_brief_dispatch($post_id) {
    $f = json_decode((string) get_post_meta($post_id, 'kq_fields', true), true) ?: [];
    $state = json_decode((string) get_post_meta($post_id, 'kq_agency_state', true), true) ?: [];
    $text = kompasz_brief_text($f);
    $no_email = [];
    foreach ($state as $aid => &$s) {
        if (($s['state'] ?? '') !== 'waiting') continue;
        $a = kompasz_agency((int) $aid);
        $t = wp_generate_password(32, false);
        $s = ['state' => 'sent', 'token' => wp_hash_password($t), 'at' => time()];
        $email = (string) get_post_meta((int) $aid, 'kompasz_email', true);
        $to = $a && is_email($email) ? $email : '';
        if (!$to) { $no_email[] = $a ? $a['name'] : "#$aid"; $s['state'] = 'no_email'; continue; }
        $yes = add_query_arg(['kompasz_erdeklodes' => $post_id, 'a' => $aid, 't' => $t], home_url('/'));
        wp_mail($to, 'Új projekt a Kompaszon: ' . ($f['title'] ?? ''), "Kedves {$a['name']}!\n\nEgy megrendelő a Kompaszon téged is kiválasztott a projektjéhez.\n\n$text\n\n"
            . "Érdekel, kérem a megrendelő elérhetőségét:\n$yes\n\nNem érdekel (a megrendelő automatikus értesítést kap):\n" . add_query_arg('passz', 1, $yes)
            . "\n\nA megrendelők 24–48 órán belül várják a választ.\n\nKompasz");
    }
    unset($s);
    update_post_meta($post_id, 'kq_agency_state', wp_slash(wp_json_encode($state)));
    update_post_meta($post_id, 'kq_status', 'sent');
    if ($no_email) wp_mail(get_option('admin_email'), 'Projekt: e-mail-cím nélküli ügynökség', 'Ezeknek kézzel kell továbbítani: ' . implode(', ', $no_email) . "\n" . admin_url('post.php?post=' . $post_id . '&action=edit'));
    $c = json_decode((string) get_post_meta($post_id, 'kq_contact', true), true) ?: [];
    if (!empty($c['email'])) wp_mail($c['email'], 'Kiküldtük az ajánlatkérésedet', "Szia {$c['name']}!\n\nA projektedet („{$f['title']}”) elküldtük a kiválasztott ügynökségeknek. Ha valamelyik érdeklődik, e-mailt kapsz, és a Projektjeim oldalon is látod:\n" . kompasz_projects_url() . "\n\nKompasz");
}

/** A brief szövege (e-mailhez és az admin nézethez); elérhetőség nélkül */
function kompasz_brief_text(array $f) {
    $o = kompasz_brief_options();
    $svc = kompasz_brief_services();
    $lines = ['PROJEKT: ' . ($f['title'] ?? ''), '', kompasz_brief_scrub($f['summary'] ?? ''), ''];
    $list = function ($label, $items) use (&$lines) { if ($items) { $lines[] = $label; foreach ($items as $i) $lines[] = ' – ' . kompasz_brief_scrub($i); $lines[] = ''; } };
    $list('Célok:', $f['goals'] ?? []);
    $list('Feladatok:', $f['deliverables'] ?? []);
    $lines[] = 'Szolgáltatás: ' . implode(', ', array_map(function ($id) use ($svc) { return $svc[$id] ?? $id; }, $f['services'] ?? []));
    foreach (['stage' => 'Fázis', 'budget' => 'Költségkeret', 'start' => 'Kezdés', 'billing' => 'Díjazás', 'place' => 'Helyszín'] as $k => $l) {
        if (!empty($f[$k])) $lines[] = $l . ': ' . ($o[$k][$f[$k]] ?? $f[$k]) . ($k === 'place' && !empty($f['city']) ? ' (' . $f['city'] . ')' : '');
    }
    if (($f['lang'] ?? 'magyar') !== 'magyar') $lines[] = 'Munkanyelv: ' . $f['lang'];
    $co = $f['company'] ?? [];
    $ind = ($co['industry'] ?? '') ?: ($f['industry'] ?? '');
    if ($ind || !empty($co['size'])) $lines[] = 'Megrendelő: ' . trim(implode(', ', array_filter([$ind, $o['size'][$co['size'] ?? ''] ?? ''])));
    $list("\nKérdések az ügynökségekhez:", $f['questions'] ?? []);
    return trim(implode("\n", $lines));
}

function kompasz_brief_handle_agency($post_id, $aid, $token) {
    $state = json_decode((string) get_post_meta($post_id, 'kq_agency_state', true), true) ?: [];
    $s = $state[(string) $aid] ?? null;
    if (!$s || empty($s['token']) || !wp_check_password($token, $s['token'])) wp_die('A link érvénytelen.', 'Kompasz', ['response' => 403]);
    $f = json_decode((string) get_post_meta($post_id, 'kq_fields', true), true) ?: [];
    $c = json_decode((string) get_post_meta($post_id, 'kq_contact', true), true) ?: [];
    $a = kompasz_agency($aid);
    $pass = !empty($_GET['passz']);
    if (in_array($s['state'], ['sent', 'no_email'], true)) {
        $state[(string) $aid]['state'] = $pass ? 'passed' : 'interested';
        $state[(string) $aid]['answered'] = time();
        update_post_meta($post_id, 'kq_agency_state', wp_slash(wp_json_encode($state)));
        if (!empty($c['email'])) {
            wp_mail($c['email'], ($pass ? 'Egy ügynökség most nem vállalja: ' : 'Érdeklődik egy ügynökség: ') . ($a['name'] ?? ''),
                $pass ? "Szia {$c['name']}!\n\n{$a['name']} jelezte, hogy most nem tudja vállalni a projektedet („{$f['title']}”). A többi ügynökség válaszát a Projektjeim oldalon követheted:\n" . kompasz_projects_url() . "\n\nKompasz"
                      : "Szia {$c['name']}!\n\n{$a['name']} érdeklődik a projekted („{$f['title']}”) iránt, és megkapta az elérhetőségedet. Hamarosan keresni fog.\nAdatlap: {$a['link']}\n\nKompasz");
        }
    }
    if ($pass) wp_die('Köszönjük, jeleztük a megrendelőnek, hogy most nem vállaljátok.', 'Kompasz', ['response' => 200]);
    $html = '<h1>A megrendelő elérhetősége</h1><p><strong>' . esc_html($f['title'] ?? '') . '</strong></p><ul>'
        . '<li>Név: ' . esc_html($c['name'] ?? '') . ($c['position'] ? ' (' . esc_html($c['position']) . ')' : '') . '</li>'
        . '<li>Cég: ' . esc_html($c['company'] ?? '') . '</li>'
        . '<li>E-mail: <a href="mailto:' . esc_attr($c['email'] ?? '') . '">' . esc_html($c['email'] ?? '') . '</a></li>'
        . (!empty($c['phone']) ? '<li>Telefon: ' . esc_html($c['phone']) . '</li>' : '') . '</ul><p>A megrendelő 24–48 órán belül vár választ.</p>';
    wp_die($html, 'Kompasz – megrendelő elérhetősége', ['response' => 200]);
}

/* ---------- Projektjeim (a megrendelő fiókja) ---------- */

add_shortcode('kompasz_projektjeim', function () {
    $out = '<div class="kp-projects">';
    if (isset($_POST['kp_login_email']) && wp_verify_nonce($_POST['kp_login_nonce'] ?? '', 'kp_login')) {
        if (kompasz_ai_rate_ok('login', 5)) kompasz_brief_send_login((string) $_POST['kp_login_email']);
        $out .= '<p class="kp-ok">Ha van fiók ezzel az e-mail-címmel, elküldtük a belépőlinket.</p>';
    }
    if (!is_user_logged_in()) {
        return $out . '<p>A projektjeidet a belépés után látod. Add meg az e-mail-címed, és küldünk egy belépőlinket (jelszó nem kell).</p>'
            . '<form method="post" class="kp-login">' . wp_nonce_field('kp_login', 'kp_login_nonce', true, false)
            . '<input type="email" name="kp_login_email" required placeholder="E-mail-cím"> <button class="btn" type="submit">Belépőlink kérése</button></form>'
            . '<p><a class="btn-line" href="' . esc_url(kompasz_brief_url()) . '">Új projekt indítása</a></p></div>';
    }
    if (!empty($_GET['megerositve'])) $out .= '<p class="kp-ok">Köszönjük, megerősítetted az ajánlatkérést! Rövid ellenőrzés után kiküldjük a kiválasztott ügynökségeknek.</p>';
    $posts = get_posts(['post_type' => KOMPASZ_BRIEF_TYPE, 'author' => get_current_user_id(), 'numberposts' => 50, 'post_status' => 'publish']);
    $out .= '<p><a class="btn" href="' . esc_url(kompasz_brief_url()) . '" target="_blank" rel="noopener">+ Új projekt indítása</a></p>';
    if (!$posts) return $out . '<p>Még nincs projekted.</p></div>';
    $st = kompasz_brief_statuses();
    $ast = ['waiting' => 'kiküldésre vár', 'sent' => 'elküldve, válaszra vár', 'no_email' => 'elküldve, válaszra vár', 'interested' => 'érdeklődik – megkapta az elérhetőséged', 'passed' => 'most nem vállalja'];
    foreach ($posts as $p) {
        $f = json_decode((string) get_post_meta($p->ID, 'kq_fields', true), true) ?: [];
        $state = json_decode((string) get_post_meta($p->ID, 'kq_agency_state', true), true) ?: [];
        $out .= '<article class="kp-card"><div class="kp-head"><h2>' . esc_html($p->post_title) . '</h2><span class="kp-st">' . esc_html($st[get_post_meta($p->ID, 'kq_status', true)] ?? '') . '</span></div>'
            . '<p class="kp-date">' . esc_html(get_the_date('Y. m. d.', $p)) . '</p><p>' . esc_html($f['summary'] ?? '') . '</p><ul class="kp-ag">';
        foreach ($state as $aid => $s) {
            $a = kompasz_agency((int) $aid);
            if ($a) $out .= '<li><a href="' . esc_url($a['link']) . '">' . esc_html($a['name']) . '</a> – ' . esc_html($ast[$s['state'] ?? 'waiting'] ?? '') . '</li>';
        }
        $out .= '</ul><details><summary>A teljes brief</summary><pre>' . esc_html(kompasz_brief_text($f)) . '</pre></details></article>';
    }
    return $out . '<p class="kp-out"><a href="' . esc_url(wp_logout_url(home_url('/'))) . '">Kilépés</a></p></div>';
});

/* ---------- Admin: projekt nézet, jóváhagyás és kiküldés ---------- */

add_filter('manage_' . KOMPASZ_BRIEF_TYPE . '_posts_columns', function ($c) {
    return ['cb' => $c['cb'], 'title' => 'Projekt', 'kq_status' => 'Állapot', 'kq_client' => 'Megrendelő', 'kq_agencies' => 'Ügynökségek', 'date' => 'Dátum'];
});
add_action('manage_' . KOMPASZ_BRIEF_TYPE . '_posts_custom_column', function ($col, $id) {
    if ($col === 'kq_status') echo esc_html(kompasz_brief_statuses()[get_post_meta($id, 'kq_status', true)] ?? '–');
    if ($col === 'kq_client') { $c = json_decode((string) get_post_meta($id, 'kq_contact', true), true) ?: []; echo esc_html(trim(($c['name'] ?? '') . ', ' . ($c['company'] ?? ''), ', ')); }
    if ($col === 'kq_agencies') echo esc_html((string) count(json_decode((string) get_post_meta($id, 'kq_agency_state', true), true) ?: []));
}, 10, 2);

add_action('add_meta_boxes_' . KOMPASZ_BRIEF_TYPE, function () {
    add_meta_box('kq_view', 'Projekt', function ($post) {
        $f = json_decode((string) get_post_meta($post->ID, 'kq_fields', true), true) ?: [];
        $c = json_decode((string) get_post_meta($post->ID, 'kq_contact', true), true) ?: [];
        $state = json_decode((string) get_post_meta($post->ID, 'kq_agency_state', true), true) ?: [];
        $status = get_post_meta($post->ID, 'kq_status', true);
        echo '<p><strong>Állapot:</strong> ' . esc_html(kompasz_brief_statuses()[$status] ?? $status) . '</p>';
        echo '<pre style="white-space:pre-wrap;background:#f6f7f7;padding:12px">' . esc_html(kompasz_brief_text($f)) . '</pre>';
        echo '<p><strong>Megrendelő:</strong> ' . esc_html(implode(' · ', array_filter([$c['name'] ?? '', $c['position'] ?? '', $c['company'] ?? '', $c['email'] ?? '', $c['phone'] ?? '']))) . '</p><ul>';
        foreach ($state as $aid => $s) echo '<li>' . esc_html(get_the_title((int) $aid)) . ' – ' . esc_html($s['state'] ?? '') . '</li>';
        echo '</ul>';
        if ($status === 'moderation') {
            $u = function ($do) use ($post) { return esc_url(wp_nonce_url(admin_url('admin-post.php?action=kompasz_projekt&do=' . $do . '&id=' . $post->ID), 'kompasz_projekt_' . $post->ID)); };
            echo '<p><a class="button button-primary" href="' . $u('send') . '">Jóváhagyás és kiküldés</a> <a class="button" href="' . $u('reject') . '">Elutasítás (spam / hiányos)</a></p>';
        }
        $h = json_decode((string) get_post_meta($post->ID, 'kq_history', true), true) ?: [];
        if ($h) {
            echo '<details><summary>A beszélgetés</summary><div style="max-height:400px;overflow:auto">';
            foreach ($h as $m) echo '<p><strong>' . ($m['role'] === 'user' ? 'Megrendelő' : 'Asszisztens') . ':</strong> ' . esc_html($m['text']) . '</p>';
            echo '</div></details>';
        }
    }, KOMPASZ_BRIEF_TYPE, 'normal', 'high');
});

add_action('admin_post_kompasz_projekt', function () {
    $id = absint($_GET['id'] ?? 0);
    if (!current_user_can('manage_options') || !wp_verify_nonce($_GET['_wpnonce'] ?? '', 'kompasz_projekt_' . $id)) wp_die('Nincs jogosultság.');
    if (get_post_meta($id, 'kq_status', true) === 'moderation') {
        if (($_GET['do'] ?? '') === 'send') kompasz_brief_dispatch($id);
        else update_post_meta($id, 'kq_status', 'rejected');
    }
    wp_safe_redirect(admin_url('post.php?post=' . $id . '&action=edit'));
    exit;
});
