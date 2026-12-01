<?php
/**
 * Tires: Reference (product) images vs Series renders, counted apart (tire-series-lib.php tireKindTallies() /
 * tireKindState() / tireSeriesForReferenceImage(); no migration — a reference image = tire_images.series_id IS NULL):
 *   - the Tires list: a Reference tally and a Series tally per tire (never one mixed number), a red pill per kind
 *     ("Reference · N" / "Series · N need changes"), the badge's split in its title
 *   - the Reference focus (&focus=ref): the overview (client-wide reference totals), the state chips (&refstate=), rows
 *     with the reference tally + state that open the tire's Reference view, a tire with no reference images, both seats
 *   - the tire page (admin): a "Reference images" and a "Series images" line with their own state, "Show only these"
 *   - Home's "Needs your changes" card and the admin's unscoped Tires chooser split reference / series
 *   - "Not a reference image…" (tire-status.php unset_reference): back into the series of its folder, or the posted
 *     one; never another tire's series; admin only; a non-reference image refused; the activity row
 *   - "Export open comments" area=reference: every tire's reference images, never a render or a series thread
 *   - trashed images never count
 * Seed (tests/seed.php): Klever AT2 (1) refs 1–3 approved, Series 1 = 4–11 (9 denied, 10–11 pending), Series 2 = 12–17
 * (17 denied); Klever RT (2) refs 18–19, Series 1 (id 3) = 20–24 approved; Kenetica Sport (3) refs 25–26, no series.
 */
require __DIR__ . '/lib.php';

$MEDIA = rtrim((string)(getenv('MEDIA_DIR') ?: '/tmp/portal-test/site/media'), '/');
$APP   = rtrim((string)(getenv('APP_DIR') ?: '/tmp/portal-test/site/portal'), '/');

function rfresh(): void {
    global $APP, $MEDIA;
    shell_exec('php ' . escapeshellarg(dirname(__DIR__) . '/seed.php') . ' ' . escapeshellarg($APP) . ' ' . escapeshellarg($MEDIA) . ' 2>&1');
}
function rtest(string $name, callable $fn): void { test($name, function () use ($fn) { rfresh(); $fn(); }); }

/** The Tires-list row of one tire: its <li>…</li> (string ops — a (?!…)* regex runs out of PCRE JIT stack on long rows). */
function rowOf(string $html, int $tid): string {
    $p = strpos($html, 'data-collection="' . $tid . '"');
    ok($p !== false, "row of tire $tid");
    $start = strrpos(substr($html, 0, $p), '<li');
    $end = strpos($html, '</li>', $p);
    return substr($html, $start, $end + 5 - $start);
}
/** [pending, approved, denied, state] of a data-tally="<kind>" line in $html, or null. */
function tally(string $html, string $kind): ?array {
    if (!preg_match('#data-tally="' . $kind . '" data-tally-state="([a-z]+)" data-tally-pending="(\d+)" data-tally-approved="(\d+)" data-tally-denied="(\d+)"#', $html, $m)) return null;
    return [(int)$m[2], (int)$m[3], (int)$m[4], $m[1]];
}
/** [pending, approved, denied, state] of the tire page's data-tire-kind="<kind>" line, or null. */
function kindLine(string $html, string $kind): ?array {
    if (!preg_match('#data-tire-kind="' . $kind . '" data-kind-state="([a-z]+)"\s+data-kind-pending="(\d+)" data-kind-approved="(\d+)" data-kind-denied="(\d+)"#', $html, $m)) return null;
    return [(int)$m[2], (int)$m[3], (int)$m[4], $m[1]];
}
function act31(string $type, int $id, string $text): void {
    db()->prepare("INSERT INTO activity_log (company_id, entity_type, entity_id, action, actor, summary, detail, client_contact_id, created_at)
                   VALUES (1, ?, ?, 'commented', 'client', 'test', ?, 1, NOW() - INTERVAL 5 MINUTE)")->execute([$type, $id, $text]);
}
function tstat(array $data, string $role = 'admin'): array {
    return post('tire-status.php', $data + ['actor' => $role === 'admin' ? 'admin' : 'client', 'client' => 'kenda'], $role, [], ['Accept' => 'application/json']);
}

rtest('the Tires list: Reference and Series tallies apart, per tire — never one mixed number', function () {
    $l = status(get('assets.php?client=kenda&view=collections'), 200)['body'];
    $r1 = rowOf($l, 1);
    is(tally($r1, 'reference'), [0, 3, 0, 'allok'], 'AT2 reference: 3 approved');
    is(tally($r1, 'series'), [2, 10, 2, 'denied'], 'AT2 series: 2 to review · 10 approved · 2 need changes');
    has($r1, '2 series</span> 2 to review · 10 approved · 2 need changes', 'the series line reads plainly');
    has($r1, 'data-ref-denied="0" data-series-denied="2"', 'the red pill knows it is the series');
    has($r1, 'title="0 reference · 2 series images need changes">Needs changes<', 'never one mixed number');
    hasNot($r1, '>2 need changes<', 'no bare mixed count');
    has($r1, 'data-tire-denied', 'still marked as needing changes');
    has($r1, 'title="0 reference · 2 series to review"', 'the badge says what it counts');
    $r3 = rowOf($l, 3);
    is(tally($r3, 'reference'), [0, 2, 0, 'allok']);
    is(tally($r3, 'series'), null, 'no series → no series line');
    // the product images now need changes too: two separate pills, two separate numbers
    db()->exec("UPDATE tire_images SET status = 'denied' WHERE id = 2");
    db()->exec("UPDATE tire_images SET status = 'pending' WHERE id = 3");
    $r1 = rowOf(get('assets.php?client=kenda&view=collections')['body'], 1);
    is(tally($r1, 'reference'), [1, 1, 1, 'denied']);
    is(tally($r1, 'series'), [2, 10, 2, 'denied'], 'the series numbers do not move');
    has($r1, 'data-ref-denied="1" data-series-denied="2"');
    has($r1, 'Reference</span> 1 to review · 1 approved · 1 needs changes');
    // the client seat: the same split, its own words (denied = its Sent back), no admin pills
    $c = status(get('assets.php?client=kenda&view=collections', 'client'), 200)['body'];
    $cr = rowOf($c, 1);
    is(tally($cr, 'reference'), [1, 1, 1, 'denied']);
    has($cr, '1 sent back');
    hasNot($cr, 'data-tire-denied');
});

rtest('trashed images never count, a tire without series keeps its one reference line', function () {
    db()->exec("UPDATE tire_images SET trashed_at = NOW() WHERE id IN (1, 9)");
    $r1 = rowOf(get('assets.php?client=kenda&view=collections')['body'], 1);
    is(tally($r1, 'reference'), [0, 2, 0, 'allok'], 'trashed reference 1 is out');
    is(tally($r1, 'series'), [2, 10, 1, 'denied'], 'trashed render 9 is out');
});

rtest('the Reference focus: overview, state chips, rows that open the tire’s Reference view', function () {
    $f = status(get('assets.php?client=kenda&view=collections&focus=ref'), 200)['body'];
    has($f, 'data-ref-overview');
    has($f, 'data-ref-pending="0" data-ref-approved="7" data-ref-denied="0"', 'client-wide reference totals (3 + 2 + 2)');
    has($f, 'data-focus-chip="ref"');
    ok(preg_match('#data-focus-chip="ref"[^>]*aria-current|aria-current="page" data-focus-chip="ref"#', $f) === 1, 'the focus chip is on');
    ok(preg_match('#data-ref-state-chip="allok">\s*All approved<span class="as-chip-count">3</span>#', $f) === 1, '3 tires all approved');
    hasNot($f, 'data-tally="series"', 'no series numbers in the focus');
    has($f, 'data-ref-mini', 'the reference images themselves');
    has($f, 'item=3&amp;series=ref', 'a row opens the Reference view');
    // one reference image needs changes, another tire has none at all
    db()->exec("UPDATE tire_images SET status = 'denied' WHERE id = 2");
    db()->exec("DELETE FROM tire_images WHERE id IN (25, 26)");
    $f = get('assets.php?client=kenda&view=collections&focus=ref')['body'];
    ok(preg_match('#data-ref-state-chip="denied">\s*Needs changes<span class="as-chip-count">1</span>#', $f) === 1, '1 tire needs changes');
    ok(preg_match('#data-ref-state-chip="empty">\s*None yet<span class="as-chip-count">1</span>#', $f) === 1, '1 tire without reference images');
    has(rowOf($f, 1), 'data-ref-row="denied"');
    has(rowOf($f, 1), 'data-kind-state="denied"');
    has(rowOf($f, 3), 'No reference images yet');
    has($f, 'data-focus-ref-denied>1<', 'the focus chip carries the count');
    $only = get('assets.php?client=kenda&view=collections&focus=ref&refstate=denied')['body'];
    has($only, 'data-collection="1"');
    hasNot($only, 'data-collection="2"');
    hasNot($only, 'data-collection="3"');
    has(rowOf($only, 1), 'item=1&amp;series=ref&amp;filter=denied', 'opens straight onto the reference images that need changes');
    $none = get('assets.php?client=kenda&view=collections&focus=ref&refstate=pending')['body'];
    has($none, 'in this state', 'an empty state of its own');
    // the client seat has the focus too (its own words, never the admin's export button)
    $c = status(get('assets.php?client=kenda&view=collections&focus=ref', 'client'), 200)['body'];
    has($c, 'data-ref-overview');
    hasNot($c, 'data-refs-cexp');
    has($c, 'data-focus-chip="ref"');
    // a bad refstate is ignored, the plain list never shows the overview
    status(get('assets.php?client=kenda&view=collections&focus=ref&refstate=nope'), 200);
    hasNot(get('assets.php?client=kenda&view=collections')['body'], 'data-ref-overview');
});

rtest('the tire page (admin): a Reference line and a Series line, each with its own state', function () {
    $t = status(get('assets.php?client=kenda&view=collections&item=1'), 200)['body'];
    is(kindLine($t, 'reference'), [0, 3, 0, 'allok'], 'reference: all approved');
    is(kindLine($t, 'series'), [2, 10, 2, 'denied'], 'series: 2 need changes');
    has($t, 'data-tire-state="denied"', 'the whole tire still needs changes');
    has($t, 'data-ref-only-link');
    ok(preg_match('#href="([^"]+)" data-ref-only-link#', $t, $m) === 1, 'Show only these');
    has($m[1], 'series=ref'); has($m[1], 'filter=approved', '→ the approved reference images');
    $t3 = get('assets.php?client=kenda&view=collections&item=3')['body'];
    is(kindLine($t3, 'reference'), [0, 2, 0, 'allok']);
    is(kindLine($t3, 'series'), null, 'no series line without series');
    hasNot($t3, 'data-ref-only-link', 'nothing to narrow without series');
    hasNot(get('assets.php?client=kenda&view=collections&item=1', 'client')['body'], 'data-tire-kind', 'admin only');
});

rtest('Home "Needs your changes" and the unscoped Tires chooser split reference / series', function () {
    db()->exec("UPDATE tire_images SET status = 'denied' WHERE id = 2");
    $h = status(get('?client=kenda'), 200)['body'];
    has($h, '1 reference in Tires');
    has($h, '2 series in Tires');
    db()->exec("UPDATE tire_images SET status = 'pending' WHERE id IN (18, 19)");
    $ch = status(get('assets.php?view=collections'), 200)['body'];
    has($ch, '4 to review (2 reference)', 'Kenda: 2 renders + 2 reference images to review');
});

rtest('"Not a reference image…": back to its own series, or the one posted — admin only', function () {
    // a render promoted with Set as reference goes back to the series of its folder
    status(tstat(['action' => 'set_reference', 'id' => 10]), 200);
    is(q1("SELECT series_id FROM tire_images WHERE id = 10"), null, 'now a reference image');
    is(tally(rowOf(get('assets.php?client=kenda&view=collections')['body'], 1), 'reference'), [1, 3, 0, 'pending'], 'counted as reference');
    $r = status(tstat(['action' => 'unset_reference', 'id' => 10]), 200);
    is($r['json']['series_id'], 1, 'Series 1 (its folder)');
    is($r['json']['series_name'], 'Series 1');
    is((int)q1("SELECT series_id FROM tire_images WHERE id = 10"), 1);
    is(q1("SELECT status FROM tire_images WHERE id = 10"), 'pending', 'status untouched');
    is(tally(rowOf(get('assets.php?client=kenda&view=collections')['body'], 1), 'reference'), [0, 3, 0, 'allok'], 'back with the series');
    ok((int)q1("SELECT COUNT(*) FROM activity_log WHERE entity_type = 'tire_image' AND entity_id = 10 AND action = 'unset_reference'") === 1, 'logged');
    // an uploaded reference photo has no folder of its own: a series must be named
    is(status(tstat(['action' => 'unset_reference', 'id' => 1]), 400)['json']['error'], 'Pick the series this image belongs in.');
    status(tstat(['action' => 'unset_reference', 'id' => 1, 'series_id' => 3]), 404, 'another tire’s series');
    $r = status(tstat(['action' => 'unset_reference', 'id' => 1, 'series_id' => 2]), 200);
    is((int)q1("SELECT series_id FROM tire_images WHERE id = 1"), 2);
    ok((int)q1("SELECT sort_order FROM tire_images WHERE id = 1") > 6, 'appended to the series');
    status(tstat(['action' => 'unset_reference', 'id' => 4]), 400, 'a render is not a reference image');
    status(tstat(['action' => 'unset_reference', 'id' => 2, 'series_id' => 1], 'client'), 403, 'never the client');
    status(post('tire-status.php', ['action' => 'unset_reference', 'id' => 2, 'series_id' => 1], 'anon', [], ['Accept' => 'application/json']), 401, 'nor anyone signed out');
    is(q1("SELECT series_id FROM tire_images WHERE id = 2"), null, 'untouched');
    // the viewer's menu item exists for the admin only
    has(get('assets.php?client=kenda&view=collections&item=1&series=ref&filter=approved')['body'], 'data-viewer-unset-reference');
    hasNot(get('assets.php?client=kenda&view=collections&item=1&series=ref&filter=approved', 'client')['body'], 'data-viewer-unset-reference');
});

rtest('Export open comments area=reference: every tire’s reference images, never a render or a series thread', function () {
    act31('tire_image', 2, 'Reference two: wrong sidewall');
    act31('tire_image', 18, 'RT reference: logo is off');
    act31('tire_image', 9, 'Render: tread warped');
    act31('tire_series', 1, 'Series 1 as a whole');
    $c = status(post('comment-export.php', ['action' => 'count', 'client' => 'kenda', 'area' => 'reference'], 'admin', [], ['Accept' => 'application/json']), 200)['json'];
    is($c['comments'], 2, 'the two reference comments only');
    is($c['area'], 'reference');
    is(end($c['scope_path']), 'Reference images (every tire)');
    ok(strpos($c['filename'], 'kenda-reference-open-comments-') === 0, 'the zip is named for it');
    $all = post('comment-export.php', ['action' => 'count', 'client' => 'kenda', 'area' => 'tires'], 'admin', [], ['Accept' => 'application/json'])['json'];
    is($all['comments'], 4, 'area=tires still has everything');
    // with a tire, area=reference = that tire's Reference set
    $t = post('comment-export.php', ['action' => 'count', 'client' => 'kenda', 'area' => 'reference', 'tire' => 2], 'admin', [], ['Accept' => 'application/json'])['json'];
    is([$t['comments'], $t['series']], [1, 'ref']);
    // the overview's button counts the same
    $f = get('assets.php?client=kenda&view=collections&focus=ref')['body'];
    ok(preg_match('#data-cexp-area="reference"[^>]*data-cexp-open-count="2"|data-cexp-open-count="2"[^>]*data-cexp-area="reference"#', $f) === 1, 'Export (2) on the overview');
    status(post('comment-export.php', ['action' => 'count', 'client' => 'kenda', 'area' => 'reference'], 'client', [], ['Accept' => 'application/json']), 403);
});

finish();
