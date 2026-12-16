<?php
// Projekt indítása (AI-ajánlatkérő) – végigjátssza a beszélgetést a REST-végponton, AI-val (mock) és AI nélkül,
// majd beküld, megerősít és kiküld. Futtatás: wp eval-file scripts/wp/brief-test.php
if (!defined('WP_CLI')) exit(1);

$fail = 0;
$ok = function ($cond, $msg) use (&$fail) { if ($cond) WP_CLI::log("OK $msg"); else { WP_CLI::warning("HIBA: $msg"); $fail++; } };
$mails = [];
add_filter('pre_wp_mail', function ($null, $atts) use (&$mails) { $mails[] = $atts; return true; }, 10, 2);

$svc = kompasz_categories()[0];
$sid = (string) $svc->term_id;
$agency = kompasz_list($svc)[0];
update_post_meta($agency['id'], 'kompasz_email', 'ugynokseg@example.com');

// Ál-AI: a valódi API helyett determinisztikus válasz (a séma szerint)
$mock = function ($null, $task) use ($sid) {
    if ($task === 'extract') return ['ack' => 'Értem, webshopod van, és több rendelést szeretnél Google Ads-szel.', 'needs_more' => false, 'followup' => '',
        'services' => [$sid], 'title' => 'Google Ads kampány webshophoz', 'summary' => 'Kozmetikai webshop, a hirdetések drágák, kevés a vásárlás. Havi 500 ezer forint keretből több rendelést szeretnének.',
        'goals' => ['Több online rendelés'], 'deliverables' => [], 'stage' => 'fut', 'budget' => 'b2', 'start' => '', 'billing' => 'havi', 'place' => '', 'city' => '', 'industry' => ''];
    if ($task === 'company') return ['name' => 'Példa Kft.', 'industry' => '', 'size' => '10-49', 'about' => 'Kozmetikai webshop.'];
    if ($task === 'brief') return ['title' => 'Google Ads kampány kozmetikai webshophoz', 'summary' => 'A megrendelő kozmetikai webshopot üzemeltet. A jelenlegi kampányok drágák, kevés a vásárlás; havi 500 ezer forintos keretből több rendelést várnak.',
        'goals' => ['Több rendelés', 'Alacsonyabb költség/rendelés'], 'deliverables' => ['Fiókaudit', 'Kampányok újraépítése'], 'questions' => ['Milyen díjazással dolgoztok?']];
    return null;
};

$call = function ($route, $body) {
    $req = new WP_REST_Request('POST', '/kompasz/v1/projekt/' . $route);
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode($body));
    $res = rest_do_request($req);
    return [$res->get_status(), $res->get_data()];
};

// --- 1. Beszélgetés AI-val ---
add_filter('kompasz_ai_mock', $mock, 10, 2);
$hist = [];
$st = ['fields' => ['preselect' => $agency['id']], 'history' => []];
$step = function ($action, $value = '', $user = '') use ($call, &$st, &$hist) {
    if ($user !== '') $hist[] = ['role' => 'user', 'text' => $user];
    [$code, $d] = $call('lepes', ['fields' => $st['fields'], 'history' => $hist, 'action' => $action, 'value' => $value, 'composed' => $st['composed'] ?? false]);
    if ($code !== 200) WP_CLI::error("lepes $action: HTTP $code " . wp_json_encode($d));
    foreach ($d['messages'] as $m) $hist[] = ['role' => 'assistant', 'text' => $m];
    $st['fields'] = $d['fields']; $st['composed'] = $d['composed'] ?? false; $st['matches'] = $d['matches'] ?? null;
    return $d;
};
$d = $step('start');
$ok($d['step'] === 'describe' && strpos($d['messages'][0], 'saját szavaiddal') !== false, 'indulás: a saját szavaival írja le a projektet');
$d = $step('text', 'Kozmetikai webshopunk van, a Google Ads drága és kevés a vásárlás. Havi 500 ezer forintból szeretnénk több rendelést. info@pelda.hu, +36 30 123 4567', 'leírás');
$ok($d['step'] === 'start' && $st['fields']['budget'] === 'b2' && in_array($sid, $st['fields']['services'], true), 'az AI kinyerte a szolgáltatást és a keretet, a következő kérdés: kezdés (' . $d['step'] . ')');
$ok(strpos($d['messages'][0], 'Értem') === 0, 'visszajelzés a megértettekről');
$d = $step('choice', 'azonnal', 'Azonnal');
$ok($d['step'] === 'place', 'helyszín kérdés');
$d = $step('choice', 'tavoli', 'Távoli');
$ok($d['step'] === 'company', 'cégazonosítás kérdés');
$d = $step('company', ['lookup' => 'gipsz@gmail.com'], 'gipsz@gmail.com');
$ok($d['step'] === 'company' && strpos(implode(' ', $d['messages']), 'magán e-mail') !== false, 'magán e-mail-címből nem azonosít céget');
$d = $step('company', ['name' => 'Példa Kft.', 'industry' => 'Kereskedelem', 'size' => '10-49'], 'Példa Kft.');
$ok($d['step'] === 'brief' && !empty($d['composed']) && strpos($st['fields']['summary'], 'kozmetikai') !== false, 'brief megfogalmazva');
$ok(strpos(wp_json_encode($st['fields']), '123 4567') === false && strpos(wp_json_encode($st['fields']), 'info@pelda') === false, 'a briefben nincs elérhetőség');
$f = $st['fields'];
$d = $step('brief', ['title' => $f['title'], 'summary' => $f['summary'], 'goals' => $f['goals'], 'deliverables' => $f['deliverables'], 'questions' => $f['questions']], 'Jóváhagyom');
$ok($d['step'] === 'agencies' && !empty($d['matches']), 'ügynökségajánlás (' . count($d['matches'] ?? []) . ' találat)');
$ok(($d['matches'][0]['id'] ?? 0) === $agency['id'], 'az eredetileg választott ügynökség az első');
$ok(!array_filter($d['matches'], function ($m) { return preg_match('/teszt/i', $m['name']); }), 'nincs tesztcég az ajánlásban');
$ok(count($d['matches']) <= 9 && !empty($d['matches'][0]['reasons']), 'legfeljebb 9 ajánlás, indoklással');
$pick = array_slice(wp_list_pluck($d['matches'], 'id'), 0, 7);
$d = $step('agencies', $pick, 'választás');
$ok($d['step'] === 'contact' && count($st['fields']['agencies']) === 5, 'legfeljebb 5 ügynökség választható');

// --- 2. Beküldés: fiók + projekt ---
[$code, $r] = $call('kuldes', ['fields' => $st['fields'], 'history' => $hist, 'contact' => ['name' => 'Teszt Elek', 'email' => 'elek@example.com', 'company' => 'Példa Kft.', 'consent' => false]]);
$ok($code === 400, 'elfogadás nélkül nem küldhető');
[$code, $r] = $call('kuldes', ['fields' => $st['fields'], 'history' => $hist, 'contact' => ['name' => 'Teszt Elek', 'email' => 'elek@example.com', 'company' => 'Példa Kft.', 'phone' => '+36 30 123 4567', 'consent' => true]]);
$ok($code === 200 && !empty($r['id']) && !empty($r['new_account']), 'beküldés: projekt mentve, új fiók');
$u = get_user_by('email', 'elek@example.com');
$ok($u && kompasz_is_client($u->ID), 'megrendelői fiók létrejött');
$pid = (int) ($r['id'] ?? 0);
$ok(get_post_meta($pid, 'kq_status', true) === 'unconfirmed' && (int) get_post_field('post_author', $pid) === $u->ID, 'a projekt a fiókhoz tartozik, megerősítésre vár');
$confirm = end($mails);
$ok($confirm && $confirm['to'] === 'elek@example.com' && preg_match('/kompasz_projekt=\d+&t=([A-Za-z0-9]+)/', $confirm['message'], $m), 'megerősítő e-mail belépőlinkkel');

// --- 3. Megerősítés → ellenőrzés → kiküldés → érdeklődés ---
update_post_meta($pid, 'kq_status', 'moderation');
kompasz_brief_dispatch($pid);
$state = json_decode(get_post_meta($pid, 'kq_agency_state', true), true);
$ok(get_post_meta($pid, 'kq_status', true) === 'sent' && ($state[(string) $agency['id']]['state'] ?? '') === 'sent', 'kiküldve az ügynökségnek');
$toAgency = array_values(array_filter($mails, function ($x) { return $x['to'] === 'ugynokseg@example.com'; }));
$ok($toAgency && strpos($toAgency[0]['message'], 'elek@example.com') === false && strpos($toAgency[0]['message'], '123 4567') === false && strpos($toAgency[0]['message'], 'kozmetikai') !== false, 'az ügynökség a briefet kapja, elérhetőség nélkül');
$html = do_shortcode('[kompasz_projektjeim]');
$ok(strpos($html, 'Belépőlink kérése') !== false, 'Projektjeim: kilépett állapotban belépőlink-kérés');
wp_set_current_user($u->ID);
$html = do_shortcode('[kompasz_projektjeim]');
$ok(strpos($html, 'Google Ads kampány kozmetikai webshophoz') !== false && strpos($html, $agency['name']) !== false, 'Projektjeim: a projekt és az ügynökség állapota látszik');
wp_set_current_user(0);

// --- 4. AI nélkül is végigmegy ---
remove_filter('kompasz_ai_mock', $mock, 10);
add_filter('kompasz_ai_mock', function () { return new WP_Error('ai_off', 'teszt'); });
$hist = []; $st = ['fields' => [], 'history' => []];
$step('start');
$d = $step('text', 'Webshopunkhoz keresünk Google Ads ügynökséget, mert a mostani kampányok nem hoznak elég rendelést.', 'leírás');
$ok($d['step'] === 'services' && $d['notice'] === 'ai_off', 'AI nélkül: gombokkal kérdez tovább');
$d = $step('choice', [$sid], 'szolgáltatás');
$d = $step('skip');
$d = $step('choice', 'fut');
$d = $step('choice', 'b3');
$d = $step('choice', '1ho');
$d = $step('choice', 'projekt');
$d = $step('choice', 'helyi');
$ok($d['step'] === 'city', 'helyi együttműködésnél rákérdez a városra');
$d = $step('text', 'Budapest', 'Budapest');
$d = $step('skip');
$ok($d['step'] === 'brief' && $st['fields']['title'] !== '', 'AI nélkül is lesz brief');

// --- 5. Elérhetőség kiszűrése, árszint ---
$ok(strpos(kompasz_brief_scrub('írj: a@b.hu vagy 06-30/123-4567'), '@') === false && strpos(kompasz_brief_scrub('06-30/123-4567'), '4567') === false, 'e-mail és telefonszám kiszűrése');
$ok(kompasz_brief_price_floor('havi 150 000 Ft-tól') === 150000 && kompasz_brief_price_floor('1,5 millió') > 0, 'árszint értelmezése');

if ($fail) WP_CLI::error("$fail hiba a projekt-indítás tesztben.");
WP_CLI::success('A projekt indítása (AI-ajánlatkérő) rendben.');
