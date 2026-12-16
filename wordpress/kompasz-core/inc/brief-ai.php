<?php
// Projekt-brief (AI-ajánlatkérő): Claude API-hívás, a beszélgetés lépései, cégazonosítás és ügynökség-párosítás.
// A beszélgetés állapotát a böngésző tartja (mezők + üzenetek); a szerver minden lépésnél újraszámolja, mi a következő kérdés.
// Az AI csak kinyer és megfogalmaz: a kérdések sorrendjét és a választható értékeket a kód határozza meg (Clutch Project Brief mintájára).
if (!defined('ABSPATH')) exit;

const KOMPASZ_AI_ENDPOINT = 'https://api.anthropic.com/v1/messages';
const KOMPASZ_AI_VERSION = '2026-10-21';

/* ---------- Beállítások ---------- */

function kompasz_ai_key() {
    if (defined('KOMPASZ_CLAUDE_API_KEY') && KOMPASZ_CLAUDE_API_KEY) return (string) KOMPASZ_CLAUDE_API_KEY;
    return (string) get_option('kompasz_claude_api_key', '');
}

function kompasz_ai_model() {
    return (string) (get_option('kompasz_ai_model') ?: 'claude-opus-5-5');
}

/** Napi AI-hívás korlát (költségvédelem); 0 = nincs korlát */
function kompasz_ai_daily_limit() {
    $v = get_option('kompasz_ai_daily_limit', '');
    return $v === '' ? 500 : (int) $v;
}

function kompasz_ai_usage_today() {
    $u = (array) get_option('kompasz_ai_usage', []);
    return (int) ($u[gmdate('Y-m-d')] ?? 0);
}

function kompasz_ai_count_call() {
    $u = (array) get_option('kompasz_ai_usage', []);
    $d = gmdate('Y-m-d');
    $u[$d] = (int) ($u[$d] ?? 0) + 1;
    update_option('kompasz_ai_usage', array_slice($u, -14, null, true), false);
}

/** Óránkénti korlát látogatónként (IP-hash), hogy egy látogató ne égesse el a napi keretet */
function kompasz_ai_rate_ok($bucket = 'ai', $max = 40) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $k = 'kompasz_rl_' . $bucket . '_' . substr(md5($ip . wp_salt('nonce')), 0, 16);
    $n = (int) get_transient($k);
    if ($n >= $max) return false;
    set_transient($k, $n + 1, HOUR_IN_SECONDS);
    return true;
}

/* ---------- Claude API ---------- */

/**
 * Egy hívás strukturált (JSON-séma szerinti) válasszal. Visszaad: tömb vagy WP_Error.
 * Teszthez/fejlesztéshez a `kompasz_ai_mock` szűrő a hívás helyett választ adhat.
 */
function kompasz_ai_json($task, $system, $user, array $schema, $max_tokens = 4000) {
    $mock = apply_filters('kompasz_ai_mock', null, $task, $user, $schema);
    if ($mock !== null) return $mock;
    $key = kompasz_ai_key();
    if ($key === '') return new WP_Error('ai_off', 'Nincs megadva Claude API-kulcs.');
    $limit = kompasz_ai_daily_limit();
    if ($limit > 0 && kompasz_ai_usage_today() >= $limit) return new WP_Error('ai_limit', 'Elérte a napi AI-keretet.');
    if (!kompasz_ai_rate_ok()) return new WP_Error('ai_rate', 'Túl sok kérés ettől a látogatótól.');

    $model = kompasz_ai_model();
    $body = [
        'model' => $model,
        'max_tokens' => $max_tokens,
        'system' => $system,
        'messages' => [['role' => 'user', 'content' => $user]],
        // Rövid, gyors válaszok kellenek (a látogató vár): alacsony effort; a válasz a séma szerinti JSON
        'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
    ];
    $headers = ['content-type' => 'application/json', 'x-api-key' => $key, 'anthropic-version' => KOMPASZ_AI_VERSION];
    // Ha a modell biztonsági szűrője elutasítaná, a szerver magától egy tartalék modellen fut tovább
    if (in_array($model, ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-opus-5', 'claude-fable-5-2', 'claude-fable-5-1'], true)) {
        $body['fallbacks'] = 'default';
        $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
    }
    kompasz_ai_count_call();
    $r = wp_remote_post(KOMPASZ_AI_ENDPOINT, ['timeout' => 60, 'headers' => $headers, 'body' => wp_json_encode($body)]);
    if (is_wp_error($r)) return new WP_Error('ai_http', $r->get_error_message());
    $code = (int) wp_remote_retrieve_response_code($r);
    $res = json_decode((string) wp_remote_retrieve_body($r), true);
    if ($code !== 200 || !is_array($res)) {
        $msg = $res['error']['message'] ?? ('HTTP ' . $code);
        update_option('kompasz_ai_last_error', ['at' => time(), 'task' => $task, 'error' => mb_substr((string) $msg, 0, 300)], false);
        return new WP_Error('ai_api', $msg);
    }
    $stop = $res['stop_reason'] ?? '';
    if ($stop === 'refusal' || $stop === 'max_tokens') return new WP_Error('ai_' . $stop, 'Az AI nem adott teljes választ (' . $stop . ').');
    foreach ((array) ($res['content'] ?? []) as $block) {
        if (($block['type'] ?? '') !== 'text') continue;
        $data = json_decode((string) $block['text'], true);
        if (is_array($data)) return $data;
    }
    return new WP_Error('ai_parse', 'Az AI válasza nem értelmezhető.');
}

/* ---------- Szótárak (a választható értékek; az AI csak ezek közül választhat) ---------- */

function kompasz_brief_options() {
    return [
        'stage' => ['otlet' => 'Még csak ötlet', 'indul' => 'Most indulna, nincs még semmi', 'fut' => 'Már fut, javítani kell', 'atvetel' => 'Ügynökséget váltanék'],
        'budget' => ['b1' => '300 ezer Ft alatt', 'b2' => '300 ezer – 1 millió Ft', 'b3' => '1–3 millió Ft', 'b4' => '3 millió Ft felett', 'b0' => 'Még nem tudom'],
        'start' => ['azonnal' => 'Azonnal', '1ho' => '1 hónapon belül', '3ho' => '1–3 hónapon belül', 'rugalmas' => 'Rugalmas'],
        'billing' => ['havi' => 'Folyamatos, havi díjas', 'projekt' => 'Egyszeri projekt', 'nemtudom' => 'Még nem tudom'],
        'place' => ['tavoli' => 'Távoli együttműködés is jó', 'helyi' => 'Fontos, hogy a közelben legyen'],
        'size' => ['1-9' => '1–9 fő', '10-49' => '10–49 fő', '50-249' => '50–249 fő', '250+' => '250 fő felett'],
    ];
}

/** Költségkeret felső határa forintban (a párosításhoz) */
function kompasz_brief_budget_max($b) {
    return ['b1' => 300000, 'b2' => 1000000, 'b3' => 3000000, 'b4' => PHP_INT_MAX][$b] ?? 0;
}

/** A választható szolgáltatások: a toplistás szolgáltatások (fejléc-sorrend) */
function kompasz_brief_services() {
    $out = [];
    foreach (kompasz_categories() as $c) $out[(string) $c->term_id] = kompasz_term_meta($c, 'kompasz_short', $c->name);
    return $out;
}

function kompasz_brief_industries() {
    $t = get_terms(['taxonomy' => 'iparag', 'hide_empty' => false, 'orderby' => 'name']);
    return is_wp_error($t) ? [] : array_values(array_filter(wp_list_pluck($t, 'name')));
}

function kompasz_brief_languages() {
    $t = get_terms(['taxonomy' => 'nyelv', 'hide_empty' => false, 'orderby' => 'name']);
    $names = is_wp_error($t) ? [] : wp_list_pluck($t, 'name');
    // Egy nyelv egyszer (a „magyar” és „Magyar” ugyanaz)
    $seen = []; $out = [];
    foreach ($names as $n) { $k = mb_strtolower(trim($n)); if ($k !== '' && !isset($seen[$k])) { $seen[$k] = 1; $out[] = mb_strtolower(trim($n)); } }
    if (!in_array('magyar', $out, true)) array_unshift($out, 'magyar');
    return $out;
}

/* ---------- Elérhetőség kiszűrése (az AI és az ügynökségek nem kapják meg) ---------- */

function kompasz_brief_scrub($text) {
    $t = (string) $text;
    $t = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[e-mail eltávolítva]', $t);
    $t = preg_replace('/(?:\+|00)?\d[\d \-\/().]{7,}\d/', '[telefonszám eltávolítva]', $t);
    return $t;
}

/* ---------- A lépések (Clutch Project Brief sorrendje) ---------- */

/** Üres mezők a beszélgetés kezdetén */
function kompasz_brief_empty_fields() {
    return [
        'services' => [], 'title' => '', 'summary' => '', 'goals' => [], 'deliverables' => [], 'stage' => '', 'budget' => '',
        'start' => '', 'billing' => '', 'place' => '', 'city' => '', 'lang' => 'magyar', 'industry' => '', 'questions' => [],
        'website' => '', 'email' => '', 'company' => ['name' => '', 'domain' => '', 'size' => '', 'industry' => '', 'about' => '', 'confirmed' => false],
        'described' => false, 'followups' => 0, 'skipped' => [], 'brief_ok' => false, 'agencies' => [], 'preselect' => 0,
    ];
}

/** A böngészőből jött mezők tisztítása: csak ismert kulcs, ismert érték, korlátozott hossz */
function kompasz_brief_clean_fields($in) {
    $f = kompasz_brief_empty_fields();
    $in = is_array($in) ? $in : [];
    $o = kompasz_brief_options();
    $svc = kompasz_brief_services();
    $f['services'] = array_values(array_unique(array_filter(array_map('strval', (array) ($in['services'] ?? [])), function ($id) use ($svc) { return isset($svc[$id]); })));
    foreach (['title' => 160, 'summary' => 2500, 'city' => 80, 'industry' => 120, 'website' => 200] as $k => $len) $f[$k] = mb_substr(sanitize_textarea_field((string) ($in[$k] ?? '')), 0, $len);
    foreach (['goals', 'deliverables', 'questions'] as $k) $f[$k] = array_slice(array_values(array_filter(array_map(function ($s) { return mb_substr(sanitize_text_field((string) $s), 0, 300); }, (array) ($in[$k] ?? [])))), 0, 8);
    foreach (['stage', 'budget', 'start', 'billing', 'place'] as $k) $f[$k] = isset($o[$k][(string) ($in[$k] ?? '')]) ? (string) $in[$k] : '';
    $lang = mb_strtolower(sanitize_text_field((string) ($in['lang'] ?? 'magyar')));
    $f['lang'] = in_array($lang, kompasz_brief_languages(), true) ? $lang : 'magyar';
    $f['email'] = sanitize_email((string) ($in['email'] ?? ''));
    $c = (array) ($in['company'] ?? []);
    $f['company'] = [
        'name' => mb_substr(sanitize_text_field((string) ($c['name'] ?? '')), 0, 160),
        'domain' => mb_substr(sanitize_text_field((string) ($c['domain'] ?? '')), 0, 120),
        'size' => isset($o['size'][(string) ($c['size'] ?? '')]) ? (string) $c['size'] : '',
        'industry' => mb_substr(sanitize_text_field((string) ($c['industry'] ?? '')), 0, 120),
        'about' => mb_substr(sanitize_text_field((string) ($c['about'] ?? '')), 0, 400),
        'confirmed' => !empty($c['confirmed']),
    ];
    $f['described'] = !empty($in['described']);
    $f['followups'] = min(3, (int) ($in['followups'] ?? 0));
    $f['skipped'] = array_values(array_intersect((array) ($in['skipped'] ?? []), ['goals', 'stage', 'budget', 'start', 'billing', 'place', 'company']));
    $f['brief_ok'] = !empty($in['brief_ok']);
    $f['agencies'] = array_slice(array_values(array_unique(array_filter(array_map('absint', (array) ($in['agencies'] ?? []))))), 0, 5);
    $pre = absint($in['preselect'] ?? 0);
    $f['preselect'] = $pre && get_post_type($pre) === 'ugynokseg' && get_post_status($pre) === 'publish' ? $pre : 0;
    return $f;
}

/** A következő lépés a kitöltöttség alapján */
function kompasz_brief_next_step(array $f) {
    if (!$f['described']) return 'describe';
    if (!$f['services']) return 'services';
    if (!$f['goals'] && !in_array('goals', $f['skipped'], true)) return 'goals';
    if ($f['stage'] === '' && !in_array('stage', $f['skipped'], true)) return 'stage';
    if ($f['budget'] === '') return 'budget';
    if ($f['start'] === '') return 'start';
    if ($f['billing'] === '' && !in_array('billing', $f['skipped'], true)) return 'billing';
    if ($f['place'] === '') return 'place';
    if ($f['place'] === 'helyi' && $f['city'] === '') return 'city';
    if (!$f['company']['confirmed'] && !in_array('company', $f['skipped'], true)) return $f['company']['name'] !== '' ? 'company_confirm' : 'company';
    if (!$f['brief_ok']) return 'brief';
    if (!$f['agencies']) return 'agencies';
    return 'contact';
}

/** A lépés kérdése és a gyorsválaszok (a böngésző gombként mutatja) */
function kompasz_brief_step_prompt($step, array $f) {
    $o = kompasz_brief_options();
    $chips = function ($k) use ($o) { $out = []; foreach ($o[$k] as $v => $l) $out[] = ['value' => $v, 'label' => $l]; return $out; };
    switch ($step) {
        case 'describe': return ['text' => 'Szia! Mesélj a projektedről a saját szavaiddal: mivel foglalkozik a céged, mi most a helyzet, és miben kérsz segítséget? Minél többet írsz, annál pontosabb ajánlatot kapsz.', 'input' => 'text'];
        case 'services':
            $out = []; foreach (kompasz_brief_services() as $id => $l) $out[] = ['value' => (string) $id, 'label' => $l];
            return ['text' => 'Milyen szolgáltatásra keresel ügynökséget? Többet is választhatsz.', 'chips' => $out, 'multi' => true, 'input' => 'chips'];
        case 'goals': return ['text' => 'Mi lenne a siker? Például: több ajánlatkérés, nagyobb webshop-forgalom, jobb Google-helyezés, ismertebb márka.', 'input' => 'text', 'skip' => true];
        case 'stage': return ['text' => 'Hol tart most a projekt?', 'chips' => $chips('stage'), 'input' => 'chips', 'skip' => true];
        case 'budget':
            $hint = $f['billing'] === 'havi' ? ' (havi keret)' : '';
            return ['text' => 'Mekkora költségkerettel számolsz' . $hint . '? Elég egy hozzávetőleges sáv – az ügynökségek ehhez igazítják az ajánlatot.', 'chips' => $chips('budget'), 'input' => 'chips'];
        case 'start': return ['text' => 'Mikor szeretnéd elkezdeni?', 'chips' => $chips('start'), 'input' => 'chips'];
        case 'billing': return ['text' => 'Folyamatos, havi együttműködést vagy egyszeri projektet keresel?', 'chips' => $chips('billing'), 'input' => 'chips', 'skip' => true];
        case 'place': return ['text' => 'Fontos, hogy az ügynökség a közelben legyen, vagy jó a távoli együttműködés is?', 'chips' => $chips('place'), 'input' => 'chips'];
        case 'city': return ['text' => 'Melyik városban vagy környéken keressünk?', 'input' => 'text'];
        case 'company': return ['text' => 'Melyik cégnek keresel ügynökséget? Add meg a céges e-mail-címedet vagy a weboldalt, és megkeresem a cég adatait (név, iparág, létszám) – így az ügynökségek pontosabban tudnak ajánlatot adni.', 'input' => 'company', 'skip' => true];
        case 'company_confirm':
            $c = $f['company'];
            $line = trim(implode(' · ', array_filter([$c['name'], $c['industry'], $o['size'][$c['size']] ?? '', $c['domain']])));
            return ['text' => 'Ezt találtam: ' . rtrim($line . ($c['about'] ? ' – ' . $c['about'] : ''), '.') . '. Ez a te céged?', 'input' => 'company_confirm',
                'chips' => [['value' => 'yes', 'label' => 'Igen, ez az'], ['value' => 'edit', 'label' => 'Javítom']]];
        case 'brief': return ['text' => 'Elkészítettem a projekt-briefet. Nézd át, és bármit átírhatsz benne. Az elérhetőségedet nem tartalmazza: az ügynökségek csak akkor kapják meg, ha jelzik, hogy érdekli őket a munka.', 'input' => 'brief'];
        case 'agencies': return ['text' => 'Ezek az ügynökségek illenek a legjobban a projektedhez. Legfeljebb 5-öt jelölhetsz be – nekik küldjük el a briefet.', 'input' => 'agencies'];
        case 'contact': return ['text' => 'Utolsó lépés: hova küldjük az ajánlatokat? A megadott e-mail-címmel létrehozzuk a fiókodat, ahol követheted a válaszokat. Jelszó nem kell: e-mailben kapsz belépőlinket.', 'input' => 'contact'];
    }
    return ['text' => '', 'input' => 'text'];
}

/* ---------- AI: kinyerés a látogató saját szövegéből ---------- */

function kompasz_brief_extract_schema() {
    $o = kompasz_brief_options();
    $enum = function ($k) use ($o) { return ['type' => 'string', 'enum' => array_merge([''], array_keys($o[$k]))]; };
    $svc = array_keys(kompasz_brief_services());
    return [
        'type' => 'object',
        'properties' => [
            'ack' => ['type' => 'string', 'description' => 'Egy rövid, barátságos mondat magyarul, tegezve, ami visszaadja, mit értettél meg a válaszból. Kérdést ne tegyél bele.'],
            'needs_more' => ['type' => 'boolean', 'description' => 'Igaz, ha a leírásból még az sem derül ki, milyen szolgáltatás vagy milyen probléma megoldása kell.'],
            'followup' => ['type' => 'string', 'description' => 'Ha needs_more igaz: egy rövid pontosító kérdés magyarul, tegezve. Különben üres.'],
            'services' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $svc ?: ['0']]],
            'title' => ['type' => 'string', 'description' => 'A projekt rövid címe (legfeljebb 80 karakter), ha kiderül; különben üres.'],
            'summary' => ['type' => 'string', 'description' => 'A projekt 2–4 mondatos összefoglalója az ügynökségeknek, harmadik személyben, elérhetőség nélkül; ha nincs elég adat, üres.'],
            'goals' => ['type' => 'array', 'items' => ['type' => 'string']],
            'deliverables' => ['type' => 'array', 'items' => ['type' => 'string']],
            'stage' => $enum('stage'), 'budget' => $enum('budget'), 'start' => $enum('start'), 'billing' => $enum('billing'), 'place' => $enum('place'),
            'city' => ['type' => 'string'],
            'industry' => ['type' => 'string', 'description' => 'A megrendelő iparága a megadott listából, ha kiderül; különben üres.'],
        ],
        'required' => ['ack', 'needs_more', 'followup', 'services', 'title', 'summary', 'goals', 'deliverables', 'stage', 'budget', 'start', 'billing', 'place', 'city', 'industry'],
        'additionalProperties' => false,
    ];
}

function kompasz_brief_system_prompt() {
    $o = kompasz_brief_options();
    $lines = [];
    foreach (['stage', 'budget', 'start', 'billing', 'place'] as $k) {
        $vals = []; foreach ($o[$k] as $v => $l) $vals[] = "$v = $l";
        $lines[] = "$k: " . implode('; ', $vals);
    }
    $svc = []; foreach (kompasz_brief_services() as $id => $l) $svc[] = "$id = $l";
    return "Egy magyar ügynökségkereső oldal (Kompasz) projekt-brief asszisztense vagy. A látogató saját szavaival írja le, milyen ügynökséget keres; "
        . "a feladatod, hogy a válaszaiból kinyerd a projekt adatait a megadott mezőkbe.\n"
        . "Szabályok:\n- Csak azt töltsd ki, ami a szövegből kiderül vagy egyértelműen következik; amit nem tudsz, hagyd üresen (üres szöveg, üres lista).\n"
        . "- A felsorolt mezőknél csak a megadott kódok egyikét használd.\n- Az összegeket forintban értelmezd; havi keretnél a havi összeg alapján válassz sávot.\n"
        . "- Nevet, e-mail-címet, telefonszámot soha ne írj a mezőkbe.\n- Ha a látogató meglévő adatot pontosít, az újat add vissza.\n"
        . "- Az „ack” mondat rövid és természetes legyen, ne ismételd vissza szó szerint a látogatót.\n\n"
        . "Szolgáltatások (services, kód = név): " . implode('; ', $svc) . "\n" . implode("\n", $lines) . "\n"
        . "Iparágak (industry): " . implode('; ', array_slice(kompasz_brief_industries(), 0, 80));
}

/** A látogató szabad szöveges válasza → mezők frissítése. Visszaad: [mezők, ack, followup] */
function kompasz_brief_apply_text(array $f, $step, $text) {
    $text = kompasz_brief_scrub(mb_substr(trim((string) $text), 0, 3000));
    $known = $f;
    unset($known['skipped'], $known['agencies'], $known['email'], $known['brief_ok'], $known['followups'], $known['described'], $known['preselect']);
    $user = "Eddig ismert adatok (JSON):\n" . wp_json_encode($known, JSON_UNESCAPED_UNICODE) . "\n\nAz aktuális kérdés témája: $step\nA látogató válasza:\n" . $text;
    $ai = kompasz_ai_json('extract', kompasz_brief_system_prompt(), $user, kompasz_brief_extract_schema(), 3000);
    $ack = ''; $followup = '';
    if (is_wp_error($ai)) {
        // AI nélkül: a szöveg a lépés mezőjébe kerül, a többit gombokkal kérdezzük
        if ($step === 'describe') { $f['summary'] = $f['summary'] ?: $text; $f['title'] = $f['title'] ?: wp_trim_words($text, 8, '…'); $f['described'] = true; }
        elseif ($step === 'goals') $f['goals'][] = $text;
        elseif ($step === 'city') $f['city'] = mb_substr(sanitize_text_field($text), 0, 80);
        else $f['summary'] = trim($f['summary'] . "\n" . $text);
        return [$f, '', '', $ai->get_error_code()];
    }
    $clean = kompasz_brief_clean_fields(array_merge($f, array_filter([
        'services' => array_values(array_unique(array_merge($f['services'], (array) ($ai['services'] ?? [])))),
        'title' => $ai['title'] ?? '', 'summary' => $ai['summary'] ?? '', 'goals' => $ai['goals'] ?? [], 'deliverables' => $ai['deliverables'] ?? [],
        'stage' => $ai['stage'] ?? '', 'budget' => $ai['budget'] ?? '', 'start' => $ai['start'] ?? '', 'billing' => $ai['billing'] ?? '',
        'place' => $ai['place'] ?? '', 'city' => $ai['city'] ?? '', 'industry' => $ai['industry'] ?? '',
    ], function ($v) { return $v !== '' && $v !== []; })));
    if ($step === 'city' && $clean['city'] === '') $clean['city'] = mb_substr(sanitize_text_field($text), 0, 80);
    if ($step === 'goals' && !$clean['goals']) $clean['goals'] = [$text];
    $ack = sanitize_text_field((string) ($ai['ack'] ?? ''));
    if ($step === 'describe') {
        if (!empty($ai['needs_more']) && $f['followups'] < 1 && trim((string) ($ai['followup'] ?? '')) !== '') {
            $clean['followups'] = $f['followups'] + 1;
            $clean['summary'] = $clean['summary'] ?: $text;
            return [$clean, $ack, sanitize_text_field($ai['followup']), ''];
        }
        $clean['described'] = true;
        if ($clean['summary'] === '') $clean['summary'] = $text;
    }
    return [$clean, $ack, $followup, ''];
}

/* ---------- Cégazonosítás: céges e-mail / weboldal → név, iparág, létszám ---------- */

function kompasz_brief_freemail($domain) {
    return in_array($domain, ['gmail.com', 'googlemail.com', 'freemail.hu', 'citromail.hu', 'hotmail.com', 'outlook.com', 'outlook.hu', 'live.com', 'yahoo.com',
        'icloud.com', 'me.com', 't-online.hu', 'vipmail.hu', 'indamail.hu', 'invitel.hu', 'upcmail.hu', 'gmx.net', 'gmx.com', 'proton.me', 'protonmail.com'], true);
}

/** A cég weboldalának szövege (címlap + rólunk/kapcsolat, ha van), legfeljebb ~8000 karakter */
function kompasz_brief_site_text($domain) {
    $out = '';
    foreach (['https://' . $domain . '/', 'https://' . $domain . '/rolunk/', 'https://' . $domain . '/kapcsolat/'] as $i => $url) {
        $r = wp_safe_remote_get($url, ['timeout' => 8, 'redirection' => 3, 'limit_response_size' => 400000, 'user-agent' => 'KompaszBot/1.0 (+' . home_url('/') . ')']);
        if (is_wp_error($r) || (int) wp_remote_retrieve_response_code($r) !== 200) { if ($i === 0) return ''; continue; }
        $html = (string) wp_remote_retrieve_body($r);
        $title = preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m) ? trim(html_entity_decode($m[1])) : '';
        $desc = preg_match('/<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']*)/i', $html, $m) ? html_entity_decode($m[1]) : '';
        $html = preg_replace('#<(script|style|noscript|svg)[^>]*>.*?</\1>#is', ' ', $html);
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8')));
        $out .= "\n[$url] $title. $desc\n" . mb_substr($text, 0, $i === 0 ? 5000 : 1500);
    }
    return mb_substr($out, 0, 8000);
}

/** Visszaad: ['company' => [...], 'email' => ..., 'note' => ...] */
function kompasz_brief_lookup_company($input, array $f) {
    $input = trim((string) $input);
    $email = is_email($input) ? sanitize_email($input) : '';
    $domain = '';
    if ($email) {
        $domain = strtolower(substr(strrchr($email, '@'), 1));
        if (kompasz_brief_freemail($domain)) return ['company' => $f['company'], 'email' => $email, 'note' => 'freemail'];
    } else {
        $domain = kompasz_domain(preg_match('#^https?://#i', $input) ? $input : 'https://' . $input);
    }
    if (!$domain || !preg_match('/^[a-z0-9.\-]+\.[a-z]{2,}$/i', $domain)) {
        // Nem e-mail, nem domain: cégnévnek vesszük
        $c = $f['company']; $c['name'] = mb_substr(sanitize_text_field($input), 0, 160);
        return ['company' => $c, 'email' => '', 'note' => 'name'];
    }
    if (!kompasz_ai_rate_ok('lookup', 20)) return ['company' => $f['company'], 'email' => $email, 'note' => 'rate'];
    $company = ['name' => '', 'domain' => $domain, 'size' => '', 'industry' => '', 'about' => '', 'confirmed' => false];
    $site = kompasz_brief_site_text($domain);
    if ($site !== '') {
        $o = kompasz_brief_options();
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['name', 'industry', 'size', 'about'], 'properties' => [
            'name' => ['type' => 'string', 'description' => 'A cég neve (márkanév vagy cégnév), ha kiderül.'],
            'industry' => ['type' => 'string', 'description' => 'Az iparág a megadott listából; ha egyik sem illik, üres.'],
            'size' => ['type' => 'string', 'enum' => array_merge([''], array_keys($o['size'])), 'description' => 'Becsült létszámsáv, csak ha a szöveg alapján megalapozott (pl. „több mint 200 munkatárs”, karrier-oldal, telephelyek); különben üres.'],
            'about' => ['type' => 'string', 'description' => 'Egy rövid mondat magyarul arról, mivel foglalkozik a cég.'],
        ]];
        $sys = 'Egy cég weboldalának szövegéből azonosítod a céget. Csak a szövegből kiderülő adatot add meg, ne találj ki semmit. Iparágak: ' . implode('; ', array_slice(kompasz_brief_industries(), 0, 80));
        $ai = kompasz_ai_json('company', $sys, "Domain: $domain\n" . $site, $schema, 1500);
        if (!is_wp_error($ai)) {
            $company['name'] = mb_substr(sanitize_text_field((string) $ai['name']), 0, 160);
            $company['industry'] = mb_substr(sanitize_text_field((string) $ai['industry']), 0, 120);
            $company['size'] = isset($o['size'][(string) $ai['size']]) ? (string) $ai['size'] : '';
            $company['about'] = mb_substr(sanitize_text_field((string) $ai['about']), 0, 300);
        }
    }
    if ($company['name'] === '') $company['name'] = ucfirst(preg_replace('/\.[a-z]+$/i', '', $domain));
    return ['company' => $company, 'email' => $email, 'note' => $site === '' ? 'nosite' : 'ok'];
}

/* ---------- AI: a brief megfogalmazása ---------- */

function kompasz_brief_compose(array $f, array $history) {
    $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['title', 'summary', 'goals', 'deliverables', 'questions'], 'properties' => [
        'title' => ['type' => 'string', 'description' => 'Rövid, konkrét projektcím (legfeljebb 80 karakter).'],
        'summary' => ['type' => 'string', 'description' => '3–5 mondatos összefoglaló az ügynökségeknek: kiinduló helyzet, feladat, elvárás. Harmadik személyben, elérhetőség nélkül.'],
        'goals' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '2–4 mérhető vagy konkrét cél.'],
        'deliverables' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'A várt feladatok, eredménytermékek (3–6 pont).'],
        'questions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '2–3 kérdés, amire a megrendelő az ügynökségek ajánlatában választ vár.'],
    ]];
    $talk = [];
    foreach (array_slice($history, -16) as $m) {
        if (($m['role'] ?? '') === 'user') $talk[] = '- ' . kompasz_brief_scrub(mb_substr((string) ($m['text'] ?? ''), 0, 1500));
    }
    $known = $f; unset($known['email'], $known['agencies'], $known['skipped'], $known['preselect']);
    $user = "A projekt adatai (JSON):\n" . wp_json_encode($known, JSON_UNESCAPED_UNICODE) . "\n\nA látogató saját szavai:\n" . implode("\n", $talk);
    $sys = 'Projekt-briefet írsz ügynökségeknek egy magyar ügynökségkereső oldalon. Magyarul, tárgyilagosan, tömören írj; csak a megadott adatokra támaszkodj, ne találj ki számokat. Nevet, e-mail-címet, telefonszámot ne írj bele.';
    $ai = kompasz_ai_json('brief', $sys, $user, $schema, 4000);
    if (is_wp_error($ai)) {
        if ($f['title'] === '') $f['title'] = wp_trim_words($f['summary'], 8, '…');
        return $f;
    }
    return kompasz_brief_clean_fields(array_merge($f, [
        'title' => $ai['title'] ?: $f['title'], 'summary' => kompasz_brief_scrub($ai['summary'] ?: $f['summary']),
        'goals' => $ai['goals'] ?: $f['goals'], 'deliverables' => $ai['deliverables'] ?: $f['deliverables'], 'questions' => $ai['questions'] ?? [],
    ]));
}

/* ---------- Ügynökség-párosítás (szabályalapú, indoklással) ---------- */

/** Tesztcégek és a listából kizárt ügynökségek nem kerülnek ajánlásba */
function kompasz_brief_excluded($a) {
    if (preg_match('/\bteszt\b|\btest\b/iu', $a['name'])) return true;
    return (bool) apply_filters('kompasz_brief_exclude', false, $a);
}

/** Az ügynökség minimum árszintje forintban (pl. „havi 150 000 Ft-tól” → 150000); 0, ha nem értelmezhető */
function kompasz_brief_price_floor($s) {
    $s = mb_strtolower((string) $s);
    if (!preg_match('/(\d[\d\s.]*)\s*(millió|m\b|ezer|e\b)?/u', $s, $m)) return 0;
    $n = (float) str_replace([' ', '.', "\xc2\xa0"], '', $m[1]);
    $mul = isset($m[2]) && $m[2] !== '' ? (in_array($m[2], ['millió', 'm'], true) ? 1000000 : 1000) : 1;
    return (int) ($n * $mul);
}

/**
 * Pontozás: szolgáltatás-egyezés, toplista-helyezés, értékelés, helyszín, nyelv, iparág, ár és méret.
 * Visszaad: legfeljebb $limit ügynökség [id, name, city, rating, count, logo, link, score, reasons[]], a kiválasztott ügynökség mindig benne.
 */
function kompasz_brief_match(array $f, $limit = 9) {
    if (!$f['services']) return [];
    $want = array_map('intval', $f['services']);
    $pos = []; $cands = [];
    foreach ($want as $tid) {
        $term = get_term($tid, 'szolgaltatas');
        if (!$term || is_wp_error($term)) continue;
        $i = 0;
        foreach (kompasz_list($term) as $a) {
            if (kompasz_brief_excluded($a)) continue;
            $i++;
            $pos[$a['id']][$tid] = $i;
            $cands[$a['id']] = $a;
        }
    }
    $o = kompasz_brief_options();
    $budget_max = kompasz_brief_budget_max($f['budget']);
    $industry = mb_strtolower($f['company']['industry'] ?: $f['industry']);
    $out = [];
    foreach ($cands as $id => $a) {
        $score = 0; $why = [];
        $hit = count($pos[$id]);
        $score += 40 * $hit / max(1, count($want));
        if ($hit === count($want) && count($want) > 1) $why[] = 'minden kért szolgáltatást vállal';
        $best = min($pos[$id]);
        $score += 25 * (1 - min($best, 60) / 60);
        if ($best <= 10) $why[] = sprintf('#%d a toplistán', $best);
        if ($a['rating']) {
            $score += max(0, ($a['rating'] - 3.5)) * 6 + min(8, log(1 + $a['google_count']) * 1.6);
            if ($a['rating'] >= 4.8 && $a['google_count'] >= 20) $why[] = sprintf('%s/5 értékelés, %d vélemény', kompasz_num($a['rating']), $a['google_count']);
        }
        if ($f['place'] === 'helyi' && $f['city'] !== '') {
            $c = mb_strtolower($f['city']);
            if (mb_stripos(mb_strtolower($a['city']), $c) !== false) { $score += 18; $why[] = 'a közelben van (' . $a['city'] . ')'; }
            elseif ($a['county'] && mb_stripos(mb_strtolower($a['county']), $c) !== false) { $score += 8; $why[] = 'azonos megyében'; }
            else $score -= 8;
        }
        if ($f['lang'] !== 'magyar') {
            $langs = array_map('mb_strtolower', $a['languages']);
            if (in_array($f['lang'], $langs, true)) { $score += 10; $why[] = $f['lang'] . ' nyelven is dolgozik'; } else $score -= 25;
        }
        if ($industry !== '') {
            foreach ($a['industries'] as $t) if (mb_strtolower($t->name) === $industry) { $score += 10; $why[] = 'van tapasztalata: ' . $t->name; break; }
        }
        $floor = kompasz_brief_price_floor($a['price_min']);
        if ($floor && $budget_max && $budget_max !== PHP_INT_MAX && $floor > $budget_max) $score -= 15;
        $size = $f['company']['size'];
        if ($size === '250+' && $a['team_bucket'] === '1–10 fő') $score -= 5;
        if (($size === '250+' || $size === '50-249') && in_array($a['team_bucket'], ['51–200 fő', '200+ fő'], true)) { $score += 4; $why[] = 'nagyobb cégekhez méretezett csapat'; }
        if ($f['preselect'] === $id) { $score += 1000; array_unshift($why, 'ezt az ügynökséget választottad'); }
        $out[] = ['id' => $id, 'name' => $a['name'], 'city' => $a['city'], 'rating' => $a['rating'], 'count' => $a['google_count'], 'logo' => $a['logo'],
            'initials' => $a['initials'], 'link' => $a['link'], 'team' => $a['team'], 'price' => $a['price_min'], 'score' => round($score, 1),
            'reasons' => array_slice($why, 0, 3), 'has_email' => is_email($a['email']) ? true : false];
    }
    usort($out, function ($x, $y) { return [$y['score'], $x['name']] <=> [$x['score'], $y['name']]; });
    return array_slice($out, 0, $limit);
}
