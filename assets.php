<?php
/**
 * Assets + Tires — Stage 1 review (spec §4.2). Replaces library.php and the tires
 * module of features.php. Two tabs, one home each (no Library · Tires switch any more):
 *
 *   assets.php?client=<slug>[&view=library|collections][&item=<tire id>]
 *              [&filter=pending|approved|denied][&asset=<id>&kind=library|tire]
 *
 *   view=library      the Assets tab: the client's disk-synced library_images as a square grid
 *   view=collections  the Tires tab: the client's tires (titled with tiresLabel(), "Tires" unless
 *                     companies.feature_label says otherwise; admin: a "New tire" button);
 *                     item=<tire id> opens one tire as the same grid. A client without the Tires
 *                     tab (companyHasTires()) is sent to the Library (302) — old links never dead-end.
 *   (no client)       admin: a client chooser in place (view=collections: the clients with Tires);
 *                     client seat: the "missing client" page (400)
 *   filter            pending (default) | approved | denied. denied = the admin's Needs changes grid / the client's
 *                     "Sent back" LIST (sentback-lib.php): every image it marked Needs changes that Joust has not
 *                     replaced yet — Library (view=library), every tire (view=collections, the Tires list's "Sent back"
 *                     chip) or one tire (item=…, all its series + reference images) — each row with the client's note,
 *                     when, "Joust is reworking this" / "Being reworked" (Redo queue) and Joust's latest reply. A row
 *                     is the grid's [data-asset] element, so the viewer opens over the list (Approve instead asks first;
 *                     Add a comment opens the Comments panel). Grids, the Reference strip and tire thumbnails keep
 *                     excluding denied images for the client (AND status <> 'denied').
 *   asset + kind      deep link: open the full-screen viewer on that item
 *   focus=ref         (the Tires list) Reference images only: the overview of every tire's reference (product) images —
 *                     tireKindTallies() per tire, the client-wide totals, state chips (&refstate=denied|pending|allok|
 *                     empty) and rows that open each tire's Reference view. Without it every row still shows the
 *                     Reference and the Series tallies apart ("Reference 3 approved" / "2 series 40 approved · 42 need
 *                     changes"): a reference image = tire_images.series_id IS NULL (tire-series-lib.php).
 *
 * Tapping a thumbnail opens the media viewer (partials/components/media-viewer.php
 * + App.viewer in static/js/assets.js): Approve / Deny-with-note / more, swipe to
 * navigate, auto-advance after each decision. Multi-select ("Select" in the nav
 * bar) batch-approves (denials always need a reason); for the admin, approved
 * tiles add "Create post with N" (the New post pop-up), "Download" (a zip of the
 * selection — export.php scope=selection) and "Export" (its manifest CSV).
 * Admin "Upload" buttons (Library controls, the series head, the Reference card)
 * open the Upload sheet with the destination preselected (upload-sheet.js).
 * Redo queue (redo-lib.php, admin): a "Redo N" chip next to the filters (→ redo.php), "Mark for redo" in the
 * select bar and the viewer ⋯ menu (the #asActionSheet sheet, above the viewer); queued tiles carry data-redo
 * and a pill ("Redo" / the client's "Being reworked" — never the note). Library: "Move to tire…" (select bar +
 * viewer ⋯) → library-move.php.
 *
 * Role is enforced here in PHP (isAdmin()): admin-only markup is never rendered
 * for a client, and client grids exclude denied rows in SQL (its denied ones are the Sent back list).
 *
 * ASSUMPTION (no schema change allowed): tires has no reference-image column, so
 * the lowest sort_order image of a collection is treated as the reference (the
 * "real tire") and pinned at the top of the collection view. Admin controls the
 * upload order in add-feature.php.
 *
 * Tire series (tire-series-lib.php, feature-gated by hasTireSeries()):
 *   Reference card (series on): always on top of an open tire, above the switcher — "Reference · N approved",
 *                      the approved reference images as a strip of sm tiles (tap → viewer), "+ M to review" →
 *                      series=ref; pending ones ("To Review") when none is approved; empty state (admin: "Add
 *                      reference images"). The switcher's first chip reads "Reference · N" (N approved).
 *   &series=<id>|ref   which series of the open collection the grid shows
 *                      (ref = the reference images, i.e. rows without a series);
 *                      default = the first series with pending images, else Reference
 *   &image=<id>        deep link alias of asset=<id>&kind=tire (the image's own
 *                      series — and media type — win over an inconsistent &series= / &type=)
 *   &type=photos|videos|all
 *                      media type of the series grid (tire-series-lib.php tireMediaTypeSql(),
 *                      applied in SQL so paging respects it). Default: photos when the
 *                      series holds at least one video (the Photos · Videos control is
 *                      rendered only then), else all; the Reference view defaults to all.
 *                      Videos are heavy, so a series never puts them on the page unasked.
 *   &offset=<n>        paging: the grid (Library or a series) renders ASSETS_PAGE tiles from that offset
 *                      (a Library deep link past page 1 renders the pages up to it)
 *   &partial=1         answer with the tile markup only (the "Load more" fetch)
 *
 * Images: tiles show the sm preview (pvImg(), preview-ui.php: srcset / sizes / width / height / lazy),
 * data-src = the lg preview the viewer opens, data-original = the file itself (Download, "View original").
 *   &partial=comments&kind=tire|library&id=<image id>
 *                      JSON {ok, kind, id, count, html}: the image's comment thread
 *                      (commentThreadHtml() over commentThread(): deny notes and plain
 *                      comments, client vs Joust styling) for the viewer's Comments
 *                      panel, fetched lazily per image. Tenant-checked like the grid.
 *   &rescan=1          ask syncTireSeries() to rescan media/tires/<tire>/ now
 *   &manage=series     (admin, an open tire) open the Manage series sheet on load — rename / reorder / delete
 *                      series, their Google Drive links, add a series, the FTP folder, Rescan folders and
 *                      Repair server rules (static/js/series-manage.js; the old Studio Renders tab lands here)
 */

require __DIR__ . '/db.php';
require __DIR__ . '/helpers.php';
require_once __DIR__ . '/partials/components/comment-thread.php';   // commentThreadHtml() for the viewer's Comments panel
require_once __DIR__ . '/export-lib.php';                            // exportZipSupported(): the admin select bar's Download
require_once __DIR__ . '/comment-export-lib.php';                    // admin: "Export N open" counts (cexpPageCounts(), one collect per page)
if (is_file(__DIR__ . '/tire-series-lib.php')) { require_once __DIR__ . '/tire-series-lib.php'; }

$isAdmin  = isAdmin();
$seriesOn = function_exists('hasTireSeries') && hasTireSeries($pdo);   // migration-gated feature
if (!defined('ASSETS_PAGE')) { define('ASSETS_PAGE', 60); }              // tiles per page (200-file series must not reflow)

// ---------------------------------------------------------------------
// Scope — Assets only makes sense for one client.
// ---------------------------------------------------------------------
if (!$client) {
    if ($isAdmin) {
        // Unscoped admin (the sidebar Assets tab with no client): choose a client right here instead of bouncing to Home.
        // view=collections (an old unscoped Tires link) lists only the clients that have Tires.
        $wantTires = (($_GET['view'] ?? '') === 'collections');
        $choose = []; $pend = [];
        try {
            $choose = $pdo->query("SELECT id, name, slug, logo_url, feature_label FROM companies ORDER BY name ASC")->fetchAll();
            $refSum = $seriesOn ? 'SUM(ti.series_id IS NULL)' : 'COUNT(*)';   // of them, the reference (product) images
            foreach ($pdo->query("SELECT t.company_id AS cid, COUNT(*) AS n, {$refSum} AS ref FROM tire_images ti INNER JOIN tires t ON t.id = ti.tire_id
                                   WHERE ti.status = 'pending'" . trashAnd($pdo, 'tire_image', 'ti') . " GROUP BY t.company_id")->fetchAll() as $r) { $pend[(int)$r['cid']]['tire'] = (int)$r['n']; $pend[(int)$r['cid']]['ref'] = (int)$r['ref']; }
            if (hasLibraryImagesTable($pdo)) {
                foreach ($pdo->query("SELECT company_id AS cid, COUNT(*) AS n FROM library_images WHERE status = 'pending'" . trashAnd($pdo, 'library_image') . " GROUP BY company_id")->fetchAll() as $r) {
                    $pend[(int)$r['cid']]['library'] = (int)$r['n'];
                }
            }
        } catch (Throwable $e) { error_log('assets chooser query failed: ' . $e->getMessage()); }
        $pageTitle   = $wantTires ? 'Tires' : 'Assets';
        $htmlTitle   = $pageTitle . ' — Joust Media';
        $navSubtitle = 'All clients';
        $navTrailing = joustAvatar();
        $activeTab   = 'assets';
        include __DIR__ . '/partials/layout-top.php';
        echo insetListOpen('Choose a client', ['attrs' => ['data-assets-clients' => $wantTires ? 'tires' : 'library']]);
        $shown = 0;
        foreach ($choose as $co) {
            if ($wantTires && !companyHasTires($co, $pdo)) continue;
            $n = (int)($pend[(int)$co['id']][$wantTires ? 'tire' : 'library'] ?? 0);
            echo insetRow([
                'href'     => clientUrl('assets.php', ['client' => $co['slug'], 'view' => $wantTires ? 'collections' : null]),
                'leading'  => clientAvatar($co, 'ui-avatar--lg'),
                'title'    => $co['name'],
                'subtitle' => $wantTires ? tiresLabel($co) . ($n > 0 ? ' · ' . $n . ' to review' . (($nr = (int)($pend[(int)$co['id']]['ref'] ?? 0)) > 0 ? ' (' . $nr . ' reference)' : '') : '') : 'Library' . ($n > 0 ? ' · ' . $n . ' to review' : ''),
                'trailing' => $n > 0 ? '<span class="ui-badge">' . ($n > 99 ? '99+' : $n) . '</span>' : '',
                'chevron'  => true,
                'attrs'    => ['data-client-row' => $co['slug']],
            ]);
            $shown++;
        }
        if (!$shown) echo '<li><div class="ui-row"><div class="ui-row-body"><div class="ui-row-subtitle">' . ($wantTires ? 'No client has Tires yet.' : 'No clients yet.') . '</div></div></div></li>';
        echo insetListClose($wantTires ? 'Each client\'s tires, their series and reference images.' : 'Each client\'s Library: their own photos and videos to review.');
        include __DIR__ . '/partials/layout-bottom.php';
        exit;
    }
    http_response_code(400);
    $pageTitle   = 'Assets';
    $navTrailing = '';
    $showTabs    = false;
    $includeSheet = false;
    include __DIR__ . '/partials/layout-top.php';
    echo '<div class="ui-empty">This link is missing its client. Please use the review link Joust sent you.</div>';
    include __DIR__ . '/partials/layout-bottom.php';
    exit;
}

$cid  = (int)$client['id'];
$slug = (string)$client['slug'];

// ---------------------------------------------------------------------
// Params
// ---------------------------------------------------------------------
$view    = (($_GET['view'] ?? 'library') === 'collections') ? 'collections' : 'library';
$itemId  = max(0, (int)($_GET['item'] ?? 0));
$filters = ['pending', 'approved', 'denied'];   // denied: the admin's Needs changes grid / the client's Sent back list
$filter  = in_array($_GET['filter'] ?? '', $filters, true) ? (string)$_GET['filter'] : 'pending';
// The Tires list's Reference focus (&focus=ref): every tire's reference (product) images only — their own tally and
// state, the cross-tire overview on top, rows that open the tire's Reference view. &refstate= narrows the rows to one
// state (denied = Needs changes, pending = To Review, allok = all approved, empty = no reference images yet).
$focus    = (($_GET['focus'] ?? '') === 'ref') ? 'ref' : '';
$refState = in_array($_GET['refstate'] ?? '', ['denied', 'pending', 'allok', 'empty'], true) ? (string)$_GET['refstate'] : '';

$deepId   = max(0, (int)($_GET['asset'] ?? 0));
$deepKind = in_array($_GET['kind'] ?? '', ['library', 'tire'], true) ? (string)$_GET['kind'] : '';
if ($deepId === 0 && (int)($_GET['image'] ?? 0) > 0) { $deepId = (int)$_GET['image']; $deepKind = 'tire'; }   // &image= alias
$deepOpen = null;      // ['kind' => …, 'id' => …] once resolved
$notice   = '';        // one-off toast for the client (e.g. deep link no longer available)

// Series (validated: a positive int or the literal 'ref'; anything else = "not given")
$seriesReq = null;
if (($_GET['series'] ?? '') === 'ref') { $seriesReq = 'ref'; }
elseif (ctype_digit((string)($_GET['series'] ?? '')) && (int)$_GET['series'] > 0) { $seriesReq = (int)$_GET['series']; }
$partial = (($_GET['partial'] ?? '') === '1');
$offset  = max(0, (int)($_GET['offset'] ?? 0));
// Media type (validated: photos | videos | all; anything else = "not given" → the view's default below)
$typeReq = null;
if (function_exists('tireMediaTypeKey') && tireMediaTypeKey($_GET['type'] ?? '', '') !== '') { $typeReq = tireMediaTypeKey($_GET['type'] ?? ''); }

$libReady       = hasLibraryImagesTable($pdo);
$clientOnly     = $isAdmin ? '' : " AND status <> 'denied'";        // spec §2 / §7: filtered in SQL, never CSS
$clientOnlyTi   = $isAdmin ? '' : " AND ti.status <> 'denied'";
// Joust's Trash (trash-lib.php): out of every grid, count, strip, list and deep link here — for both seats
$trLib  = trashAnd($pdo, 'library_image');          // library_images (unaliased)
$trTire = trashAnd($pdo, 'tire_image');             // tire_images (unaliased)
$trTi   = trashAnd($pdo, 'tire_image', 'ti');       // tire_images ti
$hasDisplayName = false;
try { $hasDisplayName = $pdo->query("SHOW COLUMNS FROM tire_images LIKE 'display_name'")->rowCount() > 0; } catch (Throwable $e) {}
$nameSel   = $hasDisplayName ? ', ti.display_name' : ", '' AS display_name";
$seriesSel = $seriesOn ? ', ti.series_id' : ", NULL AS series_id";   // tire_images.series_id (NULL = reference image) — tire-series-lib.php migration
$hasLog    = hasActivityLog($pdo);

// ---------------------------------------------------------------------
// &partial=comments — the viewer's Comments panel: one image's thread as JSON.
// Tenant rule: the company of the page's client (a client opens its own sent-back — denied — images from its
// Sent back list), so the answer is 404 for anything else.
// ---------------------------------------------------------------------
if (($_GET['partial'] ?? '') === 'comments') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $cKind = in_array($_GET['kind'] ?? '', ['library', 'tire'], true) ? (string)$_GET['kind'] : '';
    $cId   = max(0, (int)($_GET['id'] ?? 0));
    $hit   = null;
    if ($cKind === 'library' && $cId > 0 && $libReady) {
        $s = $pdo->prepare("SELECT id FROM library_images WHERE id = ? AND company_id = ?{$trLib}");
        $s->execute([$cId, $cid]);
        $hit = $s->fetch();
    } elseif ($cKind === 'tire' && $cId > 0) {
        $s = $pdo->prepare("SELECT ti.id FROM tire_images ti INNER JOIN tires t ON t.id = ti.tire_id WHERE ti.id = ? AND t.company_id = ?{$trTi}");
        $s->execute([$cId, $cid]);
        $hit = $s->fetch();
    }
    if (!$hit) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Image not found']);
        exit;
    }
    $rows = $hasLog ? commentThread($pdo, $cKind === 'tire' ? 'tire_image' : 'library_image', $cId) : [];
    // the Comments panel is open = the thread was read (tracking-lib.php unread markers)
    if (function_exists('trackingViewer') && ($tv = trackingViewer($pdo))) trackingMarkSeen($pdo, $tv, $cKind === 'tire' ? 'tire_image' : 'library_image', $cId);
    // a deleted comment keeps its place ("Comment deleted"); the count is the live ones
    $rows = array_values(array_filter($rows, static function ($r) { return trim((string)($r['detail'] ?? '')) !== '' || !empty($r['deleted_at']); }));
    echo json_encode([
        'ok'    => true,
        'kind'  => $cKind,
        'id'    => $cId,
        'count' => count(commentsLive($rows)),
        'html'  => commentThreadHtml($rows, ['empty' => 'No comments yet.', 'class' => 'ui-viewer-thread-list']),
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

// ---------------------------------------------------------------------
// Deep link → resolve the item's view / collection / filter first so the
// rendered grid actually contains it. A client's denied image opens in its Sent back list (filter=denied).
// ---------------------------------------------------------------------
if ($deepId > 0 && $deepKind !== '') {
    $hit = null;
    if ($deepKind === 'library' && $libReady) {
        $s = $pdo->prepare("SELECT id, status FROM library_images WHERE id = ? AND company_id = ?{$trLib}");
        $s->execute([$deepId, $cid]);
        $hit = $s->fetch();
        if ($hit) { $view = 'library'; $itemId = 0; }
    } elseif ($deepKind === 'tire') {
        $s = $pdo->prepare("
            SELECT ti.id, ti.status, ti.tire_id, ti.image_url{$seriesSel}
              FROM tire_images ti
              INNER JOIN tires t ON t.id = ti.tire_id
             WHERE ti.id = ? AND t.company_id = ?{$trTi}
        ");
        $s->execute([$deepId, $cid]);
        $hit = $s->fetch();
        if ($hit) {
            $view = 'collections'; $itemId = (int)$hit['tire_id'];
            if ($seriesOn) {
                $seriesReq = !empty($hit['series_id']) ? (int)$hit['series_id'] : 'ref';   // the image's own series wins
                // …and so does its media type: a video deep link opens the Videos view (the default Photos view would hide it),
                // a photo linked with &type=videos opens Photos. An explicit &type=all is left alone (the image is in that list).
                $isVideo = isVideoExt(strtolower(pathinfo((string)$hit['image_url'], PATHINFO_EXTENSION)));
                if ($typeReq !== 'all') { $typeReq = $isVideo ? 'videos' : ($typeReq === 'videos' ? 'photos' : $typeReq); }
            }
        }
    }
    if ($hit && in_array($hit['status'], $filters, true)) {
        $filter   = (string)$hit['status'];
        $deepOpen = ['kind' => $deepKind, 'id' => (int)$hit['id']];
    } else {
        // gone, or in Joust's Trash (trash-lib.php): a neutral note for the client, "in the Trash" for Joust
        $notice = ($isAdmin && trashIsTrashed($pdo, $deepKind === 'library' ? 'library_image' : 'tire_image', $deepId))
            ? 'That image is in the Trash — open Trash to restore it.' : 'This item is no longer available.';
    }
}

// ---------------------------------------------------------------------
// Tires tab only exists for companies with tires (module on or any rows — tabbar.php). Without it the
// Tires view has no home in the nav, so an old view=collections link lands on the Library instead.
// ---------------------------------------------------------------------
$hasTiresTab = companyHasTires($client, $pdo);
if ($view === 'collections' && !$hasTiresTab && !$partial) {
    header('Location: ' . clientUrl('assets.php', ['filter' => $filter !== 'pending' ? $filter : null]), true, 302);
    exit;
}

// ---------------------------------------------------------------------
// Labels
// ---------------------------------------------------------------------
// The tire content in the client's own words: companies.feature_label when set (the only per-company
// term in the schema), else "Tires" — the same word as the tab (tiresLabel(), helpers.php).
$collectionsLabel = tiresLabel($client);

$filterLabels = ['pending' => 'To Review', 'approved' => 'Approved', 'denied' => $isAdmin ? 'Needs changes' : sentBackLabel()];
// The client's Sent back (filter=denied): a list, never the grid (sentback-lib.php) — Library, every tire, or one tire.
$sentBackMode = !$isAdmin && $filter === 'denied';

/** URL for this page with the current scope merged with $extra (null drops a key). */
if (!function_exists('assetsUrl')) {
    function assetsUrl(array $extra = []): string {
        global $view, $itemId, $filter, $seriesKey, $typeKey;
        $base = ['view' => $view, 'item' => $itemId > 0 ? $itemId : null, 'filter' => $filter,
                 'series' => (isset($seriesKey) && $seriesKey !== '' && $itemId > 0) ? $seriesKey : null,
                 'type'   => (isset($typeKey) && $typeKey !== '' && $itemId > 0) ? $typeKey : null];
        return clientUrl('assets.php', array_merge($base, $extra));
    }
}

/** "1.2 GB" / "340 MB" / "12 KB" for a video tile's size caption ('' at 0). */
if (!function_exists('assetsHumanBytes')) {
    function assetsHumanBytes(int $bytes): string {
        if ($bytes <= 0) return '';
        if ($bytes >= 1073741824) return rtrim(rtrim(number_format($bytes / 1073741824, 1, '.', ''), '0'), '.') . ' GB';
        if ($bytes >= 1048576)    return (string)(int)round($bytes / 1048576) . ' MB';
        return (string)max(1, (int)round($bytes / 1024)) . ' KB';
    }
}

/** Root-rooted URL for whatever tireImageSrc()/tireImageThumb() hand back (root-rooted, absolute, or app-relative 'uploads/…'). */
if (!function_exists('assetsRootUrl')) {
    function assetsRootUrl(string $url): string {
        $url = trim($url);
        if ($url === '') return '';
        if ($url[0] === '/' || preg_match('#^(https?:)?//#i', $url)) return $url;
        return basePath() . '/' . ltrim($url, '/');
    }
}

/**
 * One grid tile. $index is the absolute position (offset + i) so aria-labels stay
 * "n of N" across pages; the same markup is answered by &partial=1 for "Load more".
 */
if (!function_exists('assetsTileHtml')) {
    function assetsTileHtml(array $it, int $index, int $total): string {
        $endpoint = basePath() . ($it['kind'] === 'tire' ? '/tire-status.php' : '/library-status.php');
        $cls   = 'ui-thumb as-thumb' . ($it['status'] === 'approved' ? ' ui-thumb--approved' : '');
        // Previews: the tile shows the sm derivative (srcset), the viewer opens the lg one (data-src),
        // Download / "View original" use the untouched file (data-original). Videos keep their one URL.
        $pv    = $it['type'] === 'video' ? ['thumb' => $it['src'], 'large' => $it['src'], 'original' => $it['src']] : pvUrls((string)$it['src']);
        $out  = '<button type="button" class="' . esc($cls) . '" role="listitem"'
              . ' id="' . esc(($it['kind'] === 'tire' ? 'image-' : 'lib-') . $it['id']) . '"'
              . ' data-asset data-id="' . (int)$it['id'] . '" data-kind="' . esc($it['kind']) . '" data-status="' . esc($it['status']) . '"'
              . ' data-src="' . esc($pv['large']) . '" data-original="' . esc($pv['original']) . '" data-thumb="' . esc($pv['thumb']) . '"'
              . ' data-type="' . esc($it['type']) . '"' . ($it['mime'] !== '' ? ' data-mime="' . esc($it['mime']) . '"' : '')
              . ' data-label="' . esc($it['label']) . '" data-download="' . esc($it['download']) . '"'
              . ' data-endpoint="' . esc($endpoint) . '"' . ($it['manage'] !== '' ? ' data-manage="' . esc($it['manage']) . '"' : '')
              . (!empty($it['twin']) ? ' data-twin="' . esc($it['twin']) . '"' : '')     // transcoded .mp4 next to a .mov → second <source> in the viewer
              . (isset($it['series']) && $it['series'] !== '' ? ' data-series="' . esc((string)$it['series']) . '"' : '')
              . ' data-comments="' . (int)($it['comments'] ?? 0) . '"'
              . (!empty($it['redo']) ? ' data-redo="1"' : '')   // in Joust's Redo queue (redo-lib.php): "Redo" for admin, "Being reworked" for the client
              . ' aria-label="' . esc('Open ' . $it['label'] . ', ' . $index . ' of ' . $total . (!empty($it['comments']) ? ', ' . (int)$it['comments'] . ($it['comments'] === 1 ? ' comment' : ' comments') : '')) . '">';
        $nc = (int)($it['comments'] ?? 0);
        if ($it['type'] === 'video') {
            // Poster when the lib made one, else the dark tile + play glyph. Series renders are never probed from the grid
            // ('probe' => false → data-video-noprobe): no <video> element, no range request per tile — the viewer fetches
            // metadata for the ONE video it shows. Library tiles keep the (capped) probe: those files are the client's own.
            $out .= videoTile($it['src'], ['badge' => false, 'poster' => ($it['thumb'] ?? '') !== '' && $it['thumb'] !== $it['src'] ? $it['thumb'] : '',
                                           'bytes' => (int)($it['bytes'] ?? 0), 'probe' => $it['kind'] !== 'tire']);
        } else {
            // .ui-thumb is a fixed 1:1 box (width/height only reserve the ratio); the first row loads eagerly
            $out .= pvImg((string)$it['src'], 'sm', ['sizes' => pvSizes('grid'), 'eager' => $index <= 6]);
        }
        $size = $it['type'] === 'video' ? assetsHumanBytes((int)($it['bytes'] ?? 0)) : '';   // file size from the one stat the page already did
        $out .= '<span class="ui-pill ui-pill--glass ui-pill--nodot ui-thumb-badge as-badge"><i class="ui-dot ui-dot--' . esc($it['status']) . '" data-status-dot></i>'
              . ($it['type'] === 'video' ? videoDurationBadge('as-badge-video') . ($size !== '' ? '<span class="as-badge-size" data-video-size>' . esc($size) . '</span>' : '') : '') . '</span>'
              . '<span class="as-thumb-check" aria-hidden="true">' . icon('checkmark') . '</span>'
              . '<span class="as-thumb-select" aria-hidden="true">' . icon('checkmark') . '</span>'
              // Comment-count bubble (top-left; hidden at 0 so assets.js can reveal it after the first comment)
              . '<span class="ui-pill ui-pill--glass ui-pill--nodot as-thumb-comments" data-thumb-comments' . ($nc > 0 ? '' : ' hidden') . ' aria-hidden="true">'
              . icon('bubble') . '<span data-thumb-comments-count>' . $nc . '</span></span>'
              // Redo queue pill (bottom-left): never the note — the client reads "Being reworked" (hidden on a Needs changes tile: it says so already)
              . '<span class="ui-pill ui-pill--nodot as-thumb-redo" data-thumb-redo' . (!empty($it['redo']) && !(empty($it['admin']) && $it['status'] === 'denied') ? '' : ' hidden') . '>'
              . esc(function_exists('redoLabel') ? redoLabel(!empty($it['admin'])) : 'Redo') . '</span>'
              . '</button>';
        return $out;
    }
}

/**
 * The Reference card at the top of an open tire (above the series switcher, whatever series the grid shows):
 * "REFERENCE · N APPROVED", the tire name, and the tire's approved reference images as a row of sm tiles —
 * else the pending ones ("To Review"), else a compact empty state (admin: "Add reference images").
 * Tap a tile → the viewer over the strip's tiles (assets.js initRefStrip). When some reference images still
 * wait (pending, + denied for admin) a "+ M to review" link switches the grid to the Reference view.
 * $ctx: rows (reference tire_images the seat may see, sort_order order, each with 'src'), counts
 * (pending/approved/denied), admin, tire (name), reviewUrl, allUrl, addUrl (+ addAttrs: the Upload sheet's data-upload-*), endpoint,
 * manage, adminHtml.
 */
if (!function_exists('assetsRefStripHtml')) {
    function assetsRefStripHtml(array $ctx): string {
        $admin = !empty($ctx['admin']);
        $c     = $ctx['counts'];
        $nA    = (int)($c['approved'] ?? 0);
        $nP    = (int)($c['pending'] ?? 0);
        $nD    = $admin ? (int)($c['denied'] ?? 0) : 0;
        $mode  = $nA > 0 ? 'approved' : ($nP > 0 ? 'pending' : 'empty');
        $max   = 24;
        $rows  = array_values(array_filter($ctx['rows'], static function ($r) use ($mode) { return (string)$r['status'] === $mode; }));
        $shown = array_slice($rows, 0, $max);
        $label = $mode === 'approved' ? 'Reference · <span data-ref-count>' . $nA . '</span> approved'
               : ($mode === 'pending' ? 'Reference · <span class="as-refstrip-label">To Review</span>' : 'Reference');
        // Admin: every reference image approved, nothing pending or denied → "All approved ✓"
        if ($admin && $mode === 'approved' && $nP === 0 && $nD === 0) $label .= ' ' . assetsAllOkHtml('reference');
        $toReview = $nP + $nD;
        $link = '';
        if ($mode === 'approved' && $toReview > 0) {
            $link = '<a class="as-refstrip-link" href="' . esc($ctx['reviewUrl']) . '" data-ref-review>+ ' . $toReview . ' to review</a>';
        } elseif ($mode === 'approved' && count($rows) > $max) {
            $link = '<a class="as-refstrip-link" href="' . esc($ctx['allUrl']) . '" data-ref-all>See all ' . count($rows) . '</a>';
        } elseif ($mode === 'pending') {
            $link = '<a class="as-refstrip-link" href="' . esc($ctx['reviewUrl']) . '" data-ref-review>Review ' . $nP . '</a>';
        }
        $hint = $mode === 'approved' ? 'Compare each series image to ' . ($nA === 1 ? 'this photo.' : 'these photos.')
              : ($mode === 'pending' ? 'Reference images waiting for review.' : 'No reference images yet.');
        $out  = '<section class="as-reference as-reference--strip as-refstrip--' . $mode . '" data-ref-strip="' . $mode . '" aria-label="Reference images">'
              . '<div class="as-reference-body">'
              . '<p class="as-reference-label" data-ref-label>' . $label . '</p>'
              . '<h2 class="as-reference-title">' . esc($ctx['tire']) . '</h2>'
              . '<p class="as-reference-hint">' . esc($hint) . ($link !== '' ? ' ' . $link : '') . '</p>'
              . '</div>'
              . (string)($ctx['adminHtml'] ?? '');
        if ($mode === 'empty') {
            if ($admin) {
                $out .= '<div class="as-refstrip-empty" data-ref-empty><p>Add photos of the real tire so every series image can be compared to them.</p>'
                      . '<a class="ui-btn ui-btn--sm ui-btn--tinted" href="' . esc($ctx['addUrl']) . '"' . (string)($ctx['addAttrs'] ?? '') . ' data-ref-add>' . icon('plus') . '<span>Add reference images</span></a></div>';
            }
            return $out . '</section>';
        }
        $n = count($shown);
        $out .= '<div class="as-refstrip-row" role="list" data-ref-row>';
        foreach ($shown as $i => $r) {
            $src   = (string)$r['src'];
            $meta  = assetMediaMeta((string)$r['image_url']);
            $isVid = $meta['type'] === 'video';
            $pv    = $isVid ? ['thumb' => $src, 'large' => $src, 'original' => $src] : pvUrls($src);
            $tl    = trim((string)(($r['display_name'] ?? '') ?: ($r['caption'] ?? '')));
            if ($tl === '') { $tl = (string)$ctx['tire'] . ' · Reference ' . ($i + 1); }
            $stem  = safeFilenameStem(($r['display_name'] ?? '') ?: ((string)$ctx['tire'] . '-reference-' . ($i + 1)));
            $out .= '<button type="button" class="as-refstrip-tile' . ($r['status'] === 'approved' ? ' is-approved' : '') . '" role="listitem" data-ref-tile'
                  . ' data-id="' . (int)$r['id'] . '" data-kind="tire" data-status="' . esc($r['status']) . '"'
                  . ' data-src="' . esc($pv['large']) . '" data-original="' . esc($pv['original']) . '" data-thumb="' . esc($pv['thumb']) . '"'
                  . ' data-type="' . esc($meta['type']) . '"' . ($meta['mime'] !== '' ? ' data-mime="' . esc($meta['mime']) . '"' : '')
                  . ' data-label="' . esc($tl) . '" data-download="' . esc(($stem !== '' ? $stem : 'reference') . '.' . $meta['ext']) . '"'
                  . ' data-endpoint="' . esc($ctx['endpoint']) . '"' . ($ctx['manage'] !== '' ? ' data-manage="' . esc($ctx['manage']) . '"' : '')
                  . (!empty($ctx['redo'][(int)$r['id']]) ? ' data-redo="1"' : '')
                  . ' data-series="ref" aria-label="' . esc('Open reference image ' . ($i + 1) . ' of ' . $n . ': ' . $tl) . '">'
                  . ($isVid ? videoTile($src, ['badge' => false, 'probe' => false]) : pvImg($src, 'sm', ['sizes' => pvSizes('strip'), 'eager' => $i < 6]))
                  . '</button>';
        }
        return $out . '</div></section>';
    }
}

/**
 * Review state of a tire / series / the Reference set from its counts (pending, approved, denied, total):
 *   'empty' (no images) · 'denied' (Needs changes outstanding) · 'pending' (something to review) · 'allok' (every image
 *   approved, nothing left to review). The admin's tire views mark 'allok' with a green "All approved ✓".
 */
if (!function_exists('assetsReviewState')) {
    function assetsReviewState(array $c): string {
        $p = (int)($c['pending'] ?? 0); $a = (int)($c['approved'] ?? 0); $d = (int)($c['denied'] ?? 0);
        $t = max((int)($c['total'] ?? 0), $p + $a + $d);
        if ($t === 0) return 'empty';
        if ($d > 0) return 'denied';
        if ($p > 0) return 'pending';
        return 'allok';
    }
}

/** The green "All approved ✓" pill (data-allok="<scope>"); $short → just "✓" with the words for screen readers. */
if (!function_exists('assetsAllOkHtml')) {
    function assetsAllOkHtml(string $scope, bool $short = false): string {
        if ($short) {
            return '<span class="as-chip-allok ui-allok" data-allok="' . esc($scope) . '" title="All approved" aria-label="All approved">' . icon('checkmark') . '</span>';
        }
        return '<span class="ui-pill ui-pill--nodot ui-pill--allok" data-allok="' . esc($scope) . '">All approved ' . icon('checkmark') . '</span>';
    }
}

/** "12 to review · 40 approved[ · 3 needs changes]" (denied only for admin — client counts never mention it). */
if (!function_exists('assetsCountsLine')) {
    function assetsCountsLine(array $c, bool $admin, bool $withTotal = false): string {
        $p = (int)($c['pending'] ?? 0); $a = (int)($c['approved'] ?? 0); $d = (int)($c['denied'] ?? 0);
        $parts = [$p . ' to review', $a . ' approved'];
        if ($admin && $d > 0) $parts[] = $d . ' needs changes';
        if ($withTotal) { $t = (int)($c['total'] ?? ($p + $a + $d)); $parts[] = $t . ($t === 1 ? ' file' : ' files'); }
        return implode(' · ', $parts);
    }
}

/**
 * One kind's tally (Reference or Series): "1 to review · 3 approved · 2 need changes" — zero parts left out except
 * "approved"; the client reads its denied ones as its Sent back. '' when the kind has no images.
 */
if (!function_exists('assetsTallyText')) {
    function assetsTallyText(array $c, bool $admin): string {
        $p = (int)($c['pending'] ?? 0); $a = (int)($c['approved'] ?? 0); $d = (int)($c['denied'] ?? 0);
        if ($p + $a + $d === 0) return '';
        $parts = [];
        if ($p > 0) $parts[] = $p . ' to review';
        $parts[] = $a . ' approved';
        if ($d > 0) $parts[] = $d . ' ' . ($admin ? ($d === 1 ? 'needs changes' : 'need changes') : strtolower(sentBackLabel()));
        return implode(' · ', $parts);
    }
}

/** A tally line of the Tires list: "<b>Reference</b> 3 approved · 1 needs changes" (data-tally = reference | series). */
if (!function_exists('assetsTallyHtml')) {
    function assetsTallyHtml(string $kind, string $label, array $c, bool $admin, string $empty): string {
        $text = assetsTallyText($c, $admin);
        $state = function_exists('tireKindState') ? tireKindState($c) : assetsReviewState($c);
        return '<span class="as-tally as-tally--' . esc($kind) . ' as-tally--' . esc($state) . '" data-tally="' . esc($kind) . '" data-tally-state="' . esc($state) . '"'
             . ' data-tally-pending="' . (int)($c['pending'] ?? 0) . '" data-tally-approved="' . (int)($c['approved'] ?? 0) . '" data-tally-denied="' . (int)($c['denied'] ?? 0) . '">'
             . '<span class="as-tally-label">' . esc($label) . '</span> ' . esc($text !== '' ? $text : $empty) . '</span>';
    }
}

/**
 * The state pill of one kind (Reference / Series): "All approved ✓" (green), "N need changes" (red), "N to review"
 * (orange), "None yet" (gray). $prefix ('Reference · ') leads the text when the pill stands without its label.
 */
if (!function_exists('assetsKindPill')) {
    function assetsKindPill(string $kind, array $c, bool $admin, string $prefix = ''): string {
        $state = function_exists('tireKindState') ? tireKindState($c) : assetsReviewState($c);
        $p = (int)($c['pending'] ?? 0); $d = (int)($c['denied'] ?? 0);
        $attrs = ' data-kind-pill="' . esc($kind) . '" data-kind-state="' . esc($state) . '"';
        switch ($state) {
            case 'allok':
                return '<span class="ui-pill ui-pill--nodot ui-pill--allok"' . $attrs . '>' . esc($prefix) . 'All approved ' . icon('checkmark') . '</span>';
            case 'denied':
                $word = $admin ? ($d === 1 ? 'needs changes' : 'need changes') : strtolower(sentBackLabel());
                return '<span class="ui-pill ui-pill--nodot ui-pill--denied"' . $attrs . '>' . esc($prefix . $d . ' ' . $word) . '</span>';
            case 'pending':
                return '<span class="ui-pill ui-pill--nodot ui-pill--pending"' . $attrs . '>' . esc($prefix . $p . ' to review') . '</span>';
        }
        return '<span class="ui-pill ui-pill--nodot"' . $attrs . '>' . esc($prefix . 'None yet') . '</span>';
    }
}

/** Normalised media descriptor for a library or tire row — neither table has a media_type column, so video-ness is by extension (spec §6). */
if (!function_exists('assetMediaMeta')) {
    function assetMediaMeta(string $url): array {
        $ext  = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?: $url, PATHINFO_EXTENSION));
        $isV  = isVideoExt($ext);
        return ['type' => $isV ? 'video' : 'image', 'ext' => $ext ?: 'jpg', 'mime' => $isV ? videoMime($ext) : ''];
    }
}

// ---------------------------------------------------------------------
// Counts — the same pending definitions the tab-bar badge uses
// (tabbar.php: pending tire_images JOIN tires ON company + pending library_images).
// ---------------------------------------------------------------------
$libCounts  = ['pending' => 0, 'approved' => 0, 'denied' => 0];
$tireCounts = ['pending' => 0, 'approved' => 0, 'denied' => 0];
if ($libReady) {
    if ($view === 'library' && !$partial) {
        syncLibraryImages($pdo, $cid, $slug);   // register new files dropped in media/library/<slug>/ (once per page view; "Load more" skips it)
    }
    $s = $pdo->prepare("SELECT status, COUNT(*) AS n FROM library_images WHERE company_id = ?{$trLib} GROUP BY status");
    $s->execute([$cid]);
    foreach ($s->fetchAll() as $r) { if (isset($libCounts[$r['status']])) $libCounts[$r['status']] = (int)$r['n']; }
}
$s = $pdo->prepare("
    SELECT ti.status, COUNT(*) AS n
      FROM tire_images ti
      INNER JOIN tires t ON t.id = ti.tire_id
     WHERE t.company_id = ?{$trTi}
     GROUP BY ti.status
");
$s->execute([$cid]);
foreach ($s->fetchAll() as $r) { if (isset($tireCounts[$r['status']])) $tireCounts[$r['status']] = (int)$r['n']; }

// ---------------------------------------------------------------------
// Data for the current view
// ---------------------------------------------------------------------
$items       = [];      // grid tiles (normalised)
$scopeCounts = $libCounts;
$collection  = null;    // tires row when a collection is open
$reference   = null;    // pinned reference image for the open collection
$collections = [];      // list rows (collections view without item)
$seriesList  = [];      // tireSeriesForTire() rows for the open collection
$seriesActive = null;   // the series the grid shows (null = Reference)
$seriesKey   = '';      // 'ref' | '<id>' — the &series= value of the current view ('' when the feature is off)
$seriesSummary = [];    // collections list: tire id → ['series' => n, 'pending' => n]
$kindTallies = [];      // collections list: tireKindTallies() — tire id → ['reference' => {…}, 'series' => {…}]
$listTallies = [];      // …of the tires the list shows (the client's list skips tires it cannot see)
$kindTotals  = [];      // tireKindTotals($listTallies): the client's Reference / Series totals
$refStateCounts = [];   // focus=ref: tires per reference state (denied | pending | allok | empty)
$refStripRows = [];     // open collection: its reference images (series_id NULL) for the Reference strip
$refCounts   = ['pending' => 0, 'approved' => 0, 'denied' => 0, 'total' => 0];
$gridTotal   = 0;       // rows in the current filter/series (paging)
$typeKey     = '';      // '' | photos | videos | all — the &type= of the current view (only set when it matters, see below)
$typeEff     = 'all';   // the type the grid query applies (photos | videos | all)
$typeCounts  = null;    // tireSeriesTypeCounts() of the open series: {photos: {…}, videos: {…}}
$videoCounts = [];      // tireSeriesVideoCounts(): {reference: {…}, series: {id: {…}}} — switcher glyphs + "has videos?"
$showType    = false;   // render the Photos · Videos control (the open series holds at least one video the seat may see)

if ($view === 'collections' && $seriesOn) {
    // Register files dropped by FTP into media/tires/<tire>/<series>/: the throttled hook (folder mtimes + 60 s,
    // tire-series-lib.php) on every collections view; &rescan=1 (admin, the Studio "Rescan folders" button) forces a scan.
    try {
        // Rows only — previews are never built inside this render (tiles load them lazily, capped; preview-lib.php).
        if ($isAdmin && isset($_GET['rescan'])) { syncTireSeries($pdo, $client, $itemId > 0 ? $itemId : null, ['thumbs' => false]); }
        elseif (function_exists('tireSeriesSyncThrottled')) { tireSeriesSyncThrottled($pdo, $client); }
        else { syncTireSeries($pdo, $client, null, ['thumbs' => false]); }
    } catch (Throwable $e) { error_log('tire series sync failed: ' . $e->getMessage()); }
}

if ($view === 'library') {
    if ($libReady && !$sentBackMode) {
        $sql = "SELECT id, filename, status, created_at, updated_at
                  FROM library_images
                 WHERE company_id = ?{$clientOnly}{$trLib} AND status = ?
                 ORDER BY filename ASC";
        $s = $pdo->prepare($sql);
        $s->execute([$cid, $filter]);
        $onDisk = array_flip(scanLibraryDir(libraryDir($slug)));   // a row whose file vanished from the folder is not shown
        // Paging (ASSETS_PAGE per page, "Load more" = &partial=1&offset=N like a series): the rows are cheap, the
        // tiles are not — filter to the files on disk first so the total and every page agree, then slice.
        $libRows   = array_values(array_filter($s->fetchAll(), static function ($r) use ($onDisk) { return isset($onDisk[$r['filename']]); }));
        $gridTotal = count($libRows);
        $libLimit  = ASSETS_PAGE;
        if (!$partial && $offset === 0 && $deepOpen && $deepOpen['kind'] === 'library') {   // a deep link past page 1: render the pages up to it
            foreach ($libRows as $i => $r) { if ((int)$r['id'] === $deepOpen['id']) { $libLimit = max(ASSETS_PAGE, (int)ceil(($i + 1) / ASSETS_PAGE) * ASSETS_PAGE); break; } }
        }
        foreach (array_slice($libRows, $offset, $libLimit) as $r) {
            $url  = libraryFileUrl($slug, $r['filename']);
            $meta = assetMediaMeta($r['filename']);
            $items[] = [
                'id'       => (int)$r['id'],
                'kind'     => 'library',
                'status'   => (string)$r['status'],
                'src'      => $url,
                'type'     => $meta['type'],
                'mime'     => $meta['mime'],
                'label'    => 'Library image',               // never the raw filename in the UI
                'download' => (string)$r['filename'],
                'manage'   => '',
                'twin'     => $meta['type'] === 'video' ? videoTwinUrl($url, libraryDir($slug) . '/' . $r['filename']) : '',
            ];
        }
    }
} else {
    if ($itemId > 0) {
        $s = $pdo->prepare("SELECT id, name FROM tires WHERE id = ? AND company_id = ?");
        $s->execute([$itemId, $cid]);
        $collection = $s->fetch() ?: null;
        if (!$collection) {
            $itemId = 0;
            $notice = $notice ?: 'That tire is no longer available.';
        }
    }

    if ($sentBackMode) {
        // the client's Sent back list (below) — no grid, no Reference card, no series switcher; the To Review /
        // Approved chips count the whole tire (the list spans its series and reference images)
        if ($collection) {
            $scopeCounts = ['pending' => 0, 'approved' => 0, 'denied' => 0];
            $s = $pdo->prepare("SELECT status, COUNT(*) AS n FROM tire_images WHERE tire_id = ?{$trTire} GROUP BY status");
            $s->execute([$itemId]);
            foreach ($s->fetchAll() as $r) { if (isset($scopeCounts[$r['status']])) $scopeCounts[$r['status']] = (int)$r['n']; }
        }
    } elseif ($collection) {
        $scopeCounts = ['pending' => 0, 'approved' => 0, 'denied' => 0];
        $s = $pdo->prepare("SELECT status, COUNT(*) AS n FROM tire_images WHERE tire_id = ?{$trTire} GROUP BY status");
        $s->execute([$itemId]);
        foreach ($s->fetchAll() as $r) { if (isset($scopeCounts[$r['status']])) $scopeCounts[$r['status']] = (int)$r['n']; }

        // Reference = the first approved reference image by sort_order, else the lowest sort_order one (see the
        // ASSUMPTION at the top). Clients never see a denied one.
        // With series on, the reference is always one of the tire's own (series-less) images.
        $refOnly = $seriesOn ? ' AND series_id IS NULL' : '';
        $s = $pdo->prepare("SELECT id, image_url, status FROM tire_images WHERE tire_id = ?{$clientOnly}{$trTire}{$refOnly} ORDER BY sort_order ASC, id ASC");
        $s->execute([$itemId]);
        $reference = null;
        foreach ($s->fetchAll() as $r) {   // approved first (in sort order), else the lowest sort_order one
            if ($reference === null) $reference = $r;
            if ((string)$r['status'] === 'approved') { $reference = $r; break; }
        }

        if ($seriesOn) {
            // ---- Series switcher: which series does the grid show? --------------------------------
            $seriesList = tireSeriesForTire($pdo, $itemId);   // [{id,name,slug,folder,sort_order,counts:{pending,approved,denied,total}}]
            if (is_int($seriesReq)) {
                foreach ($seriesList as $sr) { if ((int)$sr['id'] === $seriesReq) { $seriesActive = $sr; break; } }
                if (!$seriesActive) { $seriesReq = null; $notice = $notice ?: 'That series is no longer available.'; }
            }
            if ($seriesReq === null) {   // default: the first series that still has something to review, else Reference
                foreach ($seriesList as $sr) { if ((int)($sr['counts']['pending'] ?? 0) > 0) { $seriesActive = $sr; break; } }
            }
            $seriesKey = $seriesActive ? (string)(int)$seriesActive['id'] : 'ref';
            // Reference counts (rows without a series) from the lib's one GROUP BY (tireSeriesCounts()['reference']).
            $tc = tireSeriesCounts($pdo, $itemId);
            foreach ($refCounts as $k => $v) { $refCounts[$k] = (int)($tc['reference'][$k] ?? 0); }
            // The Reference strip (always on top, whatever series the grid shows): the reference images the seat may see.
            $s = $pdo->prepare("SELECT ti.id, ti.image_url, ti.caption, ti.status, ti.sort_order{$nameSel}
                                  FROM tire_images ti
                                 WHERE ti.tire_id = ? AND ti.series_id IS NULL{$clientOnlyTi}{$trTi}
                                 ORDER BY ti.sort_order ASC, ti.id ASC");
            $s->execute([$itemId]);
            foreach ($s->fetchAll() as $r) { $r['src'] = assetsRootUrl((string)tireImageSrc($r)); $refStripRows[] = $r; }
            $scopeCounts = $seriesActive
                ? ['pending' => (int)($seriesActive['counts']['pending'] ?? 0), 'approved' => (int)($seriesActive['counts']['approved'] ?? 0), 'denied' => (int)($seriesActive['counts']['denied'] ?? 0)]
                : ['pending' => $refCounts['pending'], 'approved' => $refCounts['approved'], 'denied' => $refCounts['denied']];

            // ---- Media type: Photos · Videos ------------------------------------------------------
            // One grouped query for the whole tire (video counts per series → switcher glyphs) and one for the open
            // set (both types per status → the control's counts and the grid total). A series with at least one video
            // the seat may see gets the control and defaults to Photos; otherwise the grid is the plain (all) list.
            $videoCounts = tireSeriesVideoCounts($pdo, $itemId);
            $typeCounts  = tireSeriesTypeCounts($pdo, $itemId, $seriesActive ? (int)$seriesActive['id'] : null);
            $seenVideos  = (int)$typeCounts['videos']['total'] - ($isAdmin ? 0 : (int)$typeCounts['videos']['denied']);
            $showType    = $seriesActive !== null && $seenVideos > 0;
            $typeEff     = $typeReq ?? ($showType ? 'photos' : 'all');
            $typeKey     = $showType ? $typeEff : ($typeReq !== null ? $typeReq : '');
            if ($typeEff !== 'all') {   // the filter chips + paging count the type the grid shows
                $scopeCounts = ['pending' => (int)$typeCounts[$typeEff]['pending'], 'approved' => (int)$typeCounts[$typeEff]['approved'], 'denied' => (int)$typeCounts[$typeEff]['denied']];
            }
            $gridTotal = (int)$scopeCounts[$filter];

            $rows = tireImagesForSeries($pdo, $itemId, $seriesActive ? (int)$seriesActive['id'] : null,
                                        ['status' => $filter, 'client' => !$isAdmin, 'company_id' => $cid, 'limit' => ASSETS_PAGE, 'offset' => $offset]
                                        + ($typeEff !== 'all' ? ['type' => $typeEff] : []));
        } else {
            $gridTotal = (int)$scopeCounts[$filter];
            $sql = "SELECT ti.id, ti.tire_id, ti.image_url, ti.caption, ti.status, ti.sort_order{$nameSel}, t.name AS tire_name
                      FROM tire_images ti
                      INNER JOIN tires t ON t.id = ti.tire_id
                     WHERE t.company_id = ? AND ti.tire_id = ?{$clientOnlyTi}{$trTi} AND ti.status = ?
                     ORDER BY ti.sort_order ASC, ti.id ASC
                     LIMIT " . (int)ASSETS_PAGE . " OFFSET " . (int)$offset;
            $s = $pdo->prepare($sql);
            $s->execute([$cid, $itemId, $filter]);
            $rows = $s->fetchAll();
        }
        $n = $offset;
        foreach ($rows as $r) {
            $n++;
            if ($seriesOn) {
                $src   = assetsRootUrl((string)tireImageSrc($r));
                $thumb = assetsRootUrl((string)tireImageThumb($r));
                $meta  = assetMediaMeta((string)($r['image_url'] ?? $src));
                $path  = $meta['type'] === 'video' && function_exists('tireImagePath') ? tireImagePath($r) : null;
                $twin  = $meta['type'] === 'video' ? videoTwinUrl($src, $path) : '';
                $bytes = $path !== null && is_file($path) ? (int)@filesize($path) : 0;   // one stat per video tile: lets the grid skip poster probes on multi-GB renders
            } else {
                $src   = basePath() . '/' . ltrim((string)$r['image_url'], '/');
                $thumb = $src;
                $meta  = assetMediaMeta((string)$r['image_url']);
                $twin  = $meta['type'] === 'video' ? videoTwinUrl($src) : '';
                $bytes = 0;
            }
            $label = trim((string)(($r['display_name'] ?? '') ?: (($r['caption'] ?? '') ?: '')));
            if ($label === '') { $label = (string)$collection['name'] . ($seriesActive ? ' · ' . $seriesActive['name'] : '') . ' · ' . $n; }
            $stem  = safeFilenameStem(($r['display_name'] ?? '') ?: ($collection['name'] . '-' . $n));
            $items[] = [
                'id'       => (int)$r['id'],
                'kind'     => 'tire',
                'status'   => (string)$r['status'],
                'src'      => $src,
                'thumb'    => $thumb,
                'type'     => $meta['type'],
                'mime'     => $meta['mime'],
                'label'    => $label,
                'download' => ($stem !== '' ? $stem : 'image') . '.' . $meta['ext'],
                'manage'   => $isAdmin ? clientUrl('add-feature.php', ['module' => 'tires', 'edit_item' => $itemId]) : '',
                'twin'     => $twin,
                'series'   => $seriesKey,
                'bytes'    => $bytes,
            ];
        }
    } else {
        $scopeCounts = $tireCounts;
        $s = $pdo->prepare("
            SELECT t.id, t.name,
                   SUM(CASE WHEN ti.status = 'pending'  THEN 1 ELSE 0 END) AS pending_count,
                   SUM(CASE WHEN ti.status = 'approved' THEN 1 ELSE 0 END) AS approved_count,
                   SUM(CASE WHEN ti.status = 'denied'   THEN 1 ELSE 0 END) AS denied_count,
                   COUNT(ti.id) AS total_count
              FROM tires t
              LEFT JOIN tire_images ti ON ti.tire_id = t.id{$trTi}
             WHERE t.company_id = ?
             GROUP BY t.id, t.name
             ORDER BY t.name ASC
        ");
        $s->execute([$cid]);
        $collections = $s->fetchAll();
        // Clients never see denied items, so a collection with nothing else in it would only open onto the
        // empty state — skip it. The admin list keeps every collection (with its needs-changes count).
        if (!$isAdmin) {
            $collections = array_values(array_filter($collections, static function ($c) {
                return ((int)$c['total_count'] - (int)$c['denied_count']) > 0;
            }));
        }

        // 56px thumbnail = the primary reference image: the first APPROVED reference still by sort_order, else the
        // first one at all (never a denied one for clients, never a video). $refCountOf = reference images the seat sees.
        $thumbs = [];
        $refCountOf = [];
        $refRowsOf = [];        // focus=ref: each tire's reference images (the seat's), for the mini strip
        if ($collections) {
            $ids = array_map('intval', array_column($collections, 'id'));
            $ph  = implode(',', array_fill(0, count($ids), '?'));
            $refOnly = $seriesOn ? ' AND series_id IS NULL' : '';
            $s = $pdo->prepare("SELECT id, tire_id, image_url, status FROM tire_images WHERE tire_id IN ($ph){$clientOnly}{$trTire}{$refOnly} ORDER BY tire_id, sort_order ASC, id ASC");
            $s->execute($ids);
            $thumbApproved = [];
            foreach ($s->fetchAll() as $r) {
                $tid = (int)$r['tire_id'];
                $refCountOf[$tid] = ($refCountOf[$tid] ?? 0) + 1;
                if ($focus === 'ref') $refRowsOf[$tid][] = $r;
                if (!empty($thumbApproved[$tid]) || assetMediaMeta((string)$r['image_url'])['type'] === 'video') continue;
                $isA = (string)$r['status'] === 'approved';
                if (isset($thumbs[$tid]) && !$isA) continue;   // keep the first one until an approved one turns up
                $thumbs[$tid] = $seriesOn ? assetsRootUrl((string)tireImageSrc($r)) : basePath() . '/' . ltrim((string)$r['image_url'], '/');   // a reference promoted from a series lives under /media/tires/
                $thumbApproved[$tid] = $isA;
            }
            // Series summary per tire ("3 series · 24 to review") — one lib call per collection (a handful of tires).
            if ($seriesOn) {
                foreach ($ids as $tid) {
                    $list = tireSeriesForTire($pdo, $tid);
                    $sum  = ['series' => count($list), 'pending' => 0, 'drive' => false];
                    foreach ($list as $sr) { $sum['pending'] += (int)($sr['counts']['pending'] ?? 0); if (!empty($sr['drive_url'])) $sum['drive'] = true; }
                    $seriesSummary[$tid] = $sum;
                }
            }
        }
        // Reference vs Series, per tire and for the whole client (tire-series-lib.php tireKindTallies(): ONE query).
        // The client's Reference focus counts what it may act on like its list does (its denied ones = its Sent back).
        $kindTallies = function_exists('tireKindTallies') ? tireKindTallies($pdo, $cid) : [];
        $listTallies = array_intersect_key($kindTallies, array_flip(array_map('intval', array_column($collections, 'id'))));
        $kindTotals  = function_exists('tireKindTotals') ? tireKindTotals($listTallies) : [];
        $refStateCounts = ['denied' => 0, 'pending' => 0, 'allok' => 0, 'empty' => 0];
        foreach ($listTallies as $t) { $refStateCounts[tireKindState($t['reference'])]++; }
        if ($focus === 'ref' && $refState !== '') {
            $collections = array_values(array_filter($collections, static function ($c) use ($listTallies, $refState) {
                return tireKindState($listTallies[(int)$c['id']]['reference'] ?? []) === $refState;
            }));
        }
    }
}

// The client's Sent back (sentback-lib.php): its list (filter=denied) and the chip counts — Library = the Library's,
// the Tires list = every tire's, an open tire = that tire's (all series + reference images).
$sbItems = [];
$sbChip  = 0;
if (!$isAdmin) {
    if ($sentBackMode) {
        $sbItems = sentBackItems($pdo, $client, ['kinds' => [$view === 'library' ? 'library_image' : 'tire_image']] + ($view === 'collections' && $collection ? ['tire_id' => $itemId] : []));
        $sbChip  = count($sbItems);
    } elseif ($view === 'collections' && $collection) {
        $s = $pdo->prepare("SELECT COUNT(*) FROM tire_images WHERE tire_id = ? AND status = 'denied'{$trTire}");
        $s->execute([$itemId]);
        $sbChip = (int)$s->fetchColumn();
    } else {
        $sbAll  = sentBackCounts($pdo, $client);
        $sbChip = $view === 'library' ? $sbAll['library_image'] : $sbAll['tire_image'];
    }
    $scopeCounts['denied'] = $sbChip;
}

// Comment-count bubbles: ONE grouped query for the page of tiles (a grid holds a single kind).
if ($items && $hasLog) {
    $ids = array_map(static function ($it) { return (int)$it['id']; }, $items);
    $nc  = commentCounts($pdo, $items[0]['kind'] === 'tire' ? 'tire_image' : 'library_image', $ids);
    foreach ($items as &$it) { $it['comments'] = (int)($nc[(int)$it['id']] ?? 0); }
    unset($it);
}

// Redo queue flags (redo-lib.php, migrate.php 52): one query for the page of tiles + the Reference strip.
$redoOn = function_exists('redoReady') && redoReady($pdo);
if ($items && $redoOn) {
    $rf = redoFlags($pdo, $items[0]['kind'], array_map(static function ($it) { return (int)$it['id']; }, $items));
    foreach ($items as &$it) { $it['redo'] = isset($rf[(int)$it['id']]); $it['admin'] = $isAdmin; }
    unset($it);
}
$refRedo = ($redoOn && $refStripRows) ? redoFlags($pdo, 'tire', array_map(static function ($r) { return (int)$r['id']; }, $refStripRows)) : [];
$redoClientCount = ($redoOn && $isAdmin) ? redoCount($pdo, $cid) : 0;
// "Move to tire…" (library-move.php): the admin's Library, when the client has tires and series exist
$canMove = $isAdmin && $view === 'library' && $seriesOn && $hasTiresTab;
// "Move to Trash…" (trash.php): the admin's viewer ⋯ and select bar
$trashOn = $isAdmin && trashReady($pdo, 'tire_image') && trashReady($pdo, 'library_image');

$isGrid       = ($view === 'library') || ($view === 'collections' && $collection);
$pendingTotal = $libCounts['pending'] + $tireCounts['pending'];   // = the Assets + Tires tab badges (split by partials/tabbar.php)
$hasMore      = $isGrid && ($offset + count($items)) < $gridTotal;

// ---------------------------------------------------------------------
// &partial=1 — the "Load more" fetch: tile markup only, nothing else.
// ---------------------------------------------------------------------
if ($partial) {   // (the Sent back list has no pages: $items is empty there)
    header('Content-Type: text/html; charset=utf-8');
    header('X-Assets-Total: ' . (int)$gridTotal);
    header('X-Assets-Next: ' . ($hasMore ? (string)($offset + count($items)) : ''));
    foreach ($items as $i => $it) { echo assetsTileHtml($it, $offset + $i + 1, max($gridTotal, $offset + count($items))), "\n"; }
    exit;
}

// Admin: the open-comment counts behind the "Export N open" buttons (comment-export-lib.php — the export's own rule,
// ONE collect for the whole client, grouped per tire / series / Reference / Library; never a query per row).
$cexpN = $isAdmin && !$sentBackMode ? cexpPageCounts($pdo, $client) : [];

// ---------------------------------------------------------------------
// Chrome
// ---------------------------------------------------------------------
// Same frame as every top-level page (the default 720px column — no wide variant): Assets = the Library,
// Tires = the tire list (its own large title), a tire = a pushed detail screen with a back button.
$pageTitle  = $view === 'collections' ? $collectionsLabel : 'Assets';
$htmlTitle  = $pageTitle . ' — ' . $client['name'];
$activeTab  = $view === 'collections' ? 'tires' : 'assets';   // Tires tab (only reachable when the company has one — see the redirect above)
$bodyClass  = 'as-body as-body--' . ($view === 'collections' ? 'tires' : 'library');
$headExtra  = '<link rel="stylesheet" href="' . esc(staticUrl('css/assets.css')) . '">';
if ($collection) {
    $pageTitle   = (string)$collection['name'];
    $htmlTitle   = $collection['name'] . ' — ' . $collectionsLabel . ' — ' . $client['name'];
    $navSubtitle = $collectionsLabel;
    $navBack     = ['href' => clientUrl('assets.php', ['view' => 'collections']), 'label' => $collectionsLabel];
}
// Admin "New tire" (add-feature.php — needs the tires module switched on) on the Tires list; also in "+ New".
$newTireUrl  = ($isAdmin && $view === 'collections' && !$collection && companyTiresModuleOn($client, $pdo))
    ? clientUrl('add-feature.php', ['module' => 'tires']) : '';
$navTrailing = '';
if ($newTireUrl !== '') {   // a page button under the large title (the nav row keeps room for the title at 320px)
    $navLinks = [['label' => 'New tire', 'href' => $newTireUrl, 'tinted' => true, 'attrs' => ['data-new-tire' => '1']]];
}
// Admin "Upload" on the Library: the page's primary action, in the header like "New tire" / "New prompt"
// (the Upload sheet with the Library preselected — upload-sheet.js; the no-JS href opens it on load).
if ($isAdmin && $view === 'library') {
    $navLinks = [['label' => 'Upload', 'href' => uploadSheetUrl('assets.php', ['dest' => 'library'], ['view' => 'library']), 'tinted' => true,
                  'class' => 'as-library-upload',
                  'attrs' => ['data-upload-open' => '', 'data-upload-dest' => 'library', 'data-library-upload' => '']]];
}
if ($isGrid && $items) {
    $navTrailing .= '<button type="button" class="ui-btn ui-btn--sm ui-btn--gray" data-assets-select aria-pressed="false">Select</button>';
}
if ($collection) {
    // Pushed detail screen: back button + inline-sized title; the avatar would crowd the tire name on a phone.
    $bodyClass .= ' as-body--collection';
} else {
    $navTrailing .= clientAvatar($client);
}

include __DIR__ . '/partials/layout-top.php';
?>

<?php
// Admin: the "Redo" chip — Joust's own queue (redo.php), next to the status filters (and alone on the Tires list).
$redoChip = ($isAdmin && $redoOn)
    ? '<a class="as-chip as-chip--redo" href="' . esc(portalUrl('redo', ['client' => $slug])) . '" data-redo-chip title="Images to make again for ' . esc($client['name']) . ' — export them as one pack">'
      . 'Redo<span class="as-chip-count as-chip-count--redo" data-redo-chip-count>' . (int)$redoClientCount . '</span></a>'
    : '';
// Admin: "Trash N" (trash.php) — only when this client's Trash holds something
$trashN = $isAdmin && trashReady($pdo) ? trashCount($pdo, $cid) : 0;
if ($trashN > 0) {
    $redoChip .= '<a class="as-chip as-chip--trash" href="' . esc(portalUrl('trash', ['client' => $slug])) . '" data-trash-link title="Items kept out of every list and notification — restore or delete">'
               . icon('trash') . '<span>Trash</span><span class="as-chip-count" data-trash-link-count>' . $trashN . '</span></a>';
}
// Admin: the toolbar's ⋯ menu — "Export open comments…" (comment-export.js; this client's image comments)
$asMore = $isAdmin
    ? '<div class="asg-more as-tools-more" data-assets-tools>'
      . '<button type="button" class="ui-btn ui-btn--sm ui-btn--gray ui-btn--icon asg-more-btn" data-asg-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-label="More actions">' . icon('ellipsis') . '</button>'
      . '<div class="asg-menu" role="menu" data-asg-menu hidden>' . commentExportButton(['menuitem' => true, 'attrs' => ['data-assets-cexp' => '']]) . '</div></div>'
    : '';
?>
<?php if ($isGrid): // the status filter chips (the admin's Library Upload sits in the header — $navLinks above) ?>
<div class="as-controls">
    <nav class="as-filters" aria-label="Filter">
      <?php foreach ($filters as $f): ?>
        <a class="as-chip<?= $f === $filter ? ' is-active' : '' ?>" href="<?= esc(assetsUrl(['filter' => $f])) ?>"<?= $f === $filter ? ' aria-current="page"' : '' ?>>
          <?= esc($filterLabels[$f]) ?><span class="as-chip-count" data-count="<?= esc($f) ?>"><?= (int)$scopeCounts[$f] ?></span>
        </a>
      <?php endforeach; ?>
      <?= $redoChip ?>
    </nav>
    <?= $view === 'library' ? commentExportPackButton(['count' => cexpCountOf($cexpN, 'library:' . $cid), 'area' => 'library', 'class' => 'as-cexp',
                                                       'aria' => 'Export ' . cexpCountOf($cexpN, 'library:' . $cid) . ' open comments on the Library', 'attrs' => ['data-library-cexp' => '']]) : '' ?>
    <?= $asMore ?>
</div>
<?php elseif (($redoChip !== '' || $asMore !== '') && $view === 'collections'): // the Tires list: All · Reference images (the focus), the Redo chip (+ the ⋯ menu) ?>
<div class="as-controls"><nav class="as-filters" aria-label="Queues">
  <a class="as-chip<?= $focus === '' ? ' is-active' : '' ?>" href="<?= esc(clientUrl('assets.php', ['view' => 'collections'])) ?>"<?= $focus === '' ? ' aria-current="page"' : '' ?> data-focus-chip="all"><?= esc('All ' . strtolower($collectionsLabel)) ?></a>
  <a class="as-chip<?= $focus === 'ref' ? ' is-active' : '' ?>" href="<?= esc(clientUrl('assets.php', ['view' => 'collections', 'focus' => 'ref'])) ?>"<?= $focus === 'ref' ? ' aria-current="page"' : '' ?> data-focus-chip="ref" title="Every tire's reference (product) images only, counted apart from the series">Reference images<?= !empty($kindTotals['reference']['denied']) ? '<span class="as-chip-count as-chip-count--denied" data-focus-ref-denied>' . (int)$kindTotals['reference']['denied'] . '</span>' : '' ?></a>
  <?= $redoChip ?></nav><?= $asMore ?></div>
<?php elseif (!$isAdmin && $view === 'collections'): // the client's Tires list: every tire · Reference images · its Sent back (all tires) ?>
<div class="as-controls">
  <nav class="as-filters" aria-label="<?= esc($collectionsLabel) ?>" data-sentback-chips>
    <a class="as-chip<?= !$sentBackMode && $focus === '' ? ' is-active' : '' ?>" href="<?= esc(clientUrl('assets.php', ['view' => 'collections'])) ?>"<?= !$sentBackMode && $focus === '' ? ' aria-current="page"' : '' ?> data-focus-chip="all"><?= esc('All ' . strtolower($collectionsLabel)) ?></a>
    <a class="as-chip<?= !$sentBackMode && $focus === 'ref' ? ' is-active' : '' ?>" href="<?= esc(clientUrl('assets.php', ['view' => 'collections', 'focus' => 'ref'])) ?>"<?= !$sentBackMode && $focus === 'ref' ? ' aria-current="page"' : '' ?> data-focus-chip="ref">Reference images</a>
    <a class="as-chip<?= $sentBackMode ? ' is-active' : '' ?>" href="<?= esc(clientUrl('assets.php', ['view' => 'collections', 'filter' => 'denied'])) ?>"<?= $sentBackMode ? ' aria-current="page"' : '' ?> data-sentback-chip>
      <?= esc(sentBackLabel()) ?><span class="as-chip-count" data-count="denied"><?= (int)$sbChip ?></span>
    </a>
  </nav>
</div>
<?php endif; ?>

<?php if ($sentBackMode): // ---- the client's Sent back list (sentback-lib.php): rows the viewer opens ---- ?>
  <?php if (!$sbItems): ?>
    <div class="ui-empty as-empty" data-assets-empty>
      <p class="as-empty-title">Nothing sent back</p>
      <p>Images you mark Needs changes wait here while Joust reworks them.</p>
    </div>
  <?php else: ?>
    <section class="ui-list-group sb-group" aria-label="<?= esc(sentBackLabel()) ?>">
      <h2 class="ui-list-header"><span data-count="denied"><?= count($sbItems) ?></span> <?= esc(strtolower(sentBackLabel())) ?><?= $collection ? ' · ' . esc($collection['name']) : '' ?></h2>
      <div class="ui-list sb-list" id="assetsGrid" role="list" data-filter="denied" data-scope="<?= $view === 'library' ? 'library' : 'tire' ?>" data-sentback-list
           data-offset="0" data-total="<?= count($sbItems) ?>">
        <?php if (function_exists('trackingUnreadPreload')) trackingUnreadPreload($pdo, $view === 'library' ? 'library_image' : 'tire_image', array_column($sbItems, 'id')); ?>
        <?php foreach ($sbItems as $i => $it): ?>
          <?= sentBackImageRowHtml($it, $i + 1, count($sbItems)) ?>
        <?php endforeach; ?>
      </div>
      <p class="ui-list-footer">Newest first. Joust is reworking these — they come back to To Review when ready. Open one to approve it instead or add a comment.</p>
    </section>
  <?php endif; ?>

<?php elseif ($view === 'collections' && !$collection): ?>

  <?php if ($focus === 'ref'): // ---- Reference focus: the overview of every tire's reference (product) images ----
    $rt = $kindTotals['reference'] ?? ['pending' => 0, 'approved' => 0, 'denied' => 0, 'total' => 0];
    $nTires = array_sum($refStateCounts);
    $stateChips = [
        ''        => ['All', $nTires],
        'denied'  => [$isAdmin ? 'Needs changes' : sentBackLabel(), (int)($refStateCounts['denied'] ?? 0)],
        'pending' => ['To Review', (int)($refStateCounts['pending'] ?? 0)],
        'allok'   => ['All approved', (int)($refStateCounts['allok'] ?? 0)],
        'empty'   => ['None yet', (int)($refStateCounts['empty'] ?? 0)],
    ];
    $nRefOpen = cexpCountOf($cexpN, 'refs:' . $cid);
  ?>
    <section class="as-refsum" aria-labelledby="asRefSumTitle" data-ref-overview
             data-ref-pending="<?= (int)$rt['pending'] ?>" data-ref-approved="<?= (int)$rt['approved'] ?>" data-ref-denied="<?= (int)$rt['denied'] ?>">
      <div class="as-refsum-head">
        <div class="as-refsum-body">
          <p class="as-reference-label">Reference images · <?= $nTires ?> <?= esc(strtolower($collectionsLabel)) ?></p>
          <h2 class="as-refsum-title" id="asRefSumTitle"><?= esc(assetsTallyText($rt, $isAdmin) ?: 'No reference images yet') ?></h2>
          <p class="as-reference-hint">The product photos of each <?= esc(strtolower(rtrim($collectionsLabel, 's'))) ?> — counted apart from the series renders.</p>
        </div>
        <?= commentExportPackButton(['count' => $nRefOpen, 'area' => 'reference', 'label' => 'Export ({n})', 'class' => 'as-refsum-cexp',
                                     'aria' => 'Export ' . $nRefOpen . ' open comments on the reference images of every ' . strtolower(rtrim($collectionsLabel, 's')), 'attrs' => ['data-refs-cexp' => '']]) ?>
      </div>
      <nav class="as-filters as-refsum-states" aria-label="Reference state" data-ref-states>
        <?php foreach ($stateChips as $k => [$lbl, $n]): $on = $refState === $k; ?>
          <a class="as-chip<?= $on ? ' is-active' : '' ?>" href="<?= esc(clientUrl('assets.php', ['view' => 'collections', 'focus' => 'ref', 'refstate' => $k !== '' ? $k : null])) ?>"<?= $on ? ' aria-current="page"' : '' ?> data-ref-state-chip="<?= esc($k !== '' ? $k : 'all') ?>">
            <?= esc($lbl) ?><span class="as-chip-count"><?= (int)$n ?></span>
          </a>
        <?php endforeach; ?>
      </nav>
    </section>
  <?php endif; ?>

  <?php if (!$collections): ?>
    <div class="ui-empty as-empty" data-tires-empty>
      <?php if ($focus === 'ref' && $refState !== ''): ?>
        <p>No <?= esc(strtolower($collectionsLabel)) ?> in this state.</p>
      <?php else: ?>
        <p>No <?= esc(strtolower($collectionsLabel)) ?> yet.</p>
        <?php if ($newTireUrl !== ''): ?>
          <a class="ui-btn ui-btn--tinted" href="<?= esc($newTireUrl) ?>"><?= icon('plus') ?><span>New tire</span></a>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <?= insetListOpen('', ['class' => 'as-collections' . ($focus === 'ref' ? ' as-collections--ref' : ''), 'listClass' => 'as-collection-list']) ?>
    <?php foreach ($collections as $c):
        $tid = (int)$c['id'];
        $p = (int)$c['pending_count']; $a = (int)$c['approved_count']; $d = (int)$c['denied_count'];
        $kt  = $listTallies[$tid] ?? ['reference' => ['pending' => 0, 'approved' => 0, 'denied' => 0, 'total' => 0], 'series' => ['pending' => 0, 'approved' => 0, 'denied' => 0, 'total' => 0]];
        $rc  = $kt['reference']; $sc = $kt['series'];
        $nSeries = (int)($seriesSummary[$tid]['series'] ?? 0);
        $thumb = isset($thumbs[$tid])
            ? pvImg($thumbs[$tid], 'sm', ['sizes' => pvSizes('row')])
            : icon('photo');
        // A small Drive glyph before the badge when at least one series of the tire has a Google Drive link.
        $driveGlyph = !empty($seriesSummary[$tid]['drive'])
            ? '<span class="as-collection-drive" data-collection-drive title="Also in Google Drive" aria-label="Also in Google Drive">' . icon('drive') . '</span>'
            : '';
        if ($focus === 'ref') {
            // Reference focus: the reference tally, the reference images themselves (≤ 8, a status dot each), the
            // reference state; the row opens the tire's Reference view.
            $subtitle = assetsTallyHtml('reference', 'Reference', $rc, $isAdmin, 'No reference images yet');
            $mini = array_slice($refRowsOf[$tid] ?? [], 0, 8);
            if ($mini) {
                $subtitle .= '<span class="as-refmini" data-ref-mini aria-hidden="true">';
                foreach ($mini as $r) {
                    $src = $seriesOn ? assetsRootUrl((string)tireImageSrc($r)) : basePath() . '/' . ltrim((string)$r['image_url'], '/');
                    $isVid = assetMediaMeta((string)$r['image_url'])['type'] === 'video';
                    $subtitle .= '<span class="as-refmini-tile as-refmini-tile--' . esc((string)$r['status']) . '" data-ref-mini-tile="' . (int)$r['id'] . '" data-status="' . esc((string)$r['status']) . '">'
                               . ($isVid ? icon('play') : pvImg($src, 'sm', ['sizes' => '28px']))
                               . '<i class="ui-dot ui-dot--' . esc((string)$r['status']) . '"></i></span>';
                }
                $subtitle .= '</span>';
            }
            $stateHtml = assetsKindPill('reference', $rc, $isAdmin);
            $rp = (int)$rc['pending'];
            $nOpen = cexpCountOf($cexpN, 'ref:' . $tid);
            $cexpBtn = commentExportPackButton(['count' => $nOpen, 'tire' => $tid, 'series' => 'ref', 'class' => 'as-collection-cexp',
                                                'aria' => 'Export ' . $nOpen . ' open comments on the reference images of ' . $c['name'], 'attrs' => ['data-tire-cexp' => $tid]]);
            $rowHtml = insetRow([
                'href'        => clientUrl('assets.php', ['view' => 'collections', 'item' => $tid, 'series' => $seriesOn ? 'ref' : null, 'filter' => $rc['pending'] > 0 ? null : ($rc['denied'] > 0 && $isAdmin ? 'denied' : 'approved')]),
                'leading'     => $thumb,
                'title'       => (string)$c['name'],
                'subtitle'    => $subtitle,
                'rawSubtitle' => true,
                'trailing'    => $stateHtml . ($rp > 0 ? '<span class="ui-badge" title="' . esc($rp . ' reference ' . ($rp === 1 ? 'image' : 'images') . ' to review') . '">' . ($rp > 99 ? '99+' : $rp) . '</span>' : ''),
                'chevron'     => $cexpBtn === '',
                'attrs'       => ['id' => 'collection-' . $tid, 'data-collection' => $tid, 'data-ref-row' => tireKindState($rc)],
            ]);
        } else {
            if ($seriesOn && (int)$c['total_count'] > 0) {
                // Reference and Series apart, a line each: "Reference 3 approved · 1 needs changes" /
                // "2 series 4 to review · 40 approved · 42 need changes" — never one mixed number.
                $subtitle = assetsTallyHtml('reference', 'Reference', $rc, $isAdmin, 'none yet');
                if ($nSeries > 0 || (int)$sc['total'] > 0) {
                    $subtitle .= assetsTallyHtml('series', $nSeries > 0 ? $nSeries . ' series' : 'Series', $sc, $isAdmin, 'no images yet');
                }
            } else {
                $parts = [$p . ' to review', $a . ' approved'];
                if ($isAdmin && $d > 0) $parts[] = $d . ' needs changes';       // client counts exclude denied…
                if (!$isAdmin && $d > 0) $parts[] = $d . ' ' . strtolower(sentBackLabel());   // …and name them as its Sent back
                if ((int)$c['total_count'] === 0) $parts = ['No images yet'];
                if ($nSeries > 0) array_unshift($parts, $nSeries . ' series');
                $subtitle = esc(implode(' · ', $parts));
            }
            // Admin: a tire with nothing left to review and every image approved gets "All approved ✓"; Needs changes
            // outstanding a red "Needs changes" — its numbers are in the Reference / Series lines (never one mixed count,
            // so a series' rework never reads as the product images'), and neither reads like an empty tire.
            $state = assetsReviewState(['pending' => $p, 'approved' => $a, 'denied' => $d, 'total' => (int)$c['total_count']]);
            $stateHtml = '';
            if ($isAdmin && $state === 'allok') $stateHtml = assetsAllOkHtml('tire');
            if ($isAdmin && $state === 'denied') {
                $dTitle = $seriesOn ? (int)$rc['denied'] . ' reference · ' . (int)$sc['denied'] . ' series image' . ((int)$sc['denied'] === 1 ? '' : 's') . ' need changes'
                                    : $d . ' image' . ($d === 1 ? '' : 's') . ' need changes';
                $stateHtml = '<span class="ui-pill ui-pill--nodot ui-pill--denied" data-tire-denied data-ref-denied="' . (int)$rc['denied'] . '" data-series-denied="' . (int)$sc['denied'] . '"'
                           . ' title="' . esc($dTitle) . '">Needs changes</span>';
            }
            // Admin: "Export N open" — this tire's open comments as a bot pack, beside the row's link (never inside it; it
            // takes the chevron's place at the row's end)
            $nOpen = cexpCountOf($cexpN, 'tire:' . $tid);
            $cexpBtn = commentExportPackButton(['count' => $nOpen, 'tire' => $tid, 'class' => 'as-collection-cexp',
                                                'aria' => 'Export ' . $nOpen . ' open comments on ' . $c['name'], 'attrs' => ['data-tire-cexp' => $tid]]);
            $badgeTitle = $seriesOn ? ((int)$rc['pending'] . ' reference · ' . (int)$sc['pending'] . ' series to review') : ($p . ' to review');
            $rowHtml = insetRow([
                'href'        => clientUrl('assets.php', ['view' => 'collections', 'item' => $tid]),
                'leading'     => $thumb,
                'title'       => (string)$c['name'],
                'subtitle'    => $subtitle,
                'rawSubtitle' => true,
                'trailing'    => $driveGlyph . $stateHtml . ($p > 0 ? '<span class="ui-badge" title="' . esc($badgeTitle) . '">' . ($p > 99 ? '99+' : $p) . '</span>' : ''),
                'chevron'     => $cexpBtn === '',
                'attrs'       => ['id' => 'collection-' . $tid, 'data-collection' => $tid],
            ]);
        }
        if ($cexpBtn !== '' && substr($rowHtml, 0, 4) === '<li>' && substr($rowHtml, -5) === '</li>') {
            $rowHtml = '<li class="as-collection-item has-cexp">' . substr($rowHtml, 4, -5) . $cexpBtn . '</li>';
        }
        echo $rowHtml;
    endforeach; ?>
    <?= insetListClose($focus === 'ref' ? 'Reference images = each ' . strtolower(rtrim($collectionsLabel, 's')) . '’s own product photos (the Reference card on top of its page). Series renders are not counted here.' : '') ?>
  <?php endif; ?>

<?php else: ?>

  <?php if ($collection):
    // Admin Edit + ⋯ (Delete tire…, asks first) for the tire (never rendered for clients) — in the Reference card either way.
    // Delete is never a visible header button: it sits behind ⋯ (assign.js runs the [data-asg-menu] menus on every admin page).
    $refAdminHtml = '';
    if ($isAdmin) {
        $refUpload = ['dest' => 'reference', 'tire' => $itemId];   // the Upload sheet with this tire's Reference preselected
        $nRef = cexpCountOf($cexpN, 'ref:' . $itemId);
        $refAdminHtml = '<div class="as-reference-admin">'
            . commentExportPackButton(['count' => $nRef, 'tire' => $itemId, 'series' => 'ref', 'label' => 'Export ({n})',
                                       'aria' => 'Export ' . $nRef . ' open comments on the reference images of ' . $collection['name'], 'attrs' => ['data-ref-cexp' => '']])
            . '<a class="ui-btn ui-btn--sm ui-btn--tinted" href="' . esc(uploadSheetUrl('assets.php', $refUpload, ['view' => 'collections', 'item' => $itemId, 'series' => 'ref'])) . '"' . uploadSheetAttrs($refUpload) . ' data-ref-upload>' . icon('upload') . '<span>Upload</span></a>'
            . '<a class="ui-btn ui-btn--sm ui-btn--gray" href="' . esc(clientUrl('add-feature.php', ['module' => 'tires', 'edit_item' => $itemId])) . '">Edit</a>'
            . '<div class="asg-more as-tire-more">'
            . '<button type="button" class="ui-btn ui-btn--sm ui-btn--gray ui-btn--icon asg-more-btn" data-asg-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-label="' . esc('More actions for ' . $collection['name']) . '">' . icon('ellipsis') . '</button>'
            . '<div class="asg-menu" role="menu" data-asg-menu hidden>'
            . '<button type="button" role="menuitem" class="is-destructive"'
            . ' data-action="delete_tire" data-endpoint="' . esc(basePath() . '/tire-status.php') . '"'
            . ' data-param-action="delete_tire" data-tire-id="' . $itemId . '"'
            . ' data-confirm="' . esc('Delete “' . $collection['name'] . '” and all of its images? This cannot be undone.') . '"'
            . ' data-href="' . esc(clientUrl('assets.php', ['view' => 'collections'])) . '" data-tire-delete-menu>Delete tire…</button>'
            . '</div></div>'
            . '</div>';
    }
  ?>
    <?php if ($isAdmin): // ---- the tire's review state, under the page title (admin): All approved ✓ / needs changes / to review / empty ----
      $tireAll = ['pending' => 0, 'approved' => 0, 'denied' => 0, 'total' => 0];
      foreach (array_merge([$refCounts], array_map(static function ($sr) { return (array)($sr['counts'] ?? []); }, $seriesList)) as $tc) {
          foreach ($tireAll as $k => $v) $tireAll[$k] = $v + (int)($tc[$k] ?? 0);
      }
      if (!$seriesOn) {
          $st = $pdo->prepare("SELECT SUM(status = 'pending') AS pending, SUM(status = 'approved') AS approved, SUM(status = 'denied') AS denied, COUNT(*) AS total FROM tire_images WHERE tire_id = ?{$trTire}");
          $st->execute([$itemId]);
          $tireAll = array_map('intval', (array)$st->fetch()) + $tireAll;
      }
      $tireState = assetsReviewState($tireAll);
    ?>
      <?php
        // Reference vs Series apart (a line each): the product images' state never hides behind the renders' numbers.
        $kindRef = $seriesOn ? $refCounts : $tireAll;
        $kindSer = ['pending' => 0, 'approved' => 0, 'denied' => 0, 'total' => 0];
        foreach ($seriesList as $sr) { foreach ($kindSer as $k => $v) $kindSer[$k] = $v + (int)($sr['counts'][$k] ?? 0); }
        $refOnlyFilter = (int)$kindRef['denied'] > 0 ? 'denied' : ((int)$kindRef['pending'] > 0 ? 'pending' : 'approved');
        $refOnlyUrl = ($seriesOn && $seriesList) ? assetsUrl(['series' => 'ref', 'filter' => $refOnlyFilter, 'offset' => null, 'type' => null]) : '';
      ?>
      <div class="as-tire-state as-tire-state--<?= esc($tireState) ?>" data-tire-state="<?= esc($tireState) ?>">
        <?php if ($tireState === 'allok'): ?>
          <?= assetsAllOkHtml('page') ?><span class="as-tire-state-text">Nothing left to review — all <?= (int)$tireAll['approved'] ?> image<?= (int)$tireAll['approved'] === 1 ? '' : 's' ?> approved.</span>
        <?php elseif ($tireState === 'empty'): ?>
          <span class="ui-pill">No images yet</span>
        <?php endif; ?>
        <?php if ($tireState !== 'empty'): ?>
          <div class="as-tire-kinds" data-tire-kinds>
            <p class="as-tire-kind" data-tire-kind="reference" data-kind-state="<?= esc(tireKindState($kindRef)) ?>"
               data-kind-pending="<?= (int)$kindRef['pending'] ?>" data-kind-approved="<?= (int)$kindRef['approved'] ?>" data-kind-denied="<?= (int)$kindRef['denied'] ?>">
              <span class="as-tire-kind-name">Reference images</span><?= assetsKindPill('reference', $kindRef, true) ?>
              <span class="as-tire-kind-text"><?= esc(assetsTallyText($kindRef, true) ?: 'None yet — add photos of the real tire.') ?></span>
              <?php if ($refOnlyUrl !== '' && (int)$kindRef['total'] > 0): ?><a class="as-tire-kind-link" href="<?= esc($refOnlyUrl) ?>" data-ref-only-link>Show only these</a><?php endif; ?>
            </p>
            <?php if ($seriesOn && ($seriesList || (int)$kindSer['total'] > 0)): ?>
              <p class="as-tire-kind" data-tire-kind="series" data-kind-state="<?= esc(tireKindState($kindSer)) ?>"
                 data-kind-pending="<?= (int)$kindSer['pending'] ?>" data-kind-approved="<?= (int)$kindSer['approved'] ?>" data-kind-denied="<?= (int)$kindSer['denied'] ?>">
                <span class="as-tire-kind-name">Series images<?= count($seriesList) > 1 ? ' · ' . count($seriesList) . ' series' : '' ?></span><?= assetsKindPill('series', $kindSer, true) ?>
                <span class="as-tire-kind-text"><?= esc(assetsTallyText($kindSer, true) ?: 'No images yet') ?></span>
              </p>
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <?php $nTire = cexpCountOf($cexpN, 'tire:' . $itemId);   // the whole tire's open comments as a bot pack ?>
        <?= commentExportPackButton(['count' => $nTire, 'tire' => $itemId, 'label' => 'Export open comments ({n})', 'class' => 'as-tire-cexp',
                                     'aria' => 'Export ' . $nTire . ' open comments on ' . $collection['name'], 'attrs' => ['data-tire-page-cexp' => '']]) ?>
      </div>
    <?php endif; ?>
    <?php if ($seriesOn): // ---- Reference card + strip: the tire's approved reference images, always on top (above the switcher) ----
      $refView = static function (string $f): string { return assetsUrl(['series' => 'ref', 'filter' => $f, 'offset' => null, 'type' => null]); };
      echo assetsRefStripHtml([
          'rows'      => $refStripRows,
          'counts'    => $refCounts,
          'admin'     => $isAdmin,
          'tire'      => (string)$collection['name'],
          'reviewUrl' => $refView($refCounts['pending'] > 0 || !$isAdmin ? 'pending' : 'denied'),
          'allUrl'    => $refView('approved'),
          'addUrl'    => uploadSheetUrl('assets.php', ['dest' => 'reference', 'tire' => $itemId], ['view' => 'collections', 'item' => $itemId, 'series' => 'ref']),
          'addAttrs'  => uploadSheetAttrs(['dest' => 'reference', 'tire' => $itemId]),
          'endpoint'  => basePath() . '/tire-status.php',
          'manage'    => $isAdmin ? clientUrl('add-feature.php', ['module' => 'tires', 'edit_item' => $itemId]) : '',
          'adminHtml' => $refAdminHtml,
          'redo'      => $refRedo,
      ]);
    else: ?>
    <section class="as-reference" aria-label="Reference image">
      <?php if ($reference): ?>
        <div class="as-reference-media"><?= pvImg($seriesOn ? assetsRootUrl((string)tireImageSrc($reference)) : basePath() . '/' . ltrim((string)$reference['image_url'], '/'), 'sm', ['sizes' => pvSizes('ref'), 'eager' => true, 'alt' => 'Reference for ' . $collection['name']]) ?></div>
      <?php else: ?>
        <div class="as-reference-media as-reference-media--empty"><?= icon('photo') ?></div>
      <?php endif; ?>
      <div class="as-reference-body">
        <p class="as-reference-label">Reference</p>
        <h2 class="as-reference-title"><?= esc($collection['name']) ?></h2>
        <p class="as-reference-hint"><?= $reference ? 'Compare each series image to this photo.' : 'No reference image yet.' ?></p>
      </div>
      <?= $refAdminHtml // admin-only: '' for clients ?>
    </section>
    <?php endif; ?>

    <?php if ($seriesOn && $seriesList): // ---- series switcher (Reference · N first, then Series 1 · Series 2 …) + header row ---- ?>
      <nav class="as-filters as-series" aria-label="Series" data-series-switcher>
        <?php
          // videos = the videos this seat may see in the series (admin: all, client: minus denied) → the small "3▶" glyph
          $vidsOf = static function (array $c) use ($isAdmin): int { return max(0, (int)($c['total'] ?? 0) - ($isAdmin ? 0 : (int)($c['denied'] ?? 0))); };
          // One meaning per chip: its count is the number of images in the ACTIVE status filter (To Review /
          // Approved / Needs changes) — the same number the grid shows when you open that series.
          $filterNoun = ['pending' => 'to review', 'approved' => 'approved', 'denied' => 'need changes'][$filter] ?? $filter;
          $chips = [['key' => 'ref', 'label' => 'Reference', 'n' => (int)($refCounts[$filter] ?? 0), 'drive' => false, 'videos' => $vidsOf($videoCounts['reference'] ?? []),
                     'allok' => $isAdmin && assetsReviewState($refCounts) === 'allok']];
          foreach ($seriesList as $sr) { $chips[] = ['key' => (string)(int)$sr['id'], 'label' => (string)$sr['name'], 'n' => (int)($sr['counts'][$filter] ?? 0), 'drive' => !empty($sr['drive_url']), 'videos' => $vidsOf($videoCounts['series'][(int)$sr['id']] ?? []),
                                       'allok' => $isAdmin && assetsReviewState((array)($sr['counts'] ?? [])) === 'allok']; }
          foreach ($chips as $ch): $on = $ch['key'] === $seriesKey; ?>
          <a class="as-chip as-series-chip<?= $on ? ' is-active' : '' ?>" href="<?= esc(assetsUrl(['series' => $ch['key'], 'offset' => null, 'type' => null])) ?>"
             data-series-chip="<?= esc($ch['key']) ?>"<?= $on ? ' aria-current="page"' : '' ?>>
            <?= esc($ch['label']) ?><?= !empty($ch['allok']) ? assetsAllOkHtml('series-' . $ch['key'], true) : '' ?><span class="as-chip-count<?= $filter === 'pending' && $ch['n'] > 0 ? ' as-chip-count--pending' : '' ?>" data-series-count="<?= esc($ch['key']) ?>" data-series-filter="<?= esc($filter) ?>" title="<?= esc($ch['n'] . ' ' . $filterNoun) ?>"><?= $ch['n'] ?></span><?= $ch['drive'] ? '<span class="as-chip-drive" data-series-drive-chip="' . esc($ch['key']) . '" title="Also in Google Drive" aria-label="Also in Google Drive">' . icon('drive') . '</span>' : '' ?><?= $ch['videos'] > 0 ? '<span class="as-chip-videos" data-series-videos="' . esc($ch['key']) . '" title="' . esc($ch['videos'] . ($ch['videos'] === 1 ? ' video' : ' videos')) . '" aria-label="' . esc($ch['videos'] . ($ch['videos'] === 1 ? ' video' : ' videos')) . '">' . $ch['videos'] . icon('play') . '</span>' : '' ?>
          </a>
        <?php endforeach; ?>
      </nav>

      <?php
        $headCounts = $seriesActive ? ($seriesActive['counts'] ?? []) + ['total' => 0] : $refCounts;
        $headPending = (int)($headCounts['pending'] ?? 0);
        // Admin "Upload": the Upload sheet on this series (the Reference view → the tire's Reference)
        $headUpload = $seriesActive ? ['dest' => 'series', 'tire' => $itemId, 'series' => (int)$seriesActive['id']] : ['dest' => 'reference', 'tire' => $itemId];
        $headDrive = $seriesActive ? (string)($seriesActive['drive_url'] ?? '') : '';   // the series' Google Drive share link ('' = none)
        // Photos · Videos: "Approve all remaining" follows the view (photos | videos → posts type=; the plain series when all)
        $typeNoun    = $typeEff === 'videos' ? 'video' : ($typeEff === 'photos' ? 'photo' : 'image');
        $typePending = $typeEff !== 'all' && $typeCounts ? (int)$typeCounts[$typeEff]['pending'] : $headPending;
      ?>
      <section class="as-series-head" data-series-head data-series-id="<?= esc($seriesKey) ?>"<?= $showType ? ' data-series-type="' . esc($typeEff) . '"' : '' ?> aria-label="<?= esc($seriesActive ? $seriesActive['name'] : 'Reference images') ?>">
        <div class="as-series-body">
          <h2 class="as-series-title" data-series-title><?= esc($seriesActive ? $seriesActive['name'] : 'Reference images') ?></h2>
          <p class="as-series-meta" data-series-meta><?= esc(assetsCountsLine($headCounts, $isAdmin, true)) ?><?= $isAdmin && assetsReviewState($headCounts) === 'allok' ? ' ' . assetsAllOkHtml('head') : '' ?></p>
          <?php if ($showType): // Photos N · Videos N — the same markup as segmented(); counts follow the status filter like the chips above ?>
            <div class="ui-segmented ui-segmented--auto as-type" role="tablist" aria-label="Media type" data-type-switch>
              <?php foreach (['photos' => 'Photos', 'videos' => 'Videos'] as $tk => $tl): $on = $typeEff === $tk; ?>
                <a class="ui-segmented-item<?= $on ? ' is-active' : '' ?>" role="tab" href="<?= esc(assetsUrl(['type' => $tk, 'offset' => null])) ?>"<?= $on ? ' aria-selected="true" aria-current="page"' : ' aria-selected="false"' ?> data-type-chip="<?= $tk ?>"><?= $tl ?> <span class="ui-segmented-count" data-type-count="<?= $tk ?>"><?= (int)$typeCounts[$tk][$filter] ?></span></a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
        <div class="as-series-actions" data-series-actions>
          <?php if ($headDrive !== ''): // client + admin: the same renders in the client's Google Drive (new tab) ?>
            <a class="ui-btn ui-btn--sm ui-btn--tinted as-series-drive" href="<?= esc($headDrive) ?>" target="_blank" rel="noopener noreferrer"
               data-series-drive title="<?= esc('Open ' . $seriesActive['name'] . ' in Google Drive (new tab)') ?>"><?= icon('drive') ?><span>Open in Google Drive</span></a>
          <?php endif; ?>
          <?php if ($seriesActive && $typePending > 0): // client + admin: approve every remaining pending render of this series (of the type shown).
                // The client's primary (green tint). For Joust it decides on the client's behalf — a secondary (gray) after Upload. ?>
            <button type="button" class="ui-btn ui-btn--sm <?= $isAdmin ? 'ui-btn--gray as-series-approve--admin' : 'ui-btn--approve ui-btn--tinted' ?> as-series-approve"
                    data-action="approve_series" data-endpoint="<?= esc(basePath() . '/tire-status.php') ?>"
                    data-param-action="approve_series" data-series-id="<?= (int)$seriesActive['id'] ?>"<?= $typeEff !== 'all' ? ' data-param-type="' . esc($typeEff) . '"' : '' ?>
                    data-confirm="<?= esc('Approve all ' . $typePending . ' remaining ' . $typeNoun . ($typePending === 1 ? '' : 's') . ' in ' . $seriesActive['name'] . '?') ?>"
                    data-toast="<?= esc($seriesActive['name'] . ($typeEff !== 'all' ? ' ' . $typeNoun . 's' : '') . ' approved') ?>" data-reload><?= icon('checkmark') ?><span>Approve all remaining</span></button>
          <?php endif; ?>
          <?php if ($isAdmin && $seriesActive): // this series' open comments as a bot pack (the Reference card carries the Reference's)
                $nSeries = cexpCountOf($cexpN, 'series:' . (int)$seriesActive['id']); ?>
            <?= commentExportPackButton(['count' => $nSeries, 'tire' => $itemId, 'series' => (int)$seriesActive['id'], 'label' => 'Export ({n})',
                                         'aria' => 'Export ' . $nSeries . ' open comments on ' . $collection['name'] . ' · ' . $seriesActive['name'], 'attrs' => ['data-series-head-cexp' => (int)$seriesActive['id']]]) ?>
          <?php endif; ?>
          <?php if ($isAdmin): // admin-only: never rendered for clients ?>
            <a class="ui-btn ui-btn--sm ui-btn--tinted as-series-upload" href="<?= esc(uploadSheetUrl('assets.php', $headUpload, ['view' => 'collections', 'item' => $itemId, 'series' => $seriesKey])) ?>"<?= uploadSheetAttrs($headUpload) ?> data-series-upload><?= icon('upload') ?><span>Upload</span></a>
            <div class="as-menu" data-series-menu-root>
              <button type="button" class="ui-btn ui-btn--sm ui-btn--gray as-menu-btn" data-series-menu aria-haspopup="menu" aria-expanded="false" aria-label="Series options"><?= icon('ellipsis') ?></button>
              <div class="as-menu-list" data-series-menu-list role="menu" hidden>
                <button type="button" class="as-menu-item" role="menuitem" data-series-manage><?= icon('checklist') ?>Manage series…</button>
                <a class="as-menu-item" role="menuitem" href="<?= esc(manageUrl('export', ['tire' => $itemId, 'series' => $seriesActive ? (int)$seriesActive['id'] : null])) ?>" data-series-export title="Manage → Export with this tire preselected"><?= icon('download') ?>Export approved…</a>
                <?= commentExportButton(['menuitem' => true, 'icon' => true, 'class' => 'as-menu-item', 'attrs' => ['data-series-cexp' => '']]) // comment-export.js ?>
                <?php if ($seriesActive): ?>
                  <button type="button" class="as-menu-item" role="menuitem" data-series-rename><?= icon('wand') ?>Rename series…</button>
                  <button type="button" class="as-menu-item" role="menuitem" data-series-drive-edit><?= icon('drive') ?><?= $headDrive !== '' ? 'Edit Google Drive link…' : 'Add Google Drive link…' ?></button>
                  <button type="button" class="as-menu-item is-destructive" role="menuitem" data-series-delete><?= icon('xmark') ?>Delete series…</button>
                <?php endif; ?>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </section>
    <?php elseif ($seriesOn && $isAdmin): ?>
      <?php $hintUpload = ['dest' => 'series', 'tire' => $itemId, 'series' => 'new']; ?>
      <p class="as-series-hint text-secondary" data-series-hint>No series yet — <a href="<?= esc(uploadSheetUrl('assets.php', $hintUpload, ['view' => 'collections', 'item' => $itemId])) ?>"<?= uploadSheetAttrs($hintUpload) ?>>upload images</a> or drop a folder into <code><?= esc(function_exists('tireFolderRel') ? tireFolderRel($client, $collection) . '/' : 'media/tires/<tire>/') ?></code>.
        <button type="button" class="ui-btn ui-btn--sm ui-btn--gray" data-series-manage>Manage series</button></p>
    <?php endif; ?>
  <?php endif; ?>

  <?php if (!$items): $emptyNoun = $typeKey === 'videos' ? 'videos' : ($typeKey === 'photos' ? 'photos' : 'images'); ?>
    <div class="ui-empty as-empty">
      <?php if ($filter === 'pending'): ?>
        <?= icon('checkmark', 'as-empty-icon') ?><p class="as-empty-title">All caught up</p><p><?= $typeKey === 'videos' || $typeKey === 'photos' ? 'No ' . $emptyNoun . ' to review here right now.' : 'Nothing to review here right now.' ?></p>
      <?php elseif ($filter === 'approved'): ?>
        <p>No approved <?= esc($emptyNoun) ?> yet.</p>
      <?php else: ?>
        <p><?= $isAdmin ? 'Nothing needs changes.' : 'Nothing sent back.' ?></p>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <div class="ui-grid as-grid" id="assetsGrid" role="list"
         data-filter="<?= esc($filter) ?>" data-scope="<?= $collection ? 'tire' : 'library' ?>"<?= $seriesKey !== '' ? ' data-series="' . esc($seriesKey) . '"' : '' ?><?= $typeKey !== '' ? ' data-type="' . esc($typeKey) . '"' : '' ?>
         data-offset="<?= (int)$offset ?>" data-total="<?= (int)max($gridTotal, $offset + count($items)) ?>">
      <?php $total = max($gridTotal, $offset + count($items)); foreach ($items as $i => $it): ?>
        <?= assetsTileHtml($it, $offset + $i + 1, $total) ?>
      <?php endforeach; ?>
    </div>
    <?php if ($hasMore): $remaining = $gridTotal - $offset - count($items); ?>
      <div class="as-more" data-assets-more-wrap>
        <button type="button" class="ui-btn ui-btn--gray as-more-btn" data-assets-more data-offset="<?= (int)($offset + count($items)) ?>" data-total="<?= (int)$gridTotal ?>">
          Load more <span class="as-more-count" data-assets-more-count><?= (int)$remaining ?> remaining</span>
        </button>
        <noscript><a class="ui-btn ui-btn--gray" href="<?= esc(assetsUrl(['offset' => $offset + count($items)])) ?>">Next <?= (int)min(ASSETS_PAGE, $remaining) ?></a></noscript>
      </div>
    <?php endif; ?>
  <?php endif; ?>

<?php endif; ?>

<?php if ($isGrid && $items): ?>
  <div class="as-selectbar ui-glass ui-glass--top" data-assets-selectbar hidden>
    <span class="as-selectbar-count" data-select-count>0 selected</span>
    <div class="as-selectbar-actions">
      <button type="button" class="ui-btn ui-btn--approve" data-select-approve disabled><?= icon('checkmark') ?>Approve</button>
      <?php if ($isAdmin): // approved selection → the New post pop-up (newpost.js), a zip, a manifest CSV (export.php scope=selection); never rendered for clients
        $selExport = basePath() . '/export.php?client=' . rawurlencode($client['slug']); ?>
        <button type="button" class="ui-btn ui-btn--filled" data-select-post disabled>Create post</button>
        <button type="button" class="ui-btn ui-btn--gray" data-select-download data-endpoint="<?= esc($selExport) ?>" data-zip="<?= exportZipSupported() ? '1' : '0' ?>" disabled title="A zip of the selected approved files"><?= icon('download') ?><span>Download</span></button>
        <button type="button" class="ui-btn ui-btn--gray" data-select-export data-endpoint="<?= esc($selExport) ?>" disabled title="A spreadsheet (CSV) of the selected approved files: tire, series, file name, approval date, comments, Drive link">Export</button>
        <?php if ($redoOn): // any status: into Joust's Redo queue (redo.php action=mark), with an optional "what to fix" note ?>
          <button type="button" class="ui-btn ui-btn--gray as-select-redo" data-select-redo disabled title="Put the selected images in the Redo queue"><?= icon('wand') ?><span>Mark for redo</span></button>
        <?php endif; ?>
        <?php if ($canMove): // Library → a tire series (library-move.php) ?>
          <button type="button" class="ui-btn ui-btn--gray as-select-move" data-select-move disabled title="Move the selected images into a tire series"><?= icon('tire') ?><span>Move to tire…</span></button>
        <?php endif; ?>
        <?php if ($trashOn): // any status: into Joust's Trash (trash.php action=trash), with an optional reason ?>
          <button type="button" class="ui-btn ui-btn--gray as-select-trash" data-select-trash disabled aria-label="Move to Trash…" title="Move the selected images to the Trash — kept, but out of every list and notification"><?= icon('trash') ?><span>Move to Trash…</span></button>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<?php
// Full-screen viewer (hidden until App.viewer.open). Admin-only controls are
// rendered inside the partial only when isAdmin().
$viewerAdmin = $isAdmin;
$viewerCommentsEndpoint = clientUrl('assets.php', ['partial' => 'comments']);   // Comments panel thread fetch (+ &kind=&id=)
include __DIR__ . '/partials/components/media-viewer.php';

// Admin series sheets (Rename / Delete) — markup only for admin; App.sheet fills #uiSheet from these templates.
if ($isAdmin && $seriesOn && $seriesActive):
?>
  <template data-series-form="rename">
    <form class="as-series-form" data-series-form-el="rename" novalidate>
      <label class="studio-label as-series-label" for="seriesRenameName">Series name</label>
      <input class="ui-input" type="text" id="seriesRenameName" name="name" maxlength="80" required value="<?= esc($seriesActive['name']) ?>" data-sheet-autofocus>
      <p class="as-series-help text-secondary">The folder on disk keeps its name; only the label the client sees changes.</p>
      <?php if (function_exists('tireSeriesHasDriveUrl') && tireSeriesHasDriveUrl($pdo)): // migrate.php 29 ?>
        <label class="studio-label as-series-label" for="seriesRenameDrive">Google Drive link <span class="text-tertiary">(optional)</span></label>
        <input class="ui-input" type="url" id="seriesRenameDrive" name="drive_url" maxlength="512" inputmode="url" autocomplete="off" spellcheck="false"
               placeholder="https://drive.google.com/drive/folders/…" value="<?= esc((string)($seriesActive['drive_url'] ?? '')) ?>" data-series-drive-input>
        <p class="as-series-help text-secondary" data-series-drive-help>Paste the share link of the folder that holds these images — the client gets an “Open in Google Drive” button on this series. Leave blank to remove it.</p>
      <?php endif; ?>
      <div class="as-series-form-actions"><button type="button" class="ui-btn ui-btn--gray" data-sheet-close>Cancel</button><button type="submit" class="ui-btn ui-btn--filled" data-series-form-submit>Save</button></div>
    </form>
  </template>
  <template data-series-drive-template>
    <a class="ui-btn ui-btn--sm ui-btn--tinted as-series-drive" href="#" target="_blank" rel="noopener noreferrer" data-series-drive><?= icon('drive') ?><span>Open in Google Drive</span></a>
  </template>
  <template data-series-form="delete">
    <form class="as-series-form" data-series-form-el="delete" novalidate>
      <p>Remove <strong><?= esc($seriesActive['name']) ?></strong> (<?= (int)($seriesActive['counts']['total'] ?? 0) ?> files) from <?= esc($collection['name']) ?>? The client will no longer see it and its decisions are dropped.</p>
      <label class="as-series-check"><input type="checkbox" name="delete_files" value="1"> Also delete the files in <code><?= esc((function_exists('tireFolderRel') ? tireFolderRel($client, $collection) : 'media/tires/' . $slug) . '/' . ($seriesActive['folder'] ?? $seriesActive['slug'] ?? '')) ?>/</code></label>
      <div class="as-series-form-actions"><button type="button" class="ui-btn ui-btn--gray" data-sheet-close>Cancel</button><button type="submit" class="ui-btn ui-btn--deny" data-series-form-submit>Delete series</button></div>
    </form>
  </template>
<?php endif;

$seriesCfg = null;
if ($seriesOn && $collection) {
    $seriesCfg = [
        'key'     => $seriesKey,
        'id'      => $seriesActive ? (int)$seriesActive['id'] : null,
        'name'    => $seriesActive ? (string)$seriesActive['name'] : 'Reference',
        'tire'    => (string)$collection['name'],
        'tireId'  => $itemId,
        'tireUrl' => clientUrl('assets.php', ['view' => 'collections', 'item' => $itemId]),
        'driveUrl' => $seriesActive && !empty($seriesActive['drive_url']) ? (string)$seriesActive['drive_url'] : null,   // the "Open in Google Drive" link (header button + viewer menu)
        // Photos · Videos: the type the grid shows ('' = the plain list), its counts, and per-series video counts (switcher glyphs)
        'type'       => $typeKey,
        'typeCounts' => $showType ? $typeCounts : null,
        'list'    => array_map(static function ($sr) use ($videoCounts) {
            return ['id' => (int)$sr['id'], 'name' => (string)$sr['name'], 'folder' => tireSeriesFolderName($sr), 'counts' => $sr['counts'] ?? [], 'drive_url' => !empty($sr['drive_url']) ? (string)$sr['drive_url'] : null,
                    'videos' => $videoCounts['series'][(int)$sr['id']] ?? ['pending' => 0, 'approved' => 0, 'denied' => 0, 'total' => 0]];
        }, $seriesList),
    ];
}
$assetsConfig = [
    'view'      => $view,
    'filter'    => $filter,
    'item'      => $itemId,
    'mode'      => $sentBackMode ? 'sentback' : ($filter === 'pending' ? 'review' : 'browse'),   // review: auto-advance targets pending items only; sentback: the next sent-back one
    'isAdmin'   => $isAdmin,
    'open'      => $deepOpen,
    'notice'    => $notice,
    'endpoints' => [
        'library' => basePath() . '/library-status.php',
        'tire'    => basePath() . '/tire-status.php',
        'replace' => basePath() . '/replace-image.php',
        'upload'  => basePath() . '/tire-upload.php',              // admin: one file per request into a series
        'comments' => clientUrl('assets.php', ['partial' => 'comments']),   // + &kind=&id= → {ok, count, html} (viewer Comments panel)
        'redo'     => $isAdmin && $redoOn ? basePath() . '/redo.php' : '',           // admin: action=mark / unmark {items, note}
        'move'     => $canMove ? basePath() . '/library-move.php' : '',              // admin: action=targets (GET) / move (POST)
        'trash'    => $trashOn ? basePath() . '/trash.php' : '',                     // admin: action=trash {items, note} (trash-lib.php)
    ],
    'redo'      => ['on' => $redoOn, 'label' => function_exists('redoLabel') ? redoLabel($isAdmin) : 'Redo', 'url' => $isAdmin && $redoOn ? portalUrl('redo', ['client' => $slug]) : ''],
    'move'      => ['on' => $canMove, 'label' => $collectionsLabel],
    'labels'    => ['collections' => $collectionsLabel],
    // Viewer heading context "<tire> · <series>" (the count "n of N" is appended by App.viewer)
    'context'   => $collection ? (string)$collection['name'] . ($seriesCfg ? ' · ' . $seriesCfg['name'] : '') : '',
    'series'    => $seriesCfg,
    'page'      => [
        'size'    => ASSETS_PAGE,
        'offset'  => $offset,
        'loaded'  => count($items),
        'total'   => $sentBackMode ? count($sbItems) : ($isGrid ? max($gridTotal, $offset + count($items)) : 0),
        'partial' => $isGrid && !$sentBackMode ? assetsUrl(['partial' => 1, 'offset' => '__OFFSET__']) : '',
    ],
];
$footExtra = '<script>window.AssetsPage = ' . json_encode($assetsConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_SLASHES) . ';</script>' . "\n"
           . ($isAdmin ? '<script src="' . esc(staticUrl('js/chunk-upload.js')) . '" defer></script>' . "\n" : '')   // App.chunkUpload for the viewer's Replace (admin only)
           . '<script src="' . esc(staticUrl('js/assets.js')) . '" defer></script>' . "\n";
// Admin: Manage series (static/js/series-manage.js) — its own sheet, on every open tire once series exist (migrate.php).
if ($isAdmin && $seriesOn && $collection) {
    $smFolder  = function_exists('tireFolderRel') ? (string)tireFolderRel($client, $collection) : 'media/tires/' . safeFilenameStem((string)$collection['name']);
    $smDriveOn = function_exists('tireSeriesHasDriveUrl') && tireSeriesHasDriveUrl($pdo);   // migrate.php 29
    $smConfig  = [
        'tire'      => ['id' => $itemId, 'name' => (string)$collection['name'], 'folder' => $smFolder],
        'series'    => array_map(static function ($sr) {
            return ['id' => (int)$sr['id'], 'name' => (string)$sr['name'], 'slug' => (string)($sr['slug'] ?? ''), 'folder' => (string)($sr['folder'] ?? ''),
                    'drive_url' => !empty($sr['drive_url']) ? (string)$sr['drive_url'] : null,
                    'counts' => ['pending' => (int)($sr['counts']['pending'] ?? 0), 'approved' => (int)($sr['counts']['approved'] ?? 0),
                                 'denied' => (int)($sr['counts']['denied'] ?? 0), 'total' => (int)($sr['counts']['total'] ?? 0)]];
        }, $seriesList),
        'status'    => basePath() . '/tire-status.php',     // series_create / series_rename / series_drive / series_reorder / series_delete / rescan
        'repair'    => basePath() . '/tire-upload.php?client=' . rawurlencode($slug),   // action=repair_media
        'driveOn'   => $smDriveOn,
        'seriesUrl' => clientUrl('assets.php', ['view' => 'collections', 'item' => $itemId, 'series' => '__SERIES__']),
        'open'      => ($_GET['manage'] ?? '') === 'series',
    ];
    $footExtra .= '<script>window.SeriesManageConfig = ' . json_encode($smConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_SLASHES) . ';</script>' . "\n"
                . '<script src="' . esc(staticUrl('js/series-manage.js')) . '" defer></script>' . "\n";
    ob_start(); ?>
    <div class="sm" data-series-manager>
      <p class="sm-intro text-secondary">What <?= esc($client['name']) ?> sees under <?= esc($collection['name']) ?>: rename, reorder or remove a series<?= $smDriveOn ? ', and paste a Google Drive share link to give the client an “Open in Google Drive” button on it' : '' ?>.</p>
      <h3 class="as-series-label">Series · <span data-sm-count><?= count($seriesList) ?> series</span></h3>
      <ul class="sm-list" data-sm-list role="list"></ul>
      <p class="text-secondary sm-empty" data-sm-empty<?= $seriesList ? ' hidden' : '' ?>>No series yet — add one below, upload images, or drop a folder by FTP and rescan.</p>
      <form class="sm-add" data-sm-add novalidate>
        <h3 class="as-series-label">Add a series</h3>
        <label class="ui-visually-hidden" for="smNewName">New series name</label>
        <input class="ui-input" type="text" id="smNewName" maxlength="80" placeholder="e.g. Series 3" data-sm-new-name required>
        <?php if ($smDriveOn): ?>
          <label class="ui-visually-hidden" for="smNewDrive">Google Drive link (optional)</label>
          <input class="ui-input" type="url" id="smNewDrive" maxlength="512" inputmode="url" autocomplete="off" spellcheck="false" placeholder="Google Drive link (optional)" data-sm-new-drive>
        <?php endif; ?>
        <button type="submit" class="ui-btn ui-btn--tinted">Add series</button>
      </form>
      <div class="sm-ftp">
        <h3 class="as-series-label">FTP folder</h3>
        <p class="sm-folder"><code data-sm-folder><?= esc($smFolder) ?>/</code> <button type="button" class="ui-btn ui-btn--plain ui-btn--sm" data-sm-copy title="Copy the folder path">Copy</button></p>
        <p class="text-secondary sm-help">Drop a sub-folder per series (<code>…/Series 3/</code>), then rescan: new folders become series, new files land as “To Review”.</p>
        <div class="sm-actions">
          <button type="button" class="ui-btn ui-btn--gray ui-btn--sm" data-sm-rescan>Rescan folders</button>
          <button type="button" class="ui-btn ui-btn--gray ui-btn--sm" data-sm-repair title="Rewrite the media/tires/ server rules (.htaccess) and make every image readable by the web server (0644 / 0755)">Repair server rules</button>
        </div>
      </div>
    </div>
    <?php
    $sheetId    = 'seriesManageSheet';
    $sheetTitle = 'Manage series · ' . (string)$collection['name'];
    $sheetBody  = (string)ob_get_clean();
    ob_start();
    include __DIR__ . '/partials/sheet.php';   // after </main> (layout-bottom prints $footExtra there), like #uiSheet
    $footExtra = (string)ob_get_clean() . $footExtra;
}
// Unread markers (tracking-lib.php): a deep-linked image and an explicitly opened series ARE the item — the client
// Home "Joust replied" card links here — so tracking.js marks them seen on load ([data-seen-on-load]).
$seenOnLoad = [];
if ($deepOpen) $seenOnLoad[] = ($deepOpen['kind'] === 'tire' ? 'tire_image' : 'library_image') . ':' . (int)$deepOpen['id'];
if (!$deepOpen && $seriesOn && $seriesActive !== null && ctype_digit((string)($_GET['series'] ?? '')) && (int)$_GET['series'] === (int)$seriesActive['id']) $seenOnLoad[] = 'tire_series:' . (int)$seriesActive['id'];
if ($seenOnLoad && function_exists('trackingSeenAttr')) {
    foreach ($seenOnLoad as $k) { [$t, $i] = explode(':', $k); $footExtra = ($footExtra ?? '') . '<span hidden data-seen-on-load' . trackingSeenAttr($t, (int)$i) . '></span>'; }
}
$includeSheet = $isAdmin && $seriesOn && $seriesActive !== null;   // only the admin's Rename / Delete series forms use the generic sheet
// Admin: the "Mark for redo" / "Move to tire" sheet — its own root so it opens above the full-screen viewer (assets.css).
if ($isAdmin && ($redoOn || $canMove || $trashOn) && $isGrid) {
    $sheetId = 'asActionSheet'; $sheetTitle = ''; $sheetBody = ''; $sheetClass = 'as-action-sheet';
    ob_start();
    include __DIR__ . '/partials/sheet.php';
    $footExtra = (string)ob_get_clean() . ($footExtra ?? '');
    unset($sheetId, $sheetTitle, $sheetBody, $sheetClass);
}
include __DIR__ . '/partials/layout-bottom.php';
