<?php
/**
 * Plugin Name: Kompasz – Ajánlatkérő
 * Description: Négy lépéses projekttervezés, ügynökségválasztás és megerősített megrendelői fiók a Kompaszhoz.
 * Version: 0.1.0
 * Requires PHP: 7.4
 * Requires Plugins: kompasz-core
 */
namespace Kompasz\Brief;

defined('ABSPATH') || exit;

require_once __DIR__ . '/matching.php';
require_once __DIR__ . '/assistant.php';
require_once __DIR__ . '/projects.php';

function market() {
    $country = kompasz_locale()['country'];
    return apply_filters('kompasz_brief_market', [
        'country' => $country,
        'language' => kompasz_lang(),
        'currency' => $country === 'HU' ? 'HUF' : 'EUR',
        'limits' => $country === 'HU' ? [300000, 1000000, 3000000, 10000000] : [1000, 5000, 10000, 25000],
    ]);
}

function page_url() {
    return home_url(kompasz_lang() === 'de' ? '/angebotsanfrage/' : '/ajanlatkeres/');
}

function url($extra = []) {
    return add_query_arg(['ai' => '1'] + $extra, page_url());
}

function current_path() {
    return untrailingslashit((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
}

function on_page() {
    return current_path() === untrailingslashit(wp_parse_url(page_url(), PHP_URL_PATH));
}

function context() {
    $args = [];
    foreach (['ugynokseg', 'szolgaltatas'] as $name) {
        if (isset($_GET[$name]) && is_string($_GET[$name]) && ctype_digit($_GET[$name])) {
            $args[$name] = (int) $_GET[$name];
        }
    }
    return $args;
}

// Explicit opt-in. A site's existing form and its POST handler keep their original URL.
add_action('template_redirect', function () {
    if (!function_exists('kompasz_categories') || !on_page() || ($_GET['ai'] ?? '') !== '1') return;
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    show_admin_bar(false);
    status_header(200);
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    $args = context();
    $service = $args['szolgaltatas'] ?? 0;
    $direct = $args['ugynokseg'] ?? 0;
    if (!$service && published_agency($direct)) {
        $agency = kompasz_agency($direct);
        $service = $agency['cats'][0]->term_id ?? 0;
    }
    $user = wp_get_current_user();
    $config = [
        'market' => market(), 'services' => services(), 'selected' => $service,
        'industries' => wp_list_pluck(kompasz_public_terms('iparag', 1), 'name'),
        'direct' => $direct, 'directName' => published_agency($direct) ? get_the_title($direct) : '',
        'ajax' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('kompasz_brief'),
        'ai' => api_key() !== '', 'home' => home_url('/'), 'start' => url(),
        'classic' => is_page() ? add_query_arg($args, page_url()) : '',
        'login' => wp_login_url(url($args)), 'logout' => html_entity_decode(wp_logout_url(home_url('/')), ENT_QUOTES),
        'password' => wp_lostpassword_url(url()), 'terms' => kompasz_page_url('aszf'),
        'privacy' => kompasz_page_url('adatvedelem'),
        'user' => $user->exists() ? [
            'name' => $user->display_name, 'email' => $user->user_email,
            'profile' => (object) get_user_meta($user->ID, '_kbrief_profile', true),
            'projects' => projects($user->ID),
        ] : null,
    ];
    add_filter('pre_get_document_title', function () { return kompasz__('Ajánlatkérés') . ' – ' . get_bloginfo('name'); });
    $base = plugin_dir_url(__FILE__) . 'assets/';
    wp_enqueue_style('kbrief', $base . 'brief.css', [], filemtime(__DIR__ . '/assets/brief.css'));
    wp_enqueue_script('kbrief', $base . 'brief.js', [], filemtime(__DIR__ . '/assets/brief.js'), true);
    wp_add_inline_script('kbrief', 'const kompaszBrief = ' . wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP) . ';', 'before');
    ?>
    <!doctype html>
    <html lang="<?php echo esc_attr(kompasz_lang()); ?>">
    <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><?php wp_head(); ?></head>
    <body class="kbrief-page">
    <main id="kbrief"><noscript><?php echo esc_html(kompasz_lang() === 'de' ? 'Bitte JavaScript aktivieren.' : 'Az ajánlatkérő használatához engedélyezd a JavaScriptet.'); ?></noscript></main>
    <?php wp_footer(); ?>
    </body></html>
    <?php
    exit;
}, 1);

add_action('wp_footer', function () {
    if (!function_exists('kompasz_categories') || (on_page() && ($_GET['ai'] ?? '') === '1')) return;
    $args = on_page() ? context() : [];
    if (is_tax('szolgaltatas')) $args['szolgaltatas'] = get_queried_object_id();
    if (is_singular('ugynokseg')) $args['ugynokseg'] = get_queried_object_id();
    ?>
    <a hidden id="kbrief-start" class="btn sm" href="<?php echo esc_url(url($args)); ?>"><?php
        echo esc_html(kompasz_lang() === 'de' ? 'Angebote anfragen' : 'Ajánlatot kérek');
    ?></a>
    <script>
    (() => {
        const link = document.getElementById('kbrief-start');
        const anchor = document.querySelector(<?php echo on_page() ? "'main h1'" : "'.hdr-top .lang'"; ?>);
        if (!anchor) return;
        anchor.<?php echo on_page() ? 'after' : 'before'; ?>(link);
        link.hidden = false;
        <?php if (on_page()): ?>
        link.textContent = <?php echo wp_json_encode(kompasz_lang() === 'de' ? 'Mit Assistent starten →' : 'Segítséggel töltöm ki →'); ?>;
        <?php else: ?>
        anchor.parentElement.style.flexWrap = 'wrap';
        <?php endif; ?>
    })();
    </script>
    <?php
});

function fail($code, $status = 400) {
    wp_send_json_error($code, $status);
}

function field($values, $name, $max = 200) {
    $v = $values[$name] ?? '';
    return is_scalar($v) ? mb_substr(sanitize_textarea_field((string) $v), 0, $max) : '';
}

function throttle($bucket, $limit, $seconds, $identity = '') {
    $key = 'kbr_' . wp_hash($bucket . '|' . ($identity ?: ($_SERVER['REMOTE_ADDR'] ?? '')) . '|' . floor(time() / $seconds));
    $count = (int) get_transient($key);
    if ($count >= $limit) fail('limit', 429);
    set_transient($key, $count + 1, $seconds);
}

function handle_request() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !check_ajax_referer('kompasz_brief', 'nonce', false)) fail('expired', 403);
    $origin = get_http_origin();
    if ($origin) {
        $site = wp_parse_url(home_url());
        $expected = $site['scheme'] . '://' . $site['host'] . (isset($site['port']) ? ':' . $site['port'] : '');
        if ($origin !== $expected && !is_allowed_http_origin()) fail('expired', 403);
    }
    if (!function_exists('kompasz_categories')) fail('unavailable', 503);
    $raw = $_POST['data'] ?? null;
    if (!is_string($raw) || strlen($raw) > 60000) fail('invalid');
    $data = json_decode(wp_unslash($raw), true, 8);
    if (!is_array($data) || !empty($data['fax']) || !in_array($data['lang'] ?? '', ['hu','de','en'], true)) fail('invalid');
    $op = field($data, 'op');
    throttle('requests', 90, 600);
    switch ($op) {
        case 'analyse':
        case 'company':
        case 'write':
            if (!api_key() || ($data['consent'] ?? null) !== true) fail('unavailable', 503);
            throttle('ai', 18, 600);
            throttle('daily', 500, DAY_IN_SECONDS, 'global');
            wp_send_json_success(assistant($op, $data));
        case 'matches':
            wp_send_json_success(matches($data));
        case 'interest':
            interest($data);
            break;
        case 'code':
            send_code($data);
            break;
        case 'submit':
            submit($data);
            break;
        default: fail('invalid');
    }
}
add_action('wp_ajax_kompasz_brief', __NAMESPACE__ . '\\handle_request');
add_action('wp_ajax_nopriv_kompasz_brief', __NAMESPACE__ . '\\handle_request');
