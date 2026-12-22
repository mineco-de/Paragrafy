<?php
/**
 * Paragrafy - Sichtbarmachen von Textaenderungen: Vorher/Nachher-Vergleich, offene Vorschlaege,
 * Hinweis auf Aenderungen durch KI-Agenten (MCP) und die Detailseite /admin/change.
 */
declare(strict_types=1);

/** Namenspraefix, unter dem API-/MCP-Agenten Aenderungen speichern (siehe $actor in db.php). */
const AGENT_ACTOR_PREFIX = 'Agent: ';

/** Ohne "gesehen"-Marke gelten Agenten-Aenderungen der letzten X Tage als neu. */
const AGENT_CHANGES_DEFAULT_DAYS = 30;

/** Ab dieser Tabellengroesse (alt x neu) wird nicht mehr fein verglichen, sondern komplett ersetzt. */
const DIFF_MAX_CELLS = 1_000_000;

function is_agent_actor(string $name): bool {
    return str_starts_with($name, AGENT_ACTOR_PREFIX);
}

/** Name des Bearbeiters, Agenten mit deutlichem Badge davor. Liefert fertiges HTML. */
function actor_html(string $name): string {
    if (!is_agent_actor($name)) {
        return '<strong>' . htmlspecialchars($name) . '</strong>';
    }
    return '<span class="pg-agent-badge">' . htmlspecialchars(t('changes.agent_badge')) . '</span> <strong>'
        . htmlspecialchars(substr($name, strlen(AGENT_ACTOR_PREFIX))) . '</strong>';
}

// ---------------------------------------------------------------------------------------------
// Vergleich
// ---------------------------------------------------------------------------------------------

/**
 * Zerlegt Rechtstext-HTML in lesbare Absaetze. Linkziele stehen hinter dem Linktext, weil ein
 * geaendertes Ziel bei Rechtstexten genauso wichtig ist wie geaenderter Text.
 *
 * @return list<string>
 */
function diff_blocks(string $html): array {
    $html = preg_replace_callback(
        '#<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>#is',
        fn($m) => strip_tags($m[3]) === html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5) ? $m[3] : $m[3] . ' [' . $m[2] . ']',
        $html
    ) ?? $html;
    $html = preg_replace('#[\r\n]+#', ' ', $html) ?? $html;
    $html = preg_replace('#<li\b[^>]*>#i', "\n• ", $html) ?? $html;
    $html = preg_replace('#<br\s*/?>|</?(?:p|h[1-6]|ul|ol|li|div|section|article|blockquote|table|thead|tbody|tr|pre|hr)\b[^>]*>#i', "\n", $html) ?? $html;
    $html = preg_replace('#</t[dh]>#i', ' ', $html) ?? $html;
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    $blocks = [];
    foreach (explode("\n", $text) as $line) {
        $line = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $line) ?? $line);
        if ($line !== '' && $line !== '•') {
            $blocks[] = $line;
        }
    }
    return $blocks;
}

/**
 * Klassischer LCS-Vergleich zweier Listen.
 *
 * @param list<string> $old
 * @param list<string> $new
 * @return list<array{0:string,1:string}> Paare aus '=', '-' oder '+' und dem Element
 */
function diff_sequences(array $old, array $new): array {
    $prefix = [];
    while ($old && $new && $old[0] === $new[0]) {
        $prefix[] = ['=', array_shift($old)];
        array_shift($new);
    }
    $suffix = [];
    while ($old && $new && end($old) === end($new)) {
        array_unshift($suffix, ['=', array_pop($old)]);
        array_pop($new);
    }

    $n = count($old);
    $m = count($new);
    $middle = [];
    if ($n === 0 || $m === 0 || $n * $m > DIFF_MAX_CELLS) {
        foreach ($old as $o) { $middle[] = ['-', $o]; }
        foreach ($new as $w) { $middle[] = ['+', $w]; }
        return array_merge($prefix, $middle, $suffix);
    }

    $len = array_fill(0, $n + 1, null);
    $len[$n] = new SplFixedArray($m + 1);
    for ($j = 0; $j <= $m; $j++) { $len[$n][$j] = 0; }
    for ($i = $n - 1; $i >= 0; $i--) {
        $row = new SplFixedArray($m + 1);
        $next = $len[$i + 1];
        $row[$m] = 0;
        for ($j = $m - 1; $j >= 0; $j--) {
            $row[$j] = $old[$i] === $new[$j] ? $next[$j + 1] + 1 : max($next[$j], $row[$j + 1]);
        }
        $len[$i] = $row;
    }

    $i = $j = 0;
    while ($i < $n && $j < $m) {
        if ($old[$i] === $new[$j]) {
            $middle[] = ['=', $old[$i]];
            $i++;
            $j++;
        } elseif ($len[$i + 1][$j] >= $len[$i][$j + 1]) {
            $middle[] = ['-', $old[$i++]];
        } else {
            $middle[] = ['+', $new[$j++]];
        }
    }
    while ($i < $n) { $middle[] = ['-', $old[$i++]]; }
    while ($j < $m) { $middle[] = ['+', $new[$j++]]; }
    return array_merge($prefix, $middle, $suffix);
}

/** @return list<string> */
function diff_words(string $text): array {
    return preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

/** Anteil gemeinsamer Woerter zweier Absaetze (0..1), entscheidet ueber Wort- oder Absatzvergleich. */
function diff_similarity(string $a, string $b): float {
    $wa = array_count_values(diff_words($a));
    $wb = array_count_values(diff_words($b));
    $total = array_sum($wa) + array_sum($wb);
    if ($total === 0) {
        return 0.0;
    }
    $common = 0;
    foreach ($wa as $word => $count) {
        $common += min($count, $wb[$word] ?? 0);
    }
    return 2 * $common / $total;
}

/**
 * Vergleicht zwei Fassungen eines Rechtstextes.
 *
 * @return array{html:string, added:int, removed:int, changed:bool, format_only:bool}
 */
function legal_text_diff(string $oldHtml, string $newHtml): array {
    $added = 0;
    $removed = 0;
    /** @var list<array{type:string, html:string}> $rows */
    $rows = [];
    $del = [];
    $ins = [];

    $flush = function () use (&$rows, &$del, &$ins, &$added, &$removed): void {
        $k = 0;
        foreach ($del as $oldBlock) {
            $match = null;
            for ($x = $k, $c = count($ins); $x < $c; $x++) {
                if (diff_similarity($oldBlock, $ins[$x]) >= 0.4) {
                    $match = $x;
                    break;
                }
            }
            if ($match === null) {
                $removed += count(diff_words($oldBlock));
                $rows[] = ['type' => 'del', 'html' => '<del>' . htmlspecialchars($oldBlock) . '</del>'];
                continue;
            }
            for (; $k < $match; $k++) {
                $added += count(diff_words($ins[$k]));
                $rows[] = ['type' => 'ins', 'html' => '<ins>' . htmlspecialchars($ins[$k]) . '</ins>'];
            }
            // Aufeinanderfolgende Woerter gleicher Art zusammenfassen, damit nicht jedes Wort einzeln markiert ist.
            $runs = [];
            foreach (diff_sequences(diff_words($oldBlock), diff_words($ins[$match])) as [$op, $word]) {
                if ($op === '-') { $removed++; }
                if ($op === '+') { $added++; }
                $last = count($runs) - 1;
                if ($last >= 0 && $runs[$last][0] === $op) {
                    $runs[$last][1] .= ' ' . $word;
                } else {
                    $runs[] = [$op, $word];
                }
            }
            $parts = array_map(fn($r) => match ($r[0]) {
                '-' => '<del>' . htmlspecialchars($r[1]) . '</del>',
                '+' => '<ins>' . htmlspecialchars($r[1]) . '</ins>',
                default => htmlspecialchars($r[1]),
            }, $runs);
            $rows[] = ['type' => 'mod', 'html' => implode(' ', $parts)];
            $k = $match + 1;
        }
        for ($c = count($ins); $k < $c; $k++) {
            $added += count(diff_words($ins[$k]));
            $rows[] = ['type' => 'ins', 'html' => '<ins>' . htmlspecialchars($ins[$k]) . '</ins>'];
        }
        $del = [];
        $ins = [];
    };

    foreach (diff_sequences(diff_blocks($oldHtml), diff_blocks($newHtml)) as [$op, $block]) {
        if ($op === '-') {
            $del[] = $block;
        } elseif ($op === '+') {
            $ins[] = $block;
        } else {
            $flush();
            $rows[] = ['type' => 'same', 'html' => htmlspecialchars($block)];
        }
    }
    $flush();

    $hasTextChange = (bool)array_filter($rows, fn($r) => $r['type'] !== 'same');
    $formatOnly = !$hasTextChange && trim($oldHtml) !== trim($newHtml);
    if (!$hasTextChange) {
        $msg = $formatOnly ? t('changes.format_only') : t('changes.no_difference');
        return ['html' => '<p class="pg-diff-empty">' . htmlspecialchars($msg) . '</p>', 'added' => 0, 'removed' => 0, 'changed' => $formatOnly, 'format_only' => $formatOnly];
    }

    // Unveraenderte Strecken einklappen, je ein Absatz Kontext bleibt sichtbar.
    $html = '';
    $count = count($rows);
    for ($i = 0; $i < $count;) {
        if ($rows[$i]['type'] !== 'same') {
            $html .= '<div class="pg-diff-row pg-diff-' . $rows[$i]['type'] . '">' . $rows[$i]['html'] . '</div>';
            $i++;
            continue;
        }
        $end = $i;
        while ($end < $count && $rows[$end]['type'] === 'same') { $end++; }
        $from = $i === 0 ? $i : $i + 1;
        $to = $end === $count ? $end : $end - 1;
        $hidden = $to - $from;
        for ($x = $i; $x < $end; $x++) {
            if ($hidden > 1 && $x === $from) {
                $html .= '<details class="pg-diff-gap"><summary>' . htmlspecialchars(t('changes.unchanged_blocks', ['count' => $hidden])) . '</summary>';
            }
            $html .= '<div class="pg-diff-row pg-diff-same">' . $rows[$x]['html'] . '</div>';
            if ($hidden > 1 && $x === $to - 1) {
                $html .= '</details>';
            }
        }
        $i = $end;
    }
    return ['html' => '<div class="pg-diff">' . $html . '</div>', 'added' => $added, 'removed' => $removed, 'changed' => true, 'format_only' => false];
}

/** Kurzfassung "+12 −4 Wörter" fuer Listen. */
function diff_summary_html(array $diff): string {
    if ($diff['format_only']) {
        return '<span class="pg-diff-count">' . htmlspecialchars(t('changes.summary_format_only')) . '</span>';
    }
    if (!$diff['changed']) {
        return '<span class="pg-diff-count">' . htmlspecialchars(t('changes.summary_none')) . '</span>';
    }
    return '<span class="pg-diff-count"><span class="plus">+' . $diff['added'] . '</span> <span class="minus">&minus;' . $diff['removed'] . '</span> ' . htmlspecialchars(t('changes.words')) . '</span>';
}

// ---------------------------------------------------------------------------------------------
// Daten
// ---------------------------------------------------------------------------------------------

/** Offene Vorschlaege eines Projekts samt aktuellem Live-Stand. @return list<array<string,mixed>> */
function project_pending_changes(PDO $db, int $projectId): array {
    $stmt = $db->prepare("
        SELECT pc.*, dt.title AS type_title, t.content AS live_content, t.title AS live_title, t.slug AS live_slug
        FROM pending_changes pc
        JOIN documents d ON d.id = pc.document_id
        JOIN doc_types dt ON dt.id = d.doc_type_id
        LEFT JOIN translations t ON t.document_id = pc.document_id AND t.lang = pc.lang
        WHERE d.project_id = ?
        ORDER BY pc.created_at DESC, pc.id DESC
    ");
    $stmt->execute([$projectId]);
    return $stmt->fetchAll();
}

/**
 * Gespeicherte Fassungen eines Projekts, neueste zuerst.
 *
 * @return list<array<string,mixed>>
 */
function project_recent_versions(PDO $db, int $projectId, int $limit, string $where = '1=1', array $params = []): array {
    $stmt = $db->prepare("
        SELECT v.*, dt.title AS type_title
        FROM translation_versions v
        JOIN documents d ON d.id = v.document_id
        JOIN doc_types dt ON dt.id = d.doc_type_id
        WHERE d.project_id = ? AND $where
        ORDER BY v.created_at DESC, v.id DESC
        LIMIT " . max(1, $limit));
    $stmt->execute([$projectId, ...$params]);
    return $stmt->fetchAll();
}

/** Wer gerade hinschaut -- die "gesehen"-Marke gilt pro Login. */
function change_viewer_key(): string {
    return !empty($_SESSION['paragrafy_user_id']) ? 'user:' . (int)$_SESSION['paragrafy_user_id'] : 'admin';
}

/** Agenten-Aenderungen, die dieser Login noch nicht als gesehen markiert hat. @return list<array<string,mixed>> */
function unseen_agent_versions(PDO $db, int $projectId, int $limit = 50): array {
    $stmt = $db->prepare("SELECT last_version_id FROM change_views WHERE viewer = ? AND project_id = ?");
    $stmt->execute([change_viewer_key(), $projectId]);
    $seen = $stmt->fetchColumn();
    [$where, $params] = $seen !== false
        // Importierte alte Fassungen bekommen neue IDs -- deshalb zusaetzlich nach Zeit abgrenzen.
        ? ["v.id > ? AND v.created_at >= COALESCE((SELECT created_at FROM translation_versions WHERE id = ?), '')", [(int)$seen, (int)$seen]]
        : ["v.created_at >= datetime('now', ?)", ['-' . AGENT_CHANGES_DEFAULT_DAYS . ' days']];
    return project_recent_versions($db, $projectId, $limit, "v.user_name LIKE ? AND $where", [AGENT_ACTOR_PREFIX . '%', ...$params]);
}

/** Von KI-Agenten geplante Neufassungen, die noch nicht live sind. @return list<array<string,mixed>> */
function agent_scheduled_changes(PDO $db, int $projectId): array {
    $stmt = $db->prepare("
        SELECT t.* FROM translations t JOIN documents d ON d.id = t.document_id
        WHERE d.project_id = ? AND t.scheduled_at IS NOT NULL AND t.scheduled_by LIKE ?
        ORDER BY t.scheduled_at
    ");
    $stmt->execute([$projectId, AGENT_ACTOR_PREFIX . '%']);
    return $stmt->fetchAll();
}

/** Merkt sich, bis zu welcher Fassung der Nutzer die Hinweise gesehen hat (nie rueckwaerts). */
function mark_agent_changes_seen(PDO $db, int $projectId, int $upToVersionId): void {
    $db->prepare("
        INSERT INTO change_views (viewer, project_id, last_version_id) VALUES (?, ?, ?)
        ON CONFLICT(viewer, project_id) DO UPDATE SET last_version_id = MAX(last_version_id, excluded.last_version_id)
    ")->execute([change_viewer_key(), $projectId, $upToVersionId]);
}

/**
 * Fassung direkt vor $version. Texte aus der Einrichtung haben keine eigene Fassung; fuer die erste
 * erfasste Aenderung hilft dann translations.previous_content, solange sie noch die aktuelle ist.
 *
 * @return array{title:?string, slug:?string, content:string}|null null = es gab vorher nichts Bekanntes
 */
function previous_version(PDO $db, array $version): ?array {
    $stmt = $db->prepare("SELECT title, slug, content FROM translation_versions WHERE document_id = ? AND lang = ? AND (created_at < ? OR (created_at = ? AND id < ?)) ORDER BY created_at DESC, id DESC LIMIT 1");
    $stmt->execute([$version['document_id'], $version['lang'], $version['created_at'], $version['created_at'], $version['id']]);
    if ($row = $stmt->fetch()) {
        return $row;
    }
    $stmt = $db->prepare("SELECT content, previous_content FROM translations WHERE document_id = ? AND lang = ?");
    $stmt->execute([$version['document_id'], $version['lang']]);
    $live = $stmt->fetch();
    if ($live && $live['content'] === $version['content'] && (string)$live['previous_content'] !== '' && $live['previous_content'] !== $version['content']) {
        return ['title' => null, 'slug' => null, 'content' => $live['previous_content']];
    }
    return null;
}

// ---------------------------------------------------------------------------------------------
// Darstellung
// ---------------------------------------------------------------------------------------------

function changes_css(): string {
    return <<<'CSS'
        <style>
            .pg-agent-badge { display: inline-block; font-family: 'JetBrains Mono', monospace; font-size: 10.5px; font-weight: 700; letter-spacing: .03em; padding: 2px 7px; border-radius: var(--radius-sm); background: var(--accent-bg); color: var(--accent); border: 1px solid currentColor; white-space: nowrap; }
            .pg-notice { background: var(--card); border: 1px solid var(--border); border-left: 4px solid var(--accent); border-radius: var(--radius); margin-bottom: 18px; }
            .pg-notice.pending { border-left-color: var(--amber); }
            .pg-notice-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 16px 20px 12px; }
            .pg-notice-head h2 { font-size: 15.5px; font-weight: 700; margin: 0 0 3px; }
            .pg-notice-head p { font-size: 12.5px; color: var(--text-muted); margin: 0; }
            .pg-change { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; padding: 13px 20px; border-top: 1px solid var(--border-soft); font-size: 13.5px; }
            .pg-change-main { flex: 1; min-width: 240px; }
            .pg-change-title { font-weight: 700; color: var(--text); }
            .pg-change-lang { font-family: 'JetBrains Mono', monospace; font-size: 11px; color: var(--text-faint); margin-left: 4px; }
            .pg-change-meta { font-size: 12.5px; color: var(--text-muted); margin-top: 4px; line-height: 1.6; }
            .pg-change-note { font-size: 13px; margin-top: 4px; overflow-wrap: anywhere; }
            .pg-diff-count { font-family: 'JetBrains Mono', monospace; font-size: 12px; color: var(--text-muted); white-space: nowrap; }
            .pg-diff-count .plus { color: var(--green); font-weight: 700; }
            .pg-diff-count .minus { color: var(--red); font-weight: 700; }
            .pg-diff { font-size: 14px; line-height: 1.65; }
            .pg-diff-row { padding: 6px 14px; border-left: 3px solid transparent; overflow-wrap: anywhere; }
            .pg-diff-same { color: var(--text-muted); }
            .pg-diff-mod { border-left-color: var(--amber); background: var(--amber-bg); }
            .pg-diff-ins { border-left-color: var(--green); background: var(--green-bg); }
            .pg-diff-del { border-left-color: var(--red); background: var(--red-bg); }
            .pg-diff ins { background: var(--green-bg); color: var(--green); text-decoration: underline; text-underline-offset: 2px; }
            .pg-diff del { background: var(--red-bg); color: var(--red); text-decoration: line-through; }
            .pg-diff-gap summary { cursor: pointer; font-size: 12px; color: var(--text-faint); padding: 8px 14px; }
            .pg-diff-empty { color: var(--text-muted); font-style: italic; margin: 0; }
        </style>
    CSS;
}

/** Eine Zeile in den Dashboard-Listen. $version stammt aus project_recent_versions(). */
function render_version_row(PDO $db, array $version): string {
    $prev = previous_version($db, $version);
    $statusKey = $version['status'] === 'draft' ? 'changes.action_draft' : 'changes.action_published';
    ob_start();
    ?>
    <div class="pg-change">
        <div class="pg-change-main">
            <a class="pg-change-title" href="/admin/change?version=<?= (int)$version['id'] ?>"><?= htmlspecialchars($version['title']) ?></a><span class="pg-change-lang"><?= htmlspecialchars(strtoupper($version['lang'])) ?></span>
            <?php if ((string)$version['change_note'] !== ''): ?><div class="pg-change-note"><?= htmlspecialchars($version['change_note']) ?></div><?php endif; ?>
            <div class="pg-change-meta"><?= actor_html((string)$version['user_name']) ?> &middot; <?= htmlspecialchars(t($statusKey)) ?> &middot; <?= htmlspecialchars(local_datetime($version['created_at'])) ?></div>
        </div>
        <?= $prev ? diff_summary_html(legal_text_diff($prev['content'], $version['content'])) : '<span class="pg-diff-count">' . htmlspecialchars(t('changes.first_version')) . '</span>' ?>
        <a class="pg-btn-secondary" style="padding:6px 12px;font-size:12px" href="/admin/change?version=<?= (int)$version['id'] ?>"><?= htmlspecialchars(t('changes.view_button')) ?></a>
    </div>
    <?php
    return (string)ob_get_clean();
}

/** Dashboard-Kaesten: offene Vorschlaege und neue Aenderungen durch KI-Agenten. */
function render_change_notices(PDO $db, array $project, array $pending): string {
    $unseen = unseen_agent_versions($db, (int)$project['id']);
    $scheduled = agent_scheduled_changes($db, (int)$project['id']);
    ob_start();
    ?>
    <?php if ($pending): ?>
        <div class="pg-notice pending" id="pending">
            <div class="pg-notice-head">
                <div>
                    <h2><?= htmlspecialchars(t('changes.pending_heading', ['count' => count($pending)], count($pending))) ?></h2>
                    <p><?= htmlspecialchars(t('changes.pending_sub')) ?></p>
                </div>
            </div>
            <?php foreach ($pending as $pc): ?>
                <div class="pg-change">
                    <div class="pg-change-main">
                        <a class="pg-change-title" href="/admin/change?pending=<?= (int)$pc['id'] ?>"><?= htmlspecialchars($pc['title']) ?></a><span class="pg-change-lang"><?= htmlspecialchars(strtoupper($pc['lang'])) ?></span>
                        <?php if ((string)$pc['change_note'] !== ''): ?><div class="pg-change-note"><?= htmlspecialchars($pc['change_note']) ?></div><?php endif; ?>
                        <div class="pg-change-meta"><?= actor_html((string)$pc['proposed_by']) ?> &middot; <?= htmlspecialchars(local_datetime($pc['created_at'])) ?></div>
                    </div>
                    <?= diff_summary_html(legal_text_diff((string)$pc['live_content'], $pc['content'])) ?>
                    <a class="pg-btn" style="padding:7px 14px;font-size:12.5px" href="/admin/change?pending=<?= (int)$pc['id'] ?>"><?= htmlspecialchars(t('changes.review_button')) ?></a>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($scheduled): ?>
        <div class="pg-notice pending" id="agent-scheduled">
            <div class="pg-notice-head">
                <div>
                    <h2><?= htmlspecialchars(t('changes.scheduled_heading', ['count' => count($scheduled)], count($scheduled))) ?></h2>
                    <p><?= htmlspecialchars(t('changes.scheduled_sub')) ?></p>
                </div>
            </div>
            <?php foreach ($scheduled as $s): ?>
                <?php $url = '/admin/edit?doc_id=' . (int)$s['document_id'] . '&lang=' . rawurlencode($s['lang']); ?>
                <div class="pg-change">
                    <div class="pg-change-main">
                        <a class="pg-change-title" href="<?= htmlspecialchars($url) ?>"><?= htmlspecialchars($s['scheduled_title'] ?: $s['title']) ?></a><span class="pg-change-lang"><?= htmlspecialchars(strtoupper($s['lang'])) ?></span>
                        <?php if ((string)$s['scheduled_note'] !== ''): ?><div class="pg-change-note"><?= htmlspecialchars($s['scheduled_note']) ?></div><?php endif; ?>
                        <div class="pg-change-meta"><?= actor_html((string)$s['scheduled_by']) ?> &middot; <?= htmlspecialchars(t('admin.matrix.table.scheduled_title', ['date' => date('d.m.Y H:i', (int)strtotime($s['scheduled_at']))])) ?></div>
                    </div>
                    <?= diff_summary_html(legal_text_diff($s['status'] === 'published' ? (string)$s['content'] : '', (string)$s['scheduled_content'])) ?>
                    <a class="pg-btn-secondary" style="padding:6px 12px;font-size:12px" href="<?= htmlspecialchars($url) ?>"><?= htmlspecialchars(t('changes.review_button')) ?></a>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($unseen): ?>
        <div class="pg-notice" id="agent-changes">
            <div class="pg-notice-head">
                <div>
                    <h2><?= htmlspecialchars(t('changes.agent_heading', ['count' => count($unseen)], count($unseen))) ?></h2>
                    <p><?= htmlspecialchars(t('changes.agent_sub')) ?></p>
                </div>
                <form method="post" action="/admin?project_id=<?= (int)$project['id'] ?>" style="margin:0">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="mark_changes_seen">
                    <input type="hidden" name="up_to" value="<?= (int)$unseen[0]['id'] ?>">
                    <button type="submit" class="pg-btn-secondary" style="padding:7px 13px;font-size:12.5px"><?= svg_icon('check', '', 13) ?> <?= htmlspecialchars(t('changes.mark_seen')) ?></button>
                </form>
            </div>
            <?php foreach (array_slice($unseen, 0, 5) as $v): ?><?= render_version_row($db, $v) ?><?php endforeach; ?>
            <?php if (count($unseen) > 5): ?>
                <div class="pg-change"><a href="/admin/audit?project_id=<?= (int)$project['id'] ?>"><?= htmlspecialchars(t('changes.more', ['count' => count($unseen) - 5])) ?></a></div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php
    return (string)ob_get_clean();
}

/** Karte "Letzte Änderungen" unter der Dokumentenmatrix. */
function render_recent_changes_card(PDO $db, array $project): string {
    $versions = project_recent_versions($db, (int)$project['id'], 6);
    if (!$versions) {
        return '';
    }
    ob_start();
    ?>
    <div class="pg-card">
        <div style="padding:20px 20px 14px;display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap">
            <div>
                <h2><?= htmlspecialchars(t('changes.recent_heading')) ?></h2>
                <p class="pg-card-sub"><?= htmlspecialchars(t('changes.recent_sub')) ?></p>
            </div>
            <a href="/admin/audit?project_id=<?= (int)$project['id'] ?>" style="font-size:12.5px;font-weight:600"><?= htmlspecialchars(t('changes.full_log')) ?></a>
        </div>
        <?php foreach ($versions as $v): ?><?= render_version_row($db, $v) ?><?php endforeach; ?>
    </div>
    <?php
    return (string)ob_get_clean();
}

/** Detailseite: /admin/change?version=ID (gespeicherte Fassung) oder ?pending=ID (offener Vorschlag). */
function handle_change_view(PDO $db, array $projects): void {
    $isPending = isset($_GET['pending']);
    $stmt = $db->prepare($isPending
        ? "SELECT * FROM pending_changes WHERE id = ?"
        : "SELECT * FROM translation_versions WHERE id = ?");
    $stmt->execute([(int)($_GET[$isPending ? 'pending' : 'version'] ?? 0)]);
    $change = $stmt->fetch();
    $doc = $change ? load_document_context($db, (int)$change['document_id']) : null;

    if (!$change || !$doc) {
        // Haeufigster Fall: der Vorschlag wurde inzwischen freigegeben oder verworfen.
        header('Location: /admin?msg=change_gone');
        exit;
    }
    if (!user_can_access_project($db, (int)$doc['project_id'])) {
        http_response_code(403);
        echo htmlspecialchars(t('admin.common.access_denied'));
        exit;
    }

    $stmt = $db->prepare("SELECT * FROM projects WHERE id = ?");
    $stmt->execute([(int)$doc['project_id']]);
    $project = $stmt->fetch();
    $_SESSION['admin_project_id'] = (int)$project['id'];

    $docId = (int)$doc['id'];
    $lang = (string)$change['lang'];
    $stmt = $db->prepare("SELECT * FROM translations WHERE document_id = ? AND lang = ?");
    $stmt->execute([$docId, $lang]);
    $live = $stmt->fetch() ?: null;

    if ($isPending) {
        $before = $live;
        $author = (string)$change['proposed_by'];
        $isStale = $change['base_hash'] !== translation_state_hash($live);
        $isCurrent = false;
    } else {
        $before = previous_version($db, $change);
        $author = (string)$change['user_name'];
        $isStale = false;
        $isCurrent = $live && $live['content'] === $change['content'] && $live['title'] === $change['title'] && $live['slug'] === $change['slug'];
    }
    $diff = legal_text_diff((string)($before['content'] ?? ''), (string)$change['content']);

    $fieldChanges = [];
    foreach (['title' => t('changes.field_title'), 'slug' => t('changes.field_slug')] as $field => $label) {
        if (isset($before[$field]) && $before[$field] !== $change[$field]) {
            $fieldChanges[] = [$label, $before[$field], $change[$field]];
        }
    }

    $editUrl = '/admin/edit?doc_id=' . $docId . '&lang=' . rawurlencode($lang);
    $heading = $isPending ? t('changes.page_pending') : t($change['status'] === 'draft' ? 'changes.page_draft' : 'changes.page_published');
    ?>
    <!DOCTYPE html>
    <html lang="<?= htmlspecialchars(current_locale()) ?>">
    <head>
        <meta charset="utf-8"><title><?= htmlspecialchars($change['title'] . ' - ' . $project['name']) ?></title>
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <link rel="icon" type="image/svg+xml" href="/paragrafy.svg">
        <?= theme_head_tags_admin() ?>
        <?= theme_base_css_admin($project['brand_color'] ?: '#F0A63C') ?>
        <?= changes_css() ?>
    </head>
    <body>
        <div class="pg-shell">
            <?= render_sidebar('dashboard', $project, $projects) ?>
            <div class="pg-main">
                <div class="pg-topbar">
                    <div class="pg-crumb"><a href="/admin?project_id=<?= (int)$project['id'] ?>"><?= htmlspecialchars($project['name']) ?></a> <span style="margin:0 4px">/</span> <strong><?= htmlspecialchars($heading) ?></strong></div>
                </div>
                <div class="pg-content" style="max-width:900px">
                    <h1 style="font-size:24px;font-weight:800;margin:0 0 8px"><?= htmlspecialchars($change['title']) ?> <span class="pg-change-lang" style="font-size:14px"><?= htmlspecialchars(strtoupper($lang)) ?></span></h1>
                    <p style="font-size:13.5px;color:var(--text-muted);margin:0 0 20px;line-height:1.7">
                        <?= htmlspecialchars($heading) ?> &middot; <?= actor_html($author) ?> &middot; <?= htmlspecialchars(local_datetime($change['created_at'])) ?>
                        &middot; <?= $before ? diff_summary_html($diff) : htmlspecialchars(t('changes.first_version')) ?>
                    </p>

                    <?php if ((string)$change['change_note'] !== ''): ?>
                        <div class="pg-card pg-card-pad"><strong><?= htmlspecialchars(t('changes.note_label')) ?></strong> <?= htmlspecialchars($change['change_note']) ?></div>
                    <?php endif; ?>
                    <?php if (($_GET['msg'] ?? '') === 'proposal_changed'): ?><div class="pg-alert pg-alert-amber"><div><?= htmlspecialchars(t('changes.proposal_changed')) ?></div></div><?php endif; ?>
                    <?php if ($isStale): ?><div class="pg-alert pg-alert-amber"><div><?= t('editor.pending_stale') ?></div></div><?php endif; ?>
                    <?php if ($isPending && !empty($live['scheduled_at'])): ?><div class="pg-alert pg-alert-amber"><div><?= t('editor.pending_scheduled') ?></div></div><?php endif; ?>

                    <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px">
                        <?php if ($isPending): ?>
                            <form method="post" action="<?= htmlspecialchars($editUrl) ?>" style="display:flex;gap:10px;flex-wrap:wrap;margin:0">
                                <?= csrf_field() ?>
                                <input type="hidden" name="proposal_hash" value="<?= translation_state_hash($change) ?>">
                                <button type="submit" name="action" value="approve_pending" class="pg-btn"><?= htmlspecialchars(t('changes.approve_button')) ?></button>
                                <button type="submit" name="action" value="discard_pending" class="pg-btn-secondary" onclick="return confirm(<?= htmlspecialchars((string)json_encode(t('editor.pending_discard_confirm')), ENT_QUOTES) ?>)"><?= htmlspecialchars(t('changes.discard_button')) ?></button>
                            </form>
                        <?php endif; ?>
                        <a class="pg-btn-secondary" href="<?= htmlspecialchars($editUrl) ?>"><?= svg_icon('edit', '', 13) ?> <?= htmlspecialchars(t('changes.edit_button')) ?></a>
                        <?php if ($live && $live['status'] === 'published'): ?>
                            <a class="pg-btn-secondary" target="_blank" href="https://<?= htmlspecialchars($project['domain'] . '/' . $lang . '/' . $live['slug']) ?>"><?= svg_icon('external', '', 13) ?> <?= htmlspecialchars(t('changes.live_button')) ?></a>
                        <?php endif; ?>
                        <?php if (!$isPending && !$isCurrent): ?>
                            <form method="post" action="<?= htmlspecialchars($editUrl) ?>" style="margin:0" onsubmit="return confirm(<?= htmlspecialchars((string)json_encode(t('changes.restore_confirm')), ENT_QUOTES) ?>)">
                                <?= csrf_field() ?>
                                <input type="hidden" name="version_id" value="<?= (int)$change['id'] ?>">
                                <button type="submit" name="action" value="restore_version" class="pg-btn-secondary"><?= htmlspecialchars(t('changes.restore_button')) ?></button>
                            </form>
                        <?php endif; ?>
                    </div>

                    <?php if ($fieldChanges): ?>
                        <div class="pg-card pg-card-pad pg-diff">
                            <?php foreach ($fieldChanges as [$label, $old, $new]): ?>
                                <div><strong><?= htmlspecialchars($label) ?>:</strong> <del><?= htmlspecialchars($old) ?></del> <ins><?= htmlspecialchars($new) ?></ins></div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div class="pg-card pg-card-pad">
                        <h2 style="margin-bottom:12px"><?= htmlspecialchars(t($isPending ? 'changes.diff_heading_pending' : 'changes.diff_heading')) ?></h2>
                        <?= $diff['html'] ?>
                    </div>
                </div>
            </div>
        </div>
    </body>
    </html>
    <?php
}
