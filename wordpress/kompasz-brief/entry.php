<?php
namespace Kompasz\Brief;

defined('ABSPATH') || exit;

// Only toplist terms are accepted by the form. Resolve a subservice within this
// installation's own catalogue. Leave the choice open if the mapping is ambiguous.
function entry_service($term) {
    if (!$term || is_wp_error($term)) return 0;
    if (kompasz_is_toplist($term)) return (int) $term->term_id;
    if (!function_exists('kompasz_term_cat_key') || !function_exists('kompasz_cat_service_slugs')) return 0;
    $match = 0;
    foreach (kompasz_categories() as $cat) {
        $slugs = kompasz_cat_service_slugs(kompasz_term_cat_key($cat));
        if (!is_array($slugs) || !in_array($term->slug, $slugs, true)) continue;
        if ($match) return 0;
        $match = (int) $cat->term_id;
    }
    return $match;
}

function entry_url($service) {
    if (available()) return url($service ? ['szolgaltatas' => $service] : []);
    if (function_exists('kompasz_quote_available') && kompasz_quote_available()) {
        return function_exists('kompasz_quote_url') ? kompasz_quote_url([], $service)
            : ($service ? add_query_arg('szolgaltatas', $service, page_url()) : page_url());
    }
    return '';
}

add_action('wp_footer', function () {
    if (!function_exists('kompasz_categories') || !function_exists('kompasz_lang')) return;
    $category = is_tax('szolgaltatas');
    if (!$category && !is_front_page()) return;
    $href = entry_url($category ? entry_service(get_queried_object()) : 0);
    if (!$href) return;
    $labels = [
        'hu' => ['Ajánlatokat kérek', 'vagy'],
        'de' => ['Angebote anfragen', 'oder'],
        'en' => ['Get quotes', 'or'],
        'fr' => ['Demander des devis', 'ou'],
        'it' => ['Richiedi preventivi', 'oppure'],
    ];
    [$label, $or] = $labels[kompasz_lang()] ?? $labels['en'];
    ?>
    <style>
    #kb-entry[hidden] {display:none}
    #kb-entry {display:flex;align-items:center;gap:18px;margin-top:18px}
    #kb-entry .kb-or {display:none;font:400 14px var(--sans,system-ui);color:var(--mut2,#4a4d55)}
    #kb-entry a {display:inline-flex;align-items:center;justify-content:center;gap:14px;min-height:48px;
        padding:0 20px;box-sizing:border-box;border-radius:10px;font:600 15px/1.3 var(--sans,system-ui);
        color:white;background:var(--ink,#111318);text-decoration:none;white-space:nowrap}
    #kb-entry a:hover {background:var(--accent-h,#0a5540)}
    #kb-entry a:focus-visible {outline:3px solid var(--accent,#0e6b4f);outline-offset:3px}
    #kb-entry svg {flex:none;color:#80e6bc}
    @media(min-width:960px) {
        .home-hero.kb-search-row,.pagehead.kb-title-row {display:grid;grid-template-columns:minmax(0,1fr) max-content;column-gap:26px}
        .home-hero.kb-search-row {grid-template-columns:min(640px, calc(100% - 300px)) 1fr;column-gap:18px}
        .home-hero.kb-search-row > *,.pagehead.kb-title-row > * {grid-column:1/-1}
        .home-hero.kb-search-row > .ksearch-hero,.pagehead.kb-title-row > h1 {grid-column:1;min-width:0}
        .home-hero.kb-search-row > .ksearch-hero {width:100%;box-sizing:border-box}
        .kb-search-row #kb-entry,.kb-title-row #kb-entry {grid-column:2;align-self:center;margin-top:12px}
        .kb-search-row #kb-entry {margin-top:24px}
        .kb-search-row #kb-entry .kb-or {display:inline}
        .kb-search-row #kb-entry a {min-height:53px}
    }
    @media(max-width:540px) {#kb-entry a {width:100%}}
    </style>
    <div id="kb-entry" hidden>
        <?php if (!$category): ?><span class="kb-or"><?php echo esc_html($or); ?></span><?php endif; ?>
        <a href="<?php echo esc_url($href); ?>"><?php echo esc_html($label); ?>
            <svg width="19" height="19" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 10h14m-6-6 6 6-6 6"/></svg>
        </a>
    </div>
    <script>
    (() => {
        const entry = document.getElementById('kb-entry');
        const host = document.querySelector(<?php echo $category ? "'main .pagehead'" : "'main .home-hero'"; ?>);
        if (!host || !entry) return;
        const search = host.querySelector('.ksearch-hero');
        if (host.classList.contains('pagehead') && host.querySelector('h1')) {
            host.querySelector('h1').after(entry);
            host.classList.add('kb-title-row');
        } else if (search) {
            search.after(entry);
            host.classList.add('kb-search-row');
        } else {
            host.append(entry);
        }
        entry.hidden = false;
    })();
    </script>
    <?php
});
