<?php
/**
 * Speichern von Texten: geplante Fassung, Adressen, leere Texte. php tests/save-test.php (Exit-Code 0 = gruen).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$dir = sys_get_temp_dir() . '/pg-save-test-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir): void {
    array_map('unlink', glob($dir . '/*') ?: []);
    @rmdir($dir);
});
putenv('PARAGRAFY_DATA_DIR=' . $dir);
require dirname(__DIR__) . '/db.php';

$failed = 0;
$check = static function (string $name, bool $ok) use (&$failed): void {
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . "\n";
    $failed += $ok ? 0 : 1;
};

$db = get_db();
init_database_schema($db);
ensure_schema_migrations($db);
$db->exec("INSERT INTO projects (id, domain, name) VALUES (1, 'a.test', 'A')");
$db->exec("INSERT OR IGNORE INTO doc_types (slug, title) VALUES ('impressum', 'Impressum'), ('datenschutz', 'Datenschutz')");
$db->exec("INSERT INTO documents (project_id, doc_type_id) SELECT 1, id FROM doc_types WHERE slug IN ('impressum', 'datenschutz')");
$ids = $db->query("SELECT dt.slug, d.id FROM documents d JOIN doc_types dt ON dt.id = d.doc_type_id")->fetchAll(PDO::FETCH_KEY_PAIR);
$imp = load_document_context($db, (int)$ids['impressum']);
$ds = load_document_context($db, (int)$ids['datenschutz']);
$save = static fn (array $doc, array $in): array => save_translation_for_document($db, $doc, 'de', $in + ['title' => 'T', 'slug' => $doc['default_slug'], 'content' => '<p>x</p>', 'status' => 'published'], 'Test');
$row = static fn (array $doc): array => $db->query("SELECT * FROM translations WHERE document_id = " . (int)$doc['id'])->fetch();

$check('publish works', $save($imp, ['content' => '<p>live</p>'])['saved']);
$check('schedule works', $save($imp, ['content' => '<p>geplant</p>', 'status' => 'scheduled', 'scheduled_at' => date('Y-m-d H:i:s', time() + 3600)])['saved']);
$save($imp, ['content' => '<p>korrektur</p>']);
$r = $row($imp);
$check('publishing keeps the scheduled version', $r['content'] === '<p>korrektur</p>' && $r['scheduled_content'] === '<p>geplant</p>' && $r['scheduled_at'] !== null);
$version = (int)$db->query('SELECT MIN(id) FROM translation_versions')->fetchColumn();
restore_translation_version($db, $imp, 'de', $version, 'Test');
$r = $row($imp);
$check('restoring a version keeps the scheduled version', $r['content'] === '<p>live</p>' && $r['scheduled_at'] !== null);
propose_translation_change($db, $imp, 'de', ['title' => 'T', 'slug' => 'impressum', 'content' => '<p>vorschlag</p>'], 'Agent: a');
approve_pending_change($db, $imp, 'de', false, 'Test');
$check('approving a proposal keeps the scheduled version', $row($imp)['content'] === '<p>vorschlag</p>' && $row($imp)['scheduled_at'] !== null);
$db->exec("UPDATE translations SET scheduled_at = '2020-01-01 00:00:00'");
check_and_publish_scheduled($db);
$r = $row($imp);
$check('scheduled version still goes live', $r['content'] === '<p>geplant</p>' && $r['scheduled_at'] === null);
$save($imp, ['status' => 'scheduled', 'scheduled_at' => date('Y-m-d H:i:s', time() + 3600)]);
$save($imp, ['content' => '<p>sofort</p>', 'cancel_scheduled' => true]);
$check('cancel_scheduled drops it', $row($imp)['scheduled_at'] === null && $row($imp)['content'] === '<p>sofort</p>');

$check('default address of another text is taken', ($save($ds, ['slug' => 'impressum'])['error_code'] ?? '') === 'slug_taken');
$save($imp, ['slug' => 'ueber-uns']);
$check('address of another text is taken', ($save($ds, ['slug' => 'ueber-uns'])['error_code'] ?? '') === 'slug_taken');
$check('invalid address is rejected', ($save($ds, ['slug' => 'a/b c'])['error_code'] ?? '') === 'slug_format');
$check('empty text cannot be published', ($save($ds, ['content' => "<p>&nbsp;<br></p>"])['error_code'] ?? '') === 'empty');
$check('nothing was written by rejected saves', $row($imp)['slug'] === 'ueber-uns' && !$db->query('SELECT 1 FROM translations WHERE document_id = ' . (int)$ds['id'])->fetchColumn());
$check('empty draft is fine', $save($ds, ['content' => '', 'status' => 'draft'])['saved']);

echo $failed ? "$failed FAILED\n" : "ALL PASSED\n";
exit($failed ? 1 : 0);
