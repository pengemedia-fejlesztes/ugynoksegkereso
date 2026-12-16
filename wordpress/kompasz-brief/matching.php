<?php
namespace Kompasz\Brief;

defined('ABSPATH') || exit;

function published_agency($id) {
    return $id > 0 && get_post_type($id) === 'ugynokseg' && get_post_status($id) === 'publish'
        && !get_post_field('post_password', $id)
        && !preg_match('/\b(teszt|test|demo)\b/iu', get_the_title($id))
        && apply_filters('kompasz_brief_eligible', true, $id);
}

function services() {
    $items = [];
    $labels = function_exists('kompasz_qai_cats') ? kompasz_qai_cats() : [];
    foreach (kompasz_categories() as $term) {
        $items[$term->term_id] = ['id' => $term->term_id, 'name' => $labels[$term->term_id] ?? $term->name, 'slug' => $term->slug];
    }
    return $items;
}

// A range qualifies only if the entire interval satisfies the constraint.
function fits_team($raw, $min, $max) {
    if (!$min && !$max) return true;
    if (!preg_match('/^\s*(\d+)\s*(?:[-–—]\s*(\d+)|(\+))?\s*(?:fő|employees|mitarbeiter)?\s*$/iu', $raw, $parts)) return false;
    $low = (int) $parts[1];
    $high = !empty($parts[3]) ? PHP_INT_MAX : (int) ($parts[2] ?? $low);
    return $low > 0 && $low <= $high && $low >= $min && (!$max || $high <= $max);
}

function number($data, $key) {
    $value = field($data, $key, 16);
    if ($value === '') return 0;
    if (!ctype_digit($value) || (int) $value > 1000000000) fail('invalid');
    return (int) $value;
}

function criteria($data) {
    $filters = ['city' => field($data, 'city', 100), 'industry' => field($data, 'industry', 100)];
    foreach (['service','direct','min','max'] as $name) $filters[$name] = number($data, $name);
    if (!isset(services()[$filters['service']]) || ($filters['max'] && $filters['max'] < $filters['min'])) fail('invalid');
    return $filters;
}

function normalized($value) {
    return trim(mb_strtolower(remove_accents($value)));
}

function client_size($value) {
    if (!preg_match('/^(\d+)(?:\s*[-–—]\s*(\d+))?$/u', trim($value), $m)) return '';
    $lo = (int) $m[1];
    $hi = (int) ($m[2] ?? $lo);
    if ($lo < 1 || $hi < $lo) return '';
    foreach ([1 => 10, 2 => 50, 3 => 250, 4 => PHP_INT_MAX] as $i => $end) {
        if ($lo <= $end) return $hi <= $end ? 's' . $i : '';
    }
    return '';
}

function matches($data) {
    $c = criteria($data);
    $term = get_term($c['service'], 'szolgaltatas');
    $list = [];
    $native = native_quotes();
    $candidates = $native ? kompasz_qai_matches([
        'cat' => $c['service'], 'industry' => $c['industry'],
        'city' => $c['city'], 'place' => $c['city'] ? 'helyi' : 'tavoli',
        'size' => client_size(field($data, 'employees', 40)),
        'budget' => 'b' . min(number($data, 'budget'), 4),
    ], PHP_INT_MAX) : kompasz_list($term);
    foreach ($candidates as $a) {
        $id = (int) $a['id'];
        if (!published_agency($id)) continue;
        $team = (string) get_post_meta($id, 'kompasz_team', true);
        if (!fits_team($team, $c['min'], $c['max'])) continue;
        if ($c['city'] && !in_array(normalized($c['city']), array_map(__NAMESPACE__ . '\\normalized', kompasz_post_term_names($id, 'varos')), true)) continue;
        $industries = $native ? kompasz_post_term_names($id, 'iparag') : wp_list_pluck($a['industries'] ?? [], 'name');
        $industry = '';
        foreach ($industries as $value) {
            if ($c['industry'] && normalized($value) === normalized($c['industry'])) $industry = $value;
        }
        // Never order by sponsorship. Ties are stable even if the directory order changes.
        $list[] = [
            'id' => $id, 'name' => $a['name'], 'city' => $a['city'], 'team' => $team,
            'industry' => $industry, 'rating' => $a['rating'], 'reviews' => (int) ($a['google_count'] ?? 0),
            'direct' => $id === $c['direct'], 'link' => get_permalink($id),
            'fit' => $native ? (int) $a['pct'] : null,
        ];
    }
    if ($native) {
        // Keep the order and exclusions configured by the site. Pin a qualifying preselection.
        foreach ($list as $i => $row) {
            if (!$row['direct']) continue;
            unset($list[$i]);
            array_unshift($list, $row);
            break;
        }
        return array_slice($list, 0, recipient_limit());
    }
    usort($list, function ($a, $b) {
        $rank = function ($row) {
            return [$row['direct'], (bool) $row['industry'], (float) $row['rating'], $row['reviews'], -$row['id']];
        };
        return $rank($b) <=> $rank($a);
    });
    return array_slice($list, 0, 5);
}
