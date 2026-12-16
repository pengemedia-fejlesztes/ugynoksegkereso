<?php
// Offline regressions for the add-on. Run with php scripts/wp/brief-mvp-test.php.
namespace Kompasz\Brief;

if (isset($_SERVER['HTTP_HOST'])) exit;
if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');
require_once __DIR__ . '/../../wordpress/kompasz-brief/matching.php';
require_once __DIR__ . '/../../wordpress/kompasz-brief/assistant.php';

foreach ([
    ['', 0, 0, true], ['', 20, 0, false], ['n/a', 0, 50, false],
    ['19', 20, 0, false], ['20', 20, 0, true], ['20 fő', 20, 20, true],
    ['10+', 20, 0, false], ['20+', 20, 0, true], ['20+', 20, 50, false],
    ['11–50', 20, 0, false], ['11-50', 11, 50, true], ['51-200', 20, 180, false],
    ['50–11', 10, 100, false], ['20 employees', 20, 21, true],
] as [$team, $min, $max, $expected]) {
    if (fits_team($team, $min, $max) !== $expected) {
        throw new \RuntimeException("Unexpected match for '$team' [$min, $max]");
    }
}
foreach (['' => '', '4' => 's1', '11–50' => 's2', '50-70' => '', '51' => 's3',
    '251' => 's4', '50-10' => '', '0' => ''] as $value => $expected) {
    if (client_size((string) $value) !== $expected) {
        throw new \RuntimeException("Unexpected client size '$value'");
    }
}
$text = scrub('hello@example.com, +36 30 123 4567, 300 000 Ft, 20–50 fő');
if (strpos($text, '@') !== false || strpos($text, '4567') !== false ||
    strpos($text, '300 000 Ft') === false || strpos($text, '20–50 fő') === false) {
    throw new \RuntimeException('Review redaction of contact information.');
}
echo "OK - team constraints and redaction\n";
