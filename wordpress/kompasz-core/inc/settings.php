<?php
// Kompasz beállítások: kiemelt ügynökség, kezdőlapi lista, elérhetőség
if (!defined('ABSPATH')) exit;

add_action('admin_menu', function () {
    add_menu_page('Kompasz', 'Kompasz', 'manage_options', 'kompasz', 'kompasz_settings_page', 'dashicons-location-alt', 4);
    add_submenu_page('kompasz', 'Kompasz beállítások', 'Beállítások', 'manage_options', 'kompasz', 'kompasz_settings_page');
});

add_action('admin_init', function () {
    register_setting('kompasz', 'kompasz_featured', ['type' => 'integer', 'sanitize_callback' => 'absint']);
    register_setting('kompasz', 'kompasz_featured_pitch', ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field']);
    register_setting('kompasz', 'kompasz_featured_cats', ['type' => 'array', 'sanitize_callback' => function ($v) { return array_map('absint', (array) $v); }]);
    register_setting('kompasz', 'kompasz_home_top', ['type' => 'array', 'sanitize_callback' => function ($v) { return array_values(array_filter(array_map('absint', (array) $v))); }]);
    register_setting('kompasz', 'kompasz_email', ['type' => 'string', 'sanitize_callback' => 'sanitize_email']);
    register_setting('kompasz', 'kompasz_google_api_key', ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field']);
    register_setting('kompasz', 'kompasz_cf7_form', ['type' => 'integer', 'sanitize_callback' => 'absint']);
    register_setting('kompasz', 'kompasz_map_style', ['type' => 'string', 'sanitize_callback' => 'esc_url_raw']);
    register_setting('kompasz', 'kompasz_claude_api_key', ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field']);
    register_setting('kompasz', 'kompasz_ai_model', ['type' => 'string', 'sanitize_callback' => function ($v) { return preg_match('/^claude-[a-z0-9.\-]+$/', (string) $v) ? $v : ''; }]);
    register_setting('kompasz', 'kompasz_ai_daily_limit', ['type' => 'string', 'sanitize_callback' => function ($v) { return $v === '' ? '' : (string) absint($v); }]);
    register_setting('kompasz', 'kompasz_brief_moderation', ['type' => 'string', 'sanitize_callback' => function ($v) { return $v ? '1' : '0'; }]);
});

function kompasz_settings_page() {
    $agencies = get_posts(['post_type' => 'ugynokseg', 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC', 'post_status' => 'publish']);
    $opt = function ($sel) use ($agencies) {
        $o = '<option value="">–</option>';
        foreach ($agencies as $p) $o .= sprintf('<option value="%d" %s>%s</option>', $p->ID, selected((int) $sel, $p->ID, false), esc_html($p->post_title));
        return $o;
    };
    $featured_cats = array_map('intval', (array) get_option('kompasz_featured_cats', []));
    $top = (array) get_option('kompasz_home_top', []);
    ?>
    <div class="wrap">
        <h1>Kompasz beállítások</h1>
        <form method="post" action="options.php">
            <?php settings_fields('kompasz'); ?>
            <h2>Kiemelt ügynökség (fizetett megjelenés)</h2>
            <p class="description">A kiválasztott toplistákon a 3. hely után jelenik meg „Kiemelt ügynökség” jelöléssel, a lista tetején „Hirdetés” felirattal. A sorrendet nem változtatja meg.</p>
            <table class="form-table">
                <tr><th><label for="kompasz_featured">Ügynökség</label></th><td><select id="kompasz_featured" name="kompasz_featured"><?php echo $opt(get_option('kompasz_featured')); ?></select></td></tr>
                <tr><th><label for="kompasz_featured_pitch">Rövid szöveg</label></th><td><input class="large-text" id="kompasz_featured_pitch" name="kompasz_featured_pitch" value="<?php echo esc_attr(get_option('kompasz_featured_pitch')); ?>"></td></tr>
                <tr><th>Toplisták</th><td>
                    <?php foreach (kompasz_categories() as $c) printf('<label style="display:block;margin:2px 0"><input type="checkbox" name="kompasz_featured_cats[]" value="%d" %s> %s</label>', $c->term_id, checked(in_array($c->term_id, $featured_cats, true), true, false), esc_html(kompasz_toplist_name($c))); ?>
                </td></tr>
            </table>
            <h2>Kezdőlap: Legjobbra értékeltek</h2>
            <p class="description">Az „Online marketing” fülön ez az 5 ügynökség jelenik meg ebben a sorrendben. A többi fülön az adott toplista első 5 helyezettje.</p>
            <table class="form-table">
                <?php for ($i = 0; $i < 5; $i++): ?>
                    <tr><th><?php echo $i + 1; ?>.</th><td><select name="kompasz_home_top[]"><?php echo $opt($top[$i] ?? ''); ?></select></td></tr>
                <?php endfor; ?>
            </table>
            <h2>Elérhetőség</h2>
            <table class="form-table">
                <tr><th><label for="kompasz_email">E-mail cím a láblécben</label></th><td><input class="regular-text" id="kompasz_email" name="kompasz_email" value="<?php echo esc_attr(get_option('kompasz_email')); ?>"></td></tr>
            </table>
            <h2>Google-értékelések</h2>
            <p class="description">Az ügynökség adatlapján elég megadni a Google Cégprofil linkjét: az értékelés és a vélemények száma hetente automatikusan frissül a Google Places API-ból.
                Kulcs: Google Cloud Console → Places API (New) engedélyezése → Hitelesítő adatok → API-kulcs (korlátozd a Places API-ra).</p>
            <?php if (($_GET['kompasz_google'] ?? '') === 'started') echo '<div class="notice notice-success inline"><p>A frissítés elindult a háttérben.</p></div>'; ?>
            <table class="form-table">
                <tr><th><label for="kompasz_google_api_key">Google API-kulcs</label></th><td>
                    <?php if (defined('KOMPASZ_GOOGLE_API_KEY')): ?><em>A wp-config.php-ban van megadva.</em>
                    <?php else: ?><input class="regular-text" type="password" autocomplete="off" id="kompasz_google_api_key" name="kompasz_google_api_key" value="<?php echo esc_attr(get_option('kompasz_google_api_key')); ?>"><?php endif; ?>
                </td></tr>
                <tr><th>Utolsó heti frissítés</th><td><?php $t = (int) get_option('kompasz_google_last_run'); echo $t ? esc_html(wp_date('Y-m-d H:i', $t)) : 'még nem futott'; ?>
                    · következő: <?php $n = wp_next_scheduled(KOMPASZ_GOOGLE_HOOK); echo $n ? esc_html(wp_date('Y-m-d H:i', $n)) : '–'; ?>
                    <?php if (kompasz_google_key()) printf(' <a class="button" href="%s">Mindet frissítem most</a>', esc_url(wp_nonce_url(admin_url('admin-post.php?action=kompasz_google_sync'), 'kompasz_google_sync'))); ?></td></tr>
            </table>
            <h2>Térkép</h2>
            <p class="description">Az ügynökségek adatlapján: MapLibre GL JS + OpenFreeMap csempék, címkeresés: Nominatim (OpenStreetMap) – kulcs és számlázás nélkül.
                Akinek nincs pozíciója, annak a rendszer óránként legfeljebb 30 ügynökségnél a városa (és címe) alapján keres egyet.</p>
            <table class="form-table">
                <tr><th><label for="kompasz_map_style">Térképstílus (URL)</label></th><td><input class="large-text" id="kompasz_map_style" name="kompasz_map_style" placeholder="https://tiles.openfreemap.org/styles/liberty" value="<?php echo esc_attr(get_option('kompasz_map_style')); ?>">
                    <p class="description">Üresen: OpenFreeMap „liberty”. Más OpenFreeMap-stílus: …/styles/positron, …/styles/bright.</p></td></tr>
                <tr><th>Pozíció</th><td><?php $with = count(get_posts(['post_type' => 'ugynokseg', 'post_status' => 'publish', 'fields' => 'ids', 'numberposts' => -1, 'meta_key' => 'kompasz_lat'])); echo esc_html(sprintf('%d / %d ügynökségnél', $with, wp_count_posts('ugynokseg')->publish)); ?></td></tr>
            </table>
            <h2>Ajánlatkérő űrlap (Contact Form 7)</h2>
            <table class="form-table">
                <tr><th><label for="kompasz_cf7_form">Űrlap az ügynökségek adatlapján</label></th><td>
                    <?php $forms = kompasz_cf7_forms(); if ($forms === null): ?>
                        <em>A Contact Form 7 bővítmény nincs bekapcsolva.</em> Bekapcsolás után a rendszer létrehoz egy ajánlatkérő űrlapot, és itt kiválasztható.
                    <?php else: ?>
                        <select id="kompasz_cf7_form" name="kompasz_cf7_form"><option value="0">– nincs –</option>
                        <?php foreach ($forms as $fid => $title) printf('<option value="%d"%s>%s</option>', $fid, selected((int) get_option('kompasz_cf7_form'), $fid, false), esc_html($title)); ?></select>
                        <p class="description">Az ajánlatkérés a webhely adminisztrátori címére megy; előfizető ügynökségnél közvetlenül a cég e-mail címére (másolat az adminisztrátornak). Ügynökségenként az adatlapon felülírható.</p>
                    <?php endif; ?>
                </td></tr>
            </table>
            <h2>Projekt indítása (AI-ajánlatkérő)</h2>
            <p class="description">Külön oldal: <a href="<?php echo esc_url(kompasz_brief_url()); ?>" target="_blank"><?php echo esc_html(kompasz_brief_url()); ?></a> · megrendelői fiókok: <a href="<?php echo esc_url(kompasz_projects_url()); ?>" target="_blank">Projektjeim</a> · beérkezett projektek: <a href="<?php echo esc_url(admin_url('edit.php?post_type=' . KOMPASZ_BRIEF_TYPE)); ?>">Kompasz → Projektek</a>.
                Kulcs nélkül is működik, csak AI nélkül: gombokkal kérdez, és a látogató szövegét változtatás nélkül teszi a briefbe.</p>
            <table class="form-table">
                <tr><th><label for="kompasz_claude_api_key">Claude API-kulcs</label></th><td>
                    <?php if (defined('KOMPASZ_CLAUDE_API_KEY')): ?><em>A wp-config.php-ban van megadva.</em>
                    <?php else: ?><input class="regular-text" type="password" autocomplete="off" id="kompasz_claude_api_key" name="kompasz_claude_api_key" value="<?php echo esc_attr(get_option('kompasz_claude_api_key')); ?>">
                    <p class="description">platform.claude.com → API Keys. Biztonságosabb a wp-config.php-ban: <code>define('KOMPASZ_CLAUDE_API_KEY', '…');</code></p><?php endif; ?>
                </td></tr>
                <tr><th><label for="kompasz_ai_model">Modell</label></th><td><input class="regular-text" id="kompasz_ai_model" name="kompasz_ai_model" placeholder="claude-opus-5-5" value="<?php echo esc_attr(get_option('kompasz_ai_model')); ?>">
                    <p class="description">Üresen: claude-opus-5-5. Olcsóbb: claude-sonnet-5-5 vagy claude-haiku-5-5.</p></td></tr>
                <tr><th><label for="kompasz_ai_daily_limit">Napi AI-hívás korlát</label></th><td><input class="small-text" type="number" min="0" id="kompasz_ai_daily_limit" name="kompasz_ai_daily_limit" placeholder="500" value="<?php echo esc_attr(get_option('kompasz_ai_daily_limit')); ?>">
                    <span class="description">Ma: <?php echo (int) kompasz_ai_usage_today(); ?> hívás. Egy projekt kb. 4–8 hívás. 0 = nincs korlát.</span>
                    <?php $e = get_option('kompasz_ai_last_error'); if ($e) printf('<p class="description">Utolsó AI-hiba (%s): %s</p>', esc_html(wp_date('Y-m-d H:i', $e['at'])), esc_html($e['error'])); ?></td></tr>
                <tr><th>Ellenőrzés kiküldés előtt</th><td><input type="hidden" name="kompasz_brief_moderation" value="0"><label><input type="checkbox" name="kompasz_brief_moderation" value="1" <?php checked(get_option('kompasz_brief_moderation', '1'), '1'); ?>> A megerősített projekt csak adminisztrátori jóváhagyás után megy ki az ügynökségeknek (ajánlott indulásnál)</label></td></tr>
            </table>
            <h2>Keresőmotorok</h2>
            <p>Állapot: <strong><?php echo get_option('blog_public') ? 'az oldal indexelhető' : 'a keresőrobotok ki vannak tiltva (noindex, robots.txt)'; ?></strong>.
                Átállítás: <a href="<?php echo esc_url(admin_url('options-reading.php')); ?>">Beállítások → Olvasás → Keresőmotorok láthatósága</a>.</p>
            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}

// Ha a keresőrobotok ki vannak tiltva, HTTP fejlécben is jelezzük
add_action('send_headers', function () {
    if (!get_option('blog_public')) header('X-Robots-Tag: noindex, nofollow, noarchive', true);
});
