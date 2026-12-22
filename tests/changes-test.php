<?php
/**
 * Test fuer den Textvergleich in changes.php: php tests/changes-test.php (Exit-Code 0 = gruen).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

putenv('PARAGRAFY_DATA_DIR=' . sys_get_temp_dir());
require dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/changes.php';

$failed = 0;
$check = static function (string $name, bool $ok) use (&$failed): void {
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . "\n";
    $failed += $ok ? 0 : 1;
};

$d = legal_text_diff('<p>Wir nutzen einen Dienst.</p>', '<p>Wir nutzen keinen Dienst.</p>');
$check('changed word is marked', str_contains($d['html'], '<del>einen</del> <ins>keinen</ins>') && $d['added'] === 1 && $d['removed'] === 1);

$d = legal_text_diff('<h2>A</h2><p>Eins</p>', '<h2>A</h2><p>Eins</p><p>Ganz neuer Absatz</p>');
$check('added paragraph', $d['added'] === 3 && $d['removed'] === 0 && str_contains($d['html'], 'pg-diff-ins'));

$d = legal_text_diff('<p>Gleich</p>', '<p>Gleich</p>');
$check('identical text', !$d['changed'] && !$d['format_only']);

$d = legal_text_diff('<p>Gleich</p>', '<p><strong>Gleich</strong></p>');
$check('formatting only', $d['changed'] && $d['format_only']);

$d = legal_text_diff('', '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>');
$check('output is escaped', !str_contains($d['html'], '<script'));

$same = implode('', array_map(static fn(int $i): string => "<p>Absatz $i</p>", range(1, 9)));
$d = legal_text_diff($same . '<p>alt</p>', $same . '<p>neu</p>');
$check('unchanged blocks are collapsed', substr_count($d['html'], '<details') === 1 && substr_count($d['html'], '</details>') === 1);

exit($failed === 0 ? 0 : 1);
