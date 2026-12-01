<?php
/**
 * Shared helpers for client-scoped pages.
 * require_once __DIR__ . '/helpers.php';
 *
 * Exposes:
 *   $client         → company row (id, name, slug, feature_label) or null if unscoped
 *   $clientSlug     → string or ''
 *   $role           → 'admin' (signed-in jsm_admin session) or 'client'; see isAdmin()
 *   clientQs()      → 'client=hmf' or '' for URL building
 *   clientUrl($page, $extra = []) → builds "page.php?client=hmf&…"
 *   renderClientNav() / renderAppChrome() / renderAppHead() → the shared iOS-style shell
 *   icon(), statusPill(), segmented(), insetRow(), card() → partials/components/*
 */

// $pdo must be included before this file.

require_once __DIR__ . '/url-lib.php';          // portalUrl() / the clean-link map / cleanUrlsOn()
require_once __DIR__ . '/client-auth-lib.php';  // client sign-in: sessions, contacts, deep links, the access gate

if (!function_exists('helpersLoadCompany')) {
    /** The company row pages scope to (id, name, slug, feature_label, logo_url + the migration-gated profile
     *  columns, '' until migrate.php adds them) for a slug, or null. */
    function helpersLoadCompany(PDO $pdo, string $slug): ?array {
        static $extraCompanyCols = null;
        $slug = preg_replace('/[^a-z0-9\-]/', '', strtolower(trim($slug)));
        if ($slug === '') return null;
        if ($extraCompanyCols === null) {
            $present = $pdo->query("
                SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'companies'
                  AND COLUMN_NAME IN ('default_hashtags','product_type','industry')
            ")->fetchAll(PDO::FETCH_COLUMN);
            $extraCompanyCols = [];
            foreach (['default_hashtags', 'product_type', 'industry'] as $col) {
                $extraCompanyCols[$col] = in_array($col, $present, true);
            }
        }
        $extraCol = '';
        foreach ($extraCompanyCols as $col => $exists) {
            $extraCol .= $exists ? ", {$col}" : ", '' AS {$col}";
        }
        $stmt = $pdo->prepare("SELECT id, name, slug, feature_label, logo_url{$extraCol} FROM companies WHERE slug = ?");
        $stmt->execute([$slug]);
        $row = $stmt->fetch();
        return $row ?: null;
    }
}

$clientSlug = '';
$client     = null;
$askedClientSlug = '';

if (!empty($_GET['client']) && is_string($_GET['client'])) {
    // Probe for optional, migration-gated columns so we don't blow up before migrate.php has run
    // (helpersLoadCompany: default_hashtags, product_type and industry come from later steps).
    $askedClientSlug = preg_replace('/[^a-z0-9\-]/', '', strtolower(trim((string)$_GET['client'])));
    if ($askedClientSlug !== '' && isset($pdo)) {
        $row = helpersLoadCompany($pdo, $askedClientSlug);
        if ($row) {
            $client     = $row;
            $clientSlug = $row['slug'];
        }
    }
}

// ---------------------------------------------------------------------
// Role — resolved once, server-side, next to the client scoping so every
// page and partial can branch on it. auth.php only declares constants and
// functions when included; currentAdmin() starts the jsm_admin session,
// which is safe here because helpers.php is included before any output.
// Pages that also include auth.php must use require_once (they do).
//
// Access (client-auth-lib.php portalAccessGate): on every client-facing script a visitor must be the admin or a
// client signed in for THIS client (a session with no ?client= is scoped to its own client); otherwise pages go to
// sign-in and endpoints answer 401 / 403. Admin-only scripts keep requireAdmin(); machine endpoints are not gated.
// ---------------------------------------------------------------------
require_once __DIR__ . '/auth.php';
if (isset($pdo) && $pdo instanceof PDO) {
    portalAccessGate($pdo, $client, $clientSlug, $askedClientSlug, static function (string $slug) use ($pdo) { return helpersLoadCompany($pdo, $slug); });
}
/** True when the visitor is the signed-in admin (session-based) — false on the client-facing pages of the client
 *  the admin is "viewing as" (Manage → Clients → View as client), so they render exactly the client's view. */
if (!function_exists('isAdmin')) {
    function isAdmin(): bool {
        if (!function_exists('currentAdmin') || currentAdmin() === null) return false;
        $as = adminViewAsSlug();
        if ($as === '' || $as !== ($GLOBALS['clientSlug'] ?? '')) return true;
        // Viewing as this client: only its client-facing pages / endpoints render the client seat; Manage and the
        // other admin tools stay admin.
        return !in_array(portalScriptName(basename((string)($_SERVER['SCRIPT_NAME'] ?? ''))), portalClientScripts(), true);
    }
}
$role = isAdmin() ? 'admin' : 'client';

/** Shared escaper for partials. Pages keep their own page-local h(); this
 *  name is unique so nothing can collide. */
if (!function_exists('esc')) {
    function esc($s): string {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

// Shared UI component helpers (all function_exists-guarded, no output).
require_once __DIR__ . '/partials/components/icon.php';
require_once __DIR__ . '/partials/components/status-pill.php';
require_once __DIR__ . '/partials/components/segmented.php';
require_once __DIR__ . '/partials/components/inset-list.php';
require_once __DIR__ . '/partials/components/card.php';
require_once __DIR__ . '/partials/components/video.php';
require_once __DIR__ . '/partials/components/new-menu.php';   // admin "+ New" (navbar.php)
require_once __DIR__ . '/partials/components/upload-sheet.php'; // admin Upload sheet: boot tags (layout-bottom.php) + uploadSheetUrl() / uploadSheetAttrs()
require_once __DIR__ . '/partials/components/comment-export.php'; // admin "Export open comments": boot tags (layout-bottom.php) + commentExportButton()

/** The admin's hub for the global tools (Prompt / Vehicle Library, AI Builder, Drive, Clients) — the parent
 *  their back links point at: Manage → Tools (manage.php, keeping the client scope when there is one).
 *  The one place to repoint when it moves. */
if (!function_exists('adminToolsUrl')) {
    function adminToolsUrl(): string { return manageUrl('tools'); }
}

/** Manage (manage.php) — the admin's settings hub. Sections: clients · export · drive (drive.php) · tools ·
 *  notifications (partials/manage-notifications.php: Slack / email setup, reminders, team, delivery log). */
if (!defined('MANAGE_SECTIONS')) {
    define('MANAGE_SECTIONS', ['clients' => 'Clients', 'export' => 'Export', 'drive' => 'Drive', 'tools' => 'Tools', 'notifications' => 'Notifications']);
}

if (!function_exists('manageUrl')) {
    /** manageUrl('export', ['tire' => 3]) → manage.php?client=<scope>&section=export&tire=3 · 'drive' → drive.php (the view
     *  itself is global; the scope rides along so the tab bar and the Manage switch keep the client). */
    function manageUrl(string $section = '', array $extra = []): string {
        if ($section === 'drive') return clientUrl('drive.php', $extra);
        return clientUrl('manage.php', ($section !== '' ? ['section' => $section] : []) + $extra);
    }
}

if (!function_exists('manageNavHtml')) {
    /** The Manage section switch (a segmented row of links) shared by manage.php and drive.php. */
    function manageNavHtml(string $active): string {
        $items = [];
        foreach (MANAGE_SECTIONS as $key => $label) {
            $items[] = ['label' => $label, 'href' => manageUrl($key), 'active' => $key === $active, 'value' => $key,
                        'attrs' => ['data-manage-section-link' => $key]];
        }
        return '<div class="manage-toolbar">' . segmented($items, ['label' => 'Manage sections', 'class' => 'manage-segmented']) . '</div>';
    }
}

if (!function_exists('navMergesEmailsPages')) {
    /** The admin tab bar holds at most 6 items (partials/tabbar.php): when a client has Tires, Emails AND Pages, Emails and
     *  Pages share one "Emails/Pages" tab and both pages carry an Emails · Pages switch (emailsPagesSwitchHtml()). */
    function navMergesEmailsPages(?array $client, ?PDO $pdo): bool {
        if (empty($client['id']) || !$pdo || !isAdmin()) return false;
        try {
            return companyHasTires($client, $pdo)
                && function_exists('companyHasEmails') && companyHasEmails($client, $pdo)
                && function_exists('companyHasPages') && companyHasPages($client, $pdo);
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('emailsPagesSwitchHtml')) {
    /** "Emails · Pages" segmented links for the merged admin tab ('' when the tabs are separate). */
    function emailsPagesSwitchHtml(string $active, ?array $client, ?PDO $pdo): string {
        if (!navMergesEmailsPages($client, $pdo)) return '';
        $items = [
            ['label' => 'Emails', 'href' => clientUrl('emails.php'), 'active' => $active === 'emails', 'value' => 'emails', 'attrs' => ['data-mail-switch' => 'emails']],
            ['label' => 'Pages',  'href' => clientUrl('pages.php'),  'active' => $active === 'pages',  'value' => 'pages',  'attrs' => ['data-mail-switch' => 'pages']],
        ];
        return '<div class="manage-toolbar mail-switch">' . segmented($items, ['label' => 'Emails or Pages']) . '</div>';
    }
}

if (!function_exists('legacyAdminTarget')) {
    /**
     * Where an old admin URL lands now — shared by studio.php, admin.php and legacy/admin.php so every bookmark
     * of the retired Studio / Classic admin keeps working ($q = the old query string, i.e. $_GET):
     *   tab=posts → Posts · tab=uploads|batch → Posts with the Upload sheet (a draft post per file)
     *   tab=compose or newpost=1 → Posts with the New post pop-up · tab=emails / pages → those pages
     *   tab=renders[&tire=&series=] → the tire in Assets with Manage series open (no tire → the Tires list)
     *   tab=export[&tire=&series=] → Manage → Export · tab=clients[&edit=] → Manage → Clients · no tab → Manage
     *   upload=1[&dest=&tire=&series=&each=] → the same Upload sheet deep link on Posts. ?msg= is kept.
     * Returns a root-rooted URL; the client scope comes from $q['client'].
     */
    function legacyAdminTarget(array $q): string {
        $slug  = preg_replace('/[^a-z0-9\-]/', '', strtolower(trim(is_string($q['client'] ?? null) ? $q['client'] : '')));
        $tab   = strtolower(trim(is_string($q['tab'] ?? null) ? $q['tab'] : ''));
        $msg   = isset($q['msg']) && is_string($q['msg']) && trim($q['msg']) !== '' ? trim($q['msg']) : null;
        $int   = static function (string $k) use ($q) { $v = is_scalar($q[$k] ?? null) ? (int)$q[$k] : 0; return $v > 0 ? $v : null; };
        $build = static function (string $page, array $extra) use ($slug) {
            return portalUrl($page, ($slug !== '' ? ['client' => $slug] : []) + $extra);
        };
        if (!empty($q['upload'])) {   // an Upload sheet deep link keeps its destination
            $keep = ['upload' => '1'];
            foreach (['dest', 'tire', 'series', 'each'] as $k) {
                if (isset($q[$k]) && is_scalar($q[$k]) && preg_match('/^[a-z0-9]{1,20}$/', (string)$q[$k])) $keep[$k] = (string)$q[$k];
            }
            if ($tab === 'uploads' || $tab === 'batch') $keep += ['dest' => 'post', 'each' => '1'];
            return $build('posts', $keep);
        }
        if (!empty($q['newpost']) || $tab === 'compose') return $build('posts', ['newpost' => 1]);
        switch ($tab) {
            case 'posts':   return $build('posts', ['msg' => $msg]);
            case 'uploads':
            case 'batch':   return $build('posts', ['upload' => '1', 'dest' => 'post', 'each' => '1']);
            case 'emails':  return $build('emails', ['msg' => $msg]);
            case 'pages':   return $build('pages', ['msg' => $msg]);
            case 'renders':
                if ($slug === '') return $build('manage', ['section' => 'tools']);
                $tire = $int('tire');
                return $build('assets', ['view' => 'collections', 'item' => $tire, 'series' => $tire ? $int('series') : null, 'manage' => $tire ? 'series' : null]);
            case 'export':  return $build('manage', ['section' => 'export', 'tire' => $int('tire'), 'series' => $int('series'), 'msg' => $msg]);
            case 'clients': return $build('manage', ['section' => 'clients', 'edit' => $int('edit'), 'msg' => $msg]);
            case 'tools':   return $build('manage', ['section' => 'tools', 'msg' => $msg]);
            case 'drive':   return pagePath('drive');
        }
        return $build('manage', ['msg' => $msg]);
    }
}

if (!function_exists('legacyAdminModuleTarget')) {
    /** admin.php / studio.php ?tab=emails|pages for a client without that module (and no rows): straight to
     *  Manage → Clients with the "turn it on here" flash — the one hop emails.php / pages.php would add. null otherwise. */
    function legacyAdminModuleTarget(PDO $pdo, ?array $client, array $q): ?string {
        $tab = strtolower(trim(is_string($q['tab'] ?? null) ? $q['tab'] : ''));
        if (empty($client['id']) || !in_array($tab, ['emails', 'pages'], true) || !empty($q['upload']) || !empty($q['newpost'])) return null;
        try {
            $cid = (int)$client['id'];
            if ($tab === 'emails') {
                if (!hasEmailsTable($pdo) || companyHasEmails($client, $pdo) || (int)(emailCounts($pdo, $cid)['total'] ?? 0) > 0) return null;
                $what = 'Emails';
            } else {
                require_once __DIR__ . '/pages-lib.php';
                if (!hasPagesTable($pdo) || companyHasPages($client, $pdo) || (int)(pageCounts($pdo, $cid)['total'] ?? 0) > 0) return null;
                $what = 'Pages';
            }
        } catch (Throwable $e) {
            error_log('legacyAdminModuleTarget: ' . $e->getMessage());
            return null;
        }
        return manageUrl('clients', ['edit' => $cid, 'msg' => $client['name'] . ' doesn’t use ' . $what . ' yet — turn it on here.']);
    }
}

/** Return "client=hmf" or "" for building URLs */
function clientQs() {
    global $clientSlug;
    return $clientSlug !== '' ? 'client=' . urlencode($clientSlug) : '';
}

/** App root URL prefix — '' when deployed at the document root, '/portal' when in a
 *  subdirectory, etc. Derived from SCRIPT_NAME at runtime, so the folder can be renamed on
 *  the server without any code change. Mirrors the dirname-of-SCRIPT_NAME pattern
 *  admin.php's digest shutdown trigger uses. Cached per-request because SCRIPT_NAME never
 *  changes mid-flight. */
function basePath() {
    return portalBasePath();
}

/** URL style switch for pagePath() when clean links are off.
 *
 *  false (default) → explicit script URLs: '/portal/posts.php?client=hmf'. Works on
 *                    any Apache folder with or without an extension-less rewrite, so the
 *                    portal never depends on the host's .htaccess being in place.
 *  true            → extensionless URLs: '/portal/posts?client=hmf'.
 *  Clean links (url-lib.php cleanUrlsOn(): Manage → Tools → Clean links installed, or config 'clean_urls')
 *  supersede both: '/portal/hmf/posts'. Home is the folder root ('/portal/', '/portal/hmf/') in every mode.
 *  Guarded so a config.php or a test harness can define it first. */
if (!defined('CLEAN_URLS')) { define('CLEAN_URLS', false); }

/** Root-rooted path for an unscoped page name (url-lib.php portalUrl()):
 *    pagePath('posts') / pagePath('posts.php') → '/portal/posts.php' (or '/portal/posts' with clean links)
 *    pagePath('index') / pagePath('index.php') / pagePath('') → '/portal/'
 *    pagePath('manage') with clean links → '/portal/manage'
 *  Paths with a directory component ('legacy/admin.php') keep their own form. */
function pagePath($page) {
    $name = preg_replace('/\.php$/', '', (string)$page);
    if ($name === '' || $name === 'index') { return basePath() . '/'; }   // homepage = folder root
    if (strpos($name, '/') !== false) return basePath() . '/' . $name . (CLEAN_URLS ? '' : '.php');   // the clean-links block maps top-level names only
    return portalUrl($name);
}

/** Build URL to a page preserving client scope and merging extras (an extra 'client' replaces the scope;
 *  null / '' extras are dropped). Always root-rooted and always through portalUrl(), so it prints the clean
 *  form ('/portal/hmf/posts/12') when clean links are on and '/portal/posts.php?client=hmf&post=12' otherwise. */
function clientUrl($page, $extra = []) {
    global $clientSlug;
    $qs = [];
    if ($clientSlug !== '') { $qs['client'] = $clientSlug; }
    foreach ($extra as $k => $v) {
        if ($v !== null && $v !== '') { $qs[$k] = $v; }
    }
    return portalUrl((string)$page, $qs);
}

/** JSON for window.PortalUrls (layout-top.php): the folder, whether clean links are on, the scoped client, this
 *  page's script + params, and the route map — static/js/app.js App.urls builds every link from it. */
function portalUrlsConfig(): array {
    global $clientSlug;
    $routes = [];
    foreach (portalRouteTable() as $r) $routes[] = [$r[0], $r[1], (object)($r[2] ?? []), (object)($r[3] ?? [])];
    $cur = portalCurrentRequest();
    return ['base' => basePath(), 'clean' => cleanUrlsOn(), 'ext' => (CLEAN_URLS || cleanUrlsOn()) ? '' : '.php',
            'client' => (string)$clientSlug, 'script' => $cur['script'], 'params' => (object)$cur['params'], 'routes' => $routes,
            'reserved' => portalReservedSegments()];
}

function portalUrlsScript(): string {
    return '<script>window.PortalUrls = ' . json_encode(portalUrlsConfig(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>' . "\n";
}

/**
 * Format a datetime as a short relative string ("2m ago", "yesterday", "Mar 14").
 *
 * Returns '' for null/empty/unparseable input so callers can ignore "no value yet".
 * The full timestamp is left to the caller to attach as a tooltip.
 */
function relativeTime($datetime) {
    if ($datetime === null || $datetime === '' || $datetime === '0000-00-00 00:00:00') {
        return '';
    }
    $ts = is_int($datetime) ? $datetime : strtotime((string)$datetime);
    if (!$ts) return '';

    $diff = time() - $ts;
    if ($diff < 0)        return 'just now';   // future stamps fall back gracefully
    if ($diff < 45)       return 'just now';
    if ($diff < 3600)     return max(1, (int)round($diff / 60)) . 'm ago';
    if ($diff < 86400)    return max(1, (int)round($diff / 3600)) . 'h ago';
    if ($diff < 2 * 86400) return 'yesterday';
    if ($diff < 7 * 86400) return (int)floor($diff / 86400) . 'd ago';
    if ($diff < 30 * 86400) return (int)floor($diff / (7 * 86400)) . 'w ago';

    // Older than a month — switch to absolute date
    return date(date('Y') === date('Y', $ts) ? 'M j' : 'M j, Y', $ts);
}

/**
 * Format a datetime as the long, hover-friendly absolute string.
 * Returns '' for null/unparseable input.
 */
function absoluteTime($datetime) {
    if ($datetime === null || $datetime === '' || $datetime === '0000-00-00 00:00:00') {
        return '';
    }
    $ts = is_int($datetime) ? $datetime : strtotime((string)$datetime);
    return $ts ? date('M j, Y \a\t g:i A', $ts) : '';
}

/**
 * Build the canonical client nav. Same set of links every client sees on their
 * front page, so every page can render an identical top-bar nav.
 *
 * Returns [['label','icon','url','page'], ...] or [] if unscoped.
 *   $current is one of: 'index', 'projects', 'feed', or 'module:<slug>'.
 */
function clientNavItems(PDO $pdo, $client) {
    if (!$client) return [];

    $items = [
        ['label' => 'Home',     'icon' => '🏠', 'url' => clientUrl('index.php'),    'page' => 'index'],
        ['label' => 'Projects', 'icon' => '📋', 'url' => clientUrl('projects.php'), 'page' => 'projects'],
        ['label' => 'Feed',     'icon' => '📰', 'url' => clientUrl('feed.php'),     'page' => 'feed'],
        ['label' => 'Library',  'icon' => '🖼️', 'url' => clientUrl('library.php'),  'page' => 'library'],
    ];

    $s = $pdo->prepare("
        SELECT m.slug, m.plural_label, m.icon
        FROM company_modules cm
        INNER JOIN modules m ON m.id = cm.module_id
        WHERE cm.company_id = ?
        ORDER BY cm.sort_order, m.plural_label
    ");
    $s->execute([$client['id']]);
    foreach ($s->fetchAll() as $mod) {
        if (in_array($mod['slug'] ?? '', ['emails', 'pages'], true)) continue;   // Emails / Pages have their own tabs (emails.php / pages.php), not features.php modules
        $items[] = [
            'label' => $mod['plural_label'],
            'icon'  => $mod['icon'],
            'url'   => clientUrl('features.php', ['module' => $mod['slug']]),
            'page'  => 'module:' . $mod['slug'],
        ];
    }
    return $items;
}

/**
 * Should this company see the Tires tab (assets.php?view=collections)? True when
 * the 'tires' module is enabled for it (company_modules) OR at least one tires row
 * exists, so the tab appears as soon as data does. Mirrors companyHasEmails():
 * two LIMIT 1 probes, fetch() not COUNT, cached per company id for the request.
 * The tab's label is companies.feature_label ("Tires" for Kenda) — see partials/tabbar.php.
 */
function companyHasTires(array $company, ?PDO $pdo = null): bool {
    static $cache = [];
    $cid = (int)($company['id'] ?? 0);
    if ($cid <= 0) return false;
    if (array_key_exists($cid, $cache)) return $cache[$cid];
    if ($pdo === null) { $pdo = $GLOBALS['pdo'] ?? null; }
    if (!$pdo instanceof PDO) return false;
    try {
        $s = $pdo->prepare("
            SELECT cm.company_id
              FROM company_modules cm
             INNER JOIN modules m ON m.id = cm.module_id
             WHERE cm.company_id = ? AND m.slug = 'tires'
             LIMIT 1
        ");
        $s->execute([$cid]);
        if ($s->fetch()) return $cache[$cid] = true;
        $s = $pdo->prepare("SELECT id FROM tires WHERE company_id = ? LIMIT 1");
        $s->execute([$cid]);
        return $cache[$cid] = (bool)$s->fetch();
    } catch (Throwable $e) {
        error_log('companyHasTires failed: ' . $e->getMessage());
        return $cache[$cid] = false;
    }
}

/**
 * True when the tires MODULE is switched on for the company (company_modules) — the condition add-feature.php
 * ("New tire") requires. companyHasTires() is wider (module on OR any tire rows) and decides the Tires tab;
 * this one decides where "New tire" is offered (+ New menu, the Tires list).
 */
if (!function_exists('companyTiresModuleOn')) {
    function companyTiresModuleOn(array $company, ?PDO $pdo = null): bool {
        static $cache = [];
        $cid = (int)($company['id'] ?? 0);
        if ($cid <= 0) return false;
        if (array_key_exists($cid, $cache)) return $cache[$cid];
        if ($pdo === null) { $pdo = $GLOBALS['pdo'] ?? null; }
        if (!$pdo instanceof PDO) return false;
        try {
            $s = $pdo->prepare("SELECT 1 FROM company_modules cm INNER JOIN modules m ON m.id = cm.module_id
                                 WHERE cm.company_id = ? AND m.slug = 'tires' LIMIT 1");
            $s->execute([$cid]);
            return $cache[$cid] = (bool)$s->fetchColumn();
        } catch (Throwable $e) {
            error_log('companyTiresModuleOn failed: ' . $e->getMessage());
            return $cache[$cid] = false;
        }
    }
}

/** The client's word for its tire content ("Tires" unless companies.feature_label says otherwise) — tab, titles, copy. */
if (!function_exists('tiresLabel')) {
    function tiresLabel(?array $company): string {
        $l = trim((string)($company['feature_label'] ?? ''));
        return $l !== '' ? $l : 'Tires';
    }
}

/**
 * Render the page chrome for a client page: the large-title nav bar plus the
 * role-aware tab bar (partials/navbar.php + partials/tabbar.php).
 *
 * Kept as the single call every existing page already makes, so the whole
 * site moved to the new shell at once. $items (from clientNavItems()) is only
 * used to look up a module label; $current is the legacy page key
 * ('index', 'feed', 'library', 'projects', 'module:<slug>') and is mapped to a
 * tab by appTabForPage(). $opts are passed through to renderAppChrome()
 * ('title', 'subtitle', 'back', 'trailing', 'links', 'wide', 'active', 'tabs').
 */
function renderClientNav(array $items, $current = '', array $opts = []) {
    global $client;
    if (!isset($opts['active'])) { $opts['active'] = appTabForPage((string)$current); }
    if (!isset($opts['width'])) {
        // Match each legacy page's own content column so the nav edges line up.
        $widths = ['index' => '900px', 'feed' => '680px', 'library' => '1200px', 'projects' => '760px'];
        $opts['width'] = $widths[$current] ?? (strpos((string)$current, 'module:') === 0 ? '1100px' : null);
    }
    $title = isset($opts['title']) ? (string)$opts['title'] : appPageTitle((string)$current, $items, $client);
    unset($opts['title']);
    return renderAppChrome($title, $opts);
}

/** Map a legacy page key to a tab id ('home'|'assets'|'posts'|'projects'|'manage'|null). */
function appTabForPage(string $current) {
    if ($current === 'index')    return 'home';
    if ($current === 'feed')     return 'posts';
    if ($current === 'library')  return 'assets';
    if (strpos($current, 'module:') === 0) return 'assets';
    if ($current === 'projects') return 'projects';
    if ($current === 'admin' || $current === 'studio' || $current === 'manage') return 'manage';
    return null;
}

/** Default large title for a legacy page key. */
function appPageTitle(string $current, array $items, $client): string {
    switch ($current) {
        case 'index':    return $client ? (string)$client['name'] : 'Dashboard';
        case 'feed':     return 'Posts';
        case 'library':  return 'Assets';
        case 'projects': return 'Projects';
        case 'admin':    return 'Manage';
    }
    foreach ($items as $it) {
        if (($it['page'] ?? '') === $current && !empty($it['label'])) return (string)$it['label'];
    }
    return $client ? (string)$client['name'] : 'Joust';
}

/** Produce a human-friendly label for a tire_images row (admin-set display_name preferred,
 *  otherwise the existing caption, otherwise "image #<id>"). Used in activity summaries
 *  so the feed reads "Comment on Pathfinder hero" rather than "Comment on image #42". */
function imageDisplayLabel($img) {
    if (!empty($img['display_name'])) return trim((string)$img['display_name']);
    if (!empty($img['caption']))      return trim((string)$img['caption']);
    return 'image #' . (int)($img['id'] ?? 0);
}

/** Same idea for a post row — prefers the admin-set name, then a clipped caption,
 *  then the bare "post #N" fallback. Keep the clip short so activity rows stay scannable. */
function postDisplayLabel($post) {
    if (!empty($post['name']))    return trim((string)$post['name']);
    if (!empty($post['caption'])) return mb_strimwidth(trim((string)$post['caption']), 0, 60, '…');
    return 'post #' . (int)($post['id'] ?? 0);
}

/** Does posts.name exist yet? Cached for the request. */
function hasPostsNameColumn(PDO $pdo) {
    static $cached = null;
    if ($cached !== null) return $cached;
    $s = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'name'
    ");
    $s->execute();
    return $cached = (int)$s->fetchColumn() > 0;
}

/** Does posts.posted exist yet? (migrate.php may not have run.) Cached for the request.
 *  The single shared copy — pages must not redeclare it. */
if (!function_exists('hasPostedColumn')) {
    function hasPostedColumn(PDO $pdo) {
        static $cached = null;
        if ($cached !== null) return $cached;
        $s = $pdo->prepare("
            SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'posts'
              AND COLUMN_NAME = 'posted'
        ");
        $s->execute();
        return $cached = (int)$s->fetchColumn() > 0;
    }
}

/** Most media (images + videos) one post may carry — a carousel. The one number every create /
 *  edit path (add-post.php, batch-process.php, the pool helpers, the post-detail carousel) and the
 *  JS config (StudioConfig.maxImages / PostsConfig.maxMedia) use. */
if (!defined('POST_MAX_MEDIA')) { define('POST_MAX_MEDIA', 20); }

/** Does posts.status accept 'draft' yet? (migrate.php step 35.) Cached for the request. Before the
 *  migration every create path falls back to 'pending' and the Drafts segment is not offered. */
if (!function_exists('postsHaveDraft')) {
    function postsHaveDraft(PDO $pdo): bool {
        static $cached = null;
        if ($cached !== null) return $cached;
        try {
            $s = $pdo->prepare("
                SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'status'
            ");
            $s->execute();
            return $cached = strpos(strtolower((string)$s->fetchColumn()), "'draft'") !== false;
        } catch (Throwable $e) {
            return $cached = false;
        }
    }
}

/** SQL condition (alias p) for the posts the CLIENT seat may see: never drafts (Joust is still building them).
 *  Denied posts are the client's own "Sent back" list (sentback-lib.php: what it marked Needs changes, read-only
 *  until it approves instead or comments). Callers add it only for non-admins. */
if (!function_exists('postsClientVisibleSql')) {
    function postsClientVisibleSql(string $alias = 'p'): string {
        $a = $alias !== '' ? $alias . '.' : '';
        return "{$a}status IN ('pending','approved','denied')";
    }
}

/**
 * Status rules of the full edit forms (add-email.php / add-page.php) — the same transitions as the
 * sheets (email-status.php / page-status.php): a form routes work, it never decides for the client.
 *   reviewFormStatusOptions($current)  the Status choices: Draft · To Review, plus "keep" for a row the
 *                                      client already decided (Approved / Needs changes) — so editing an
 *                                      approved item keeps it approved (posts' "keep" rule, post-compose.php)
 *   reviewFormStatusError($old, $new, $live, $noun)  '' when the save is allowed, else the message
 * Approving (and Needs changes) stays the client's — or the sheet's ⋯ "Approve for client…" with its confirm.
 */
if (!function_exists('reviewFormStatusOptions')) {
    function reviewFormStatusOptions(string $current = ''): array {
        $keep = [];
        if ($current === 'approved') $keep['approved'] = 'Approved — unchanged';
        elseif ($current === 'denied') $keep['denied'] = 'Needs changes — unchanged';
        return $keep + ['draft' => 'Draft', 'pending' => 'To Review'];
    }
}
if (!function_exists('reviewFormStatusHelp')) {
    /** The help line under the form's Status select, for the row's current status ('' = new). Points at
     *  "Approve for client…" only where the sheet's ⋯ menu has it (To Review / Needs changes). */
    function reviewFormStatusHelp(string $current, string $noun): string {
        switch ($current) {
            case 'pending':  return "The client approves. If they approved this {$noun} outside the portal, Approve for client… is in the {$noun}’s ⋯ menu.";
            case 'denied':   return "The client asked for changes. Pick To Review to send it back to them once it’s fixed.";
            case 'approved': return "The client approved this {$noun}. Saving keeps it approved; To Review sends it back to them.";
            default:         return "The client approves. Send it for review when it’s ready.";
        }
    }
}
if (!function_exists('reviewFormStatusError')) {
    function reviewFormStatusError(string $old, string $new, bool $live, string $noun): string {
        if (!isset(reviewFormStatusOptions($old)[$new])) {
            if ($new === 'approved') return "Only the client approves. If they approved this {$noun} outside the portal, use Approve for client… in the {$noun}'s ⋯ menu.";
            if ($new === 'denied')   return "Needs changes is the client's call. Use Needs changes… in the {$noun}'s ⋯ menu to note what they asked for.";
            return 'Unknown status.';
        }
        if ($live && $new !== 'approved') return "Only an approved {$noun} can be marked live.";
        return '';
    }
}

/** Presentational only: is this a Scheduled post (posted = 1) whose scheduled_date fell on a
 *  day strictly before today (server local date)? Compared on the date, not the datetime, so a
 *  post scheduled for later today is NOT past. Pending/approved posts and null dates never are. */
if (!function_exists('postIsPast')) {
    function postIsPast(array $post): bool {
        if (empty($post['posted'])) return false;
        $raw = trim((string)($post['scheduled_date'] ?? ''));
        if ($raw === '') return false;
        $ts = strtotime($raw);
        if ($ts === false) return false;
        return date('Y-m-d', $ts) < date('Y-m-d');
    }
}

/** Sanitize a display_name into a safe filename stem (no extension).
 *  Strips path separators, collapses whitespace + non-name chars to dashes,
 *  trims leading/trailing junk, caps at 80 chars. Returns '' for blank input. */
function safeFilenameStem($name) {
    $name = trim((string)$name);
    if ($name === '') return '';
    // Drop any extension the user typed — we always re-attach the real one.
    $name = preg_replace('/\.(jpe?g|png|gif|webp)$/i', '', $name);
    $name = preg_replace('/[^A-Za-z0-9._\- ]+/', '-', $name);
    $name = preg_replace('/[\s_]+/', '-', $name);
    $name = trim(preg_replace('/-+/', '-', $name), '-_.');
    return mb_substr($name, 0, 80);
}

/** Cheap check for whether activity_log exists yet (migrate.php may not have run on this deploy). */
function hasActivityLog(PDO $pdo) {
    static $cached = null;
    if ($cached !== null) return $cached;
    $s = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_log'
    ");
    $s->execute();
    return $cached = (int)$s->fetchColumn() > 0;
}

/** Does posts.post_type exist yet? Cached for the request. */
function hasPostTypeColumn(PDO $pdo) {
    static $cached = null;
    if ($cached !== null) return $cached;
    $s = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'post_type'
    ");
    $s->execute();
    return $cached = (int)$s->fetchColumn() > 0;
}

/** Allowed values for posts.post_type — keep in sync with the ENUM in migrate.php. */
function allowedPostTypes() {
    return ['post', 'story', 'reel'];
}

/** Human label for a post_type value (e.g. 'reel' -> 'Reel'). */
function postTypeLabel($t) {
    $t = strtolower((string)$t);
    return in_array($t, allowedPostTypes(), true) ? ucfirst($t) : 'Post';
}

/** Same idea for post_images.media_type — degrades gracefully if migration hasn't run. */
function hasMediaTypeColumn(PDO $pdo) {
    static $cached = null;
    if ($cached !== null) return $cached;
    $s = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'post_images' AND COLUMN_NAME = 'media_type'
    ");
    $s->execute();
    return $cached = (int)$s->fetchColumn() > 0;
}

/**
 * Allowed media extensions for uploads (spec §6).
 * .mov (QuickTime) is accepted and kept as-is: it plays natively in Safari /
 * iOS; other browsers get the "Open video / Download" card from App.video.
 * Video-ness for library_images and tire_images (no media_type column) is
 * decided by extension through isVideoExt().
 */
function imageExts() { return ['jpg', 'jpeg', 'png', 'gif', 'webp']; }
function videoExts() { return ['mp4', 'webm', 'mov']; }

/** True if the given file extension is one of our supported video formats. */
function isVideoExt($ext) {
    return in_array(strtolower((string)$ext), videoExts(), true);
}

/** Returns 'video' or 'image' based on the URL's extension. */
function mediaTypeFromUrl($url) {
    $path = parse_url((string)$url, PHP_URL_PATH);
    $ext  = strtolower(pathinfo($path !== null && $path !== false ? $path : (string)$url, PATHINFO_EXTENSION));
    return isVideoExt($ext) ? 'video' : 'image';
}

if (!function_exists('videoMime')) {
    /** MIME type for a <source type> by extension: mp4 → video/mp4, webm → video/webm, mov → video/quicktime. */
    function videoMime(string $ext): string {
        $ext = strtolower(trim($ext));
        if ($ext === 'webm') return 'video/webm';
        if ($ext === 'mov')  return 'video/quicktime';
        return 'video/mp4'; // mp4 / unknown
    }
}

/** Legacy name — same table as videoMime(). */
function videoMimeForExt($ext) {
    return videoMime((string)$ext);
}

if (!function_exists('videoFileLooksValid')) {
    /**
     * Container sniff for an uploaded video. $ext is the extension the file
     * will be stored under (mp4 / webm / mov; the upload's tmp_name has none) —
     * the container must agree with it:
     *   webm      → EBML magic 1A 45 DF A3 at offset 0.
     *   mp4 / mov → an ISO-BMFF/QuickTime `ftyp` box: big-endian box size ≥ 8
     *               and a known major brand (isom, iso2, iso5, iso6, mp41, mp42,
     *               avc1, "qt  ", "M4V ", mp71, dash). A file that starts with
     *               `ftyp` but fails that is rejected outright (no finfo rescue).
     *               Legacy QuickTime layouts without a leading ftyp (wide/mdat/
     *               moov first) may still pass when finfo says
     *               video/mp4 | video/quicktime | video/x-m4v.
     * Anything else (other video/* MIMEs, other extensions) → false.
     */
    function videoFileLooksValid(string $path, string $ext = ''): bool {
        if (!is_file($path) || filesize($path) === 0) return false;
        $h = (string)@file_get_contents($path, false, null, 0, 64);
        if (strlen($h) < 12) return false;
        $ext = strtolower(trim($ext));
        if ($ext === '') $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($ext, ['mp4', 'webm', 'mov'], true)) return false;

        if ($ext === 'webm') {
            return strncmp($h, "\x1A\x45\xDF\xA3", 4) === 0;                          // EBML (WebM / Matroska)
        }
        if (strncmp($h, "\x1A\x45\xDF\xA3", 4) === 0) return false;                  // EBML under an mp4/mov name
        $size = unpack('N', substr($h, 0, 4))[1];
        if (substr($h, 4, 4) === 'ftyp') {
            $brands = ['isom', 'iso2', 'iso5', 'iso6', 'mp41', 'mp42', 'avc1', 'qt  ', 'M4V ', 'mp71', 'dash'];
            return $size >= 8 && in_array(substr($h, 8, 4), $brands, true);
        }
        if (function_exists('finfo_open')) {
            $f = @finfo_open(FILEINFO_MIME_TYPE);
            if ($f) {
                $mime = (string)@finfo_file($f, $path);
                finfo_close($f);
                return in_array($mime, ['video/mp4', 'video/quicktime', 'video/x-m4v'], true);
            }
        }
        return false;
    }
}

/**
 * Library gallery — reads image files straight off disk from a folder Lance
 * drops files into by hand (Drive/FTP), one folder per brand, keyed on the
 * company's slug: media/library/{slug}/. That folder is a *sibling* of this
 * app (http/media/ next to http/portal/), not inside it.
 */

/** Filesystem path to a brand's library folder. */
function libraryDir($slug) {
    return __DIR__ . '/../media/library/' . $slug;
}

/**
 * media/library/.htaccess = the shared media text (media-lib.php mediaHtaccessText(): static files only, every
 * directive but `Options -Indexes` inside <IfModule>, 7-day caching for the originals); each brand's .thumbs/
 * carries the 1-year immutable text (preview-lib.php). Written when missing / older than ours, never over a file
 * that is not ours. Once per request; called by the Library page sync, Library uploads, the preview job and
 * Assets → Repair server rules. Returns mediaEnsureHtaccess()'s reply (action 'no-dir' when there is no library yet).
 */
function ensureLibraryMediaHtaccess(): array {
    static $r = null;
    if ($r !== null) return $r;
    $root = dirname(libraryDir('x'));
    if (!is_dir($root)) return ['action' => 'no-dir', 'file' => $root . '/.htaccess', 'from' => 0, 'version' => 0];
    return $r = mediaEnsureHtaccess($root, 'helpers.php');
}

/** Public URL for a file inside a brand's library folder. Root-relative —
 *  assumes media/ is served from the same document root as this app. */
function libraryFileUrl($slug, $filename) {
    return '/media/library/' . rawurlencode($slug) . '/' . rawurlencode($filename);
}

/** List media filenames (images + videos, spec §6) sitting directly in a
 *  brand's library folder, natural-sorted. Skips dotfiles (.DS_Store etc.),
 *  subfolders, anything that isn't a recognized media extension, and the
 *  transcoded .mp4 twin of a .mov (surfaced through videoTwinUrl() instead). */
function scanLibraryDir($dir) {
    if (!is_dir($dir)) return [];
    $exts = array_merge(imageExts(), videoExts());
    $out = [];
    $names = scandir($dir);
    $set = array_flip($names);
    foreach ($names as $f) {
        if ($f === '.' || $f === '..' || strpos($f, '.') === 0) continue;
        if (!is_file($dir . '/' . $f)) continue;
        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
        if (!in_array($ext, $exts, true)) continue;
        // X.mp4 next to X.mov is the transcoded twin videoTwinUrl() serves as the second <source>, not its own asset.
        if ($ext === 'mp4' && (isset($set[substr($f, 0, -3) . 'mov']) || isset($set[substr($f, 0, -3) . 'MOV']))) continue;
        $out[] = $f;
    }
    natcasesort($out);
    return array_values($out);
}

/** Does library_images exist yet? (migrate.php may not have run) */
function hasLibraryImagesTable(PDO $pdo) {
    static $cached = null;
    if ($cached !== null) return $cached;
    $s = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'library_images'
    ");
    $s->execute();
    return $cached = (int)$s->fetchColumn() > 0;
}

/**
 * Scan a brand's library folder, register any not-yet-seen files as new
 * 'pending' rows, then return the library_images rows for files that are
 * still actually present on disk (a file removed from the folder just
 * stops showing up — its decision history stays in the table quietly).
 * Auto-creates the folder if it's missing so there's always somewhere to
 * drop files into.
 */
function syncLibraryImages(PDO $pdo, $companyId, $slug) {
    if (!hasLibraryImagesTable($pdo)) return [];
    $dir = libraryDir($slug);
    if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
    ensureLibraryMediaHtaccess();   // FTP / Drive drops land here: static only + caching
    $onDisk = scanLibraryDir($dir);

    if ($onDisk) {
        $ins = $pdo->prepare("
            INSERT IGNORE INTO library_images (company_id, filename, status)
            VALUES (?, ?, 'pending')
        ");
        foreach ($onDisk as $f) {
            $ins->execute([$companyId, $f]);
            // a new file dropped in (FTP / Drive) is sent for review: the client's "Ready for your review" email hears of it
            if ($ins->rowCount() === 1) {
                $newId = (int)$pdo->lastInsertId();
                if ($newId > 0) logActivity($pdo, (int)$companyId, 'library_image', $newId, 'uploaded', 'admin', 'New image in Library for review', null, newBatchId());
            }
        }
    }

    $sel = $pdo->prepare("
        SELECT id, filename, status, created_at, updated_at
        FROM library_images
        WHERE company_id = ?
        ORDER BY filename ASC
    ");
    $sel->execute([$companyId]);
    $rows = $sel->fetchAll();

    $onDiskSet = array_flip($onDisk);
    return array_values(array_filter($rows, function ($r) use ($onDiskSet) {
        return isset($onDiskSet[$r['filename']]);
    }));
}

/**
 * Insert one row into activity_log. Swallows any exception — a logging
 * failure must never break the user-facing mutation. Returns the new row id (0 on failure).
 *
 * Once migrate.php 37 ran it also records the named author (author_user_id: the signed-in admin's
 * admin_users row for actor 'admin', or the one activityWithContext() names — a Slack reply) and the
 * internal flag (activityWithContext(['internal' => 1])), then hands the row to notifyOnActivity()
 * (notify-lib.php), which decides whether Slack hears about it.
 */
function logActivity(PDO $pdo, $companyId, $entityType, $entityId,
                     $action, $actor, $summary,
                     $detail = null, $batchId = null) {
    try {
        $ctx      = $GLOBALS['__activityCtx'] ?? [];
        $named    = function_exists('activityHasNotifyCols') && activityHasNotifyCols($pdo);
        $author   = null;
        $internal = 0;
        if ($named) {
            $author = array_key_exists('author_user_id', $ctx)
                ? ($ctx['author_user_id'] !== null ? (int)$ctx['author_user_id'] : null)
                : ($actor === 'admin' && function_exists('currentAdminUserId') ? currentAdminUserId($pdo) : null);
            $internal = !empty($ctx['internal']) ? 1 : 0;
            // The signed-in client contact behind a client row (migrate.php 44): "Jane (Kenda Tires)" in Slack / admin.
            $contactCol = function_exists('activityHasContactCol') && activityHasContactCol($pdo);
            $contact = null;
            if ($contactCol && $actor === 'client') {
                $contact = array_key_exists('client_contact_id', $ctx)
                    ? ($ctx['client_contact_id'] !== null ? (int)$ctx['client_contact_id'] : null)
                    : activityCurrentClientContactId($pdo, (int)$companyId);
            }
            $stmt = $pdo->prepare("
                INSERT INTO activity_log
                    (company_id, entity_type, entity_id, action, actor, author_user_id, internal, batch_id, summary, detail"
                    . ($contactCol ? ", client_contact_id" : "") . ")
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?" . ($contactCol ? ", ?" : "") . ")
            ");
            $vals = [
                (int)$companyId, $entityType, (int)$entityId, $action,
                $actor, $author, $internal, $batchId, mb_substr((string)$summary, 0, 500), $detail,
            ];
            if ($contactCol) $vals[] = $contact;
            $stmt->execute($vals);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO activity_log
                    (company_id, entity_type, entity_id, action, actor, batch_id, summary, detail)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                (int)$companyId, $entityType, (int)$entityId, $action,
                $actor, $batchId, mb_substr((string)$summary, 0, 500), $detail,
            ]);
        }
        $id = (int)$pdo->lastInsertId();
        // The endpoints hand the new comment's id back (…'comment_id'): a just-sent bubble can be edited in place.
        if ($action === 'commented' && $id > 0) $GLOBALS['__lastCommentId'] = $id;
    } catch (Throwable $e) {
        error_log('logActivity failed: ' . $e->getMessage());
        return 0;
    }
    if ($id > 0 && function_exists('notifyOnActivity')) {
        notifyOnActivity($pdo, $id, [
            'company_id' => (int)$companyId, 'entity_type' => (string)$entityType, 'entity_id' => (int)$entityId,
            'action' => (string)$action, 'actor' => (string)$actor, 'batch_id' => $batchId, 'detail' => $detail,
            'internal' => $internal,
        ]);
    }
    return $id;
}

/** 16-hex-char id used to group multi-field edits in one feed line. */
function newBatchId() {
    return bin2hex(random_bytes(8));
}

/** Actor for activity rows. The seat is decided by the session, never by the
 *  request: a non-admin session is always 'client' (POST['actor'] is ignored, so
 *  the feed cannot be spoofed). The admin may pass actor=client|admin (Studio's
 *  "reply as client"); anything else → 'admin'. */
function actorFromPost() {
    if (function_exists('currentAdmin') && currentAdmin()) {
        $a = $_POST['actor'] ?? 'admin';
        return in_array($a, ['client', 'admin'], true) ? $a : 'admin';
    }
    return 'client';
}

/** Client slug sent with a state-changing request (POST `client`, falling back
 *  to the ?client= scope), sanitised to [a-z0-9-]; '' when absent. */
if (!function_exists('postedClientSlug')) {
    function postedClientSlug(): string {
        $raw = $_POST['client'] ?? $_GET['client'] ?? '';
        if (!is_string($raw)) return '';
        return preg_replace('/[^a-z0-9\-]/', '', strtolower(trim($raw)));
    }
}

/** Tenant scoping for the client seat. Admin sessions always pass. A non-admin
 *  request passes only when its signed-in client session (client-auth-lib.php) belongs to
 *  $companyId — never on a posted slug alone. Callers answer 403 on false. */
if (!function_exists('clientOwnsCompany')) {
    function clientOwnsCompany(PDO $pdo, int $companyId): bool {
        if (function_exists('currentAdmin') && currentAdmin()) return true;
        if ($companyId <= 0) return false;
        $sess = currentClientSession($pdo);
        return $sess !== null && (int)$sess['company_id'] === $companyId;
    }
}

/** Refuse cross-site requests on state-changing endpoints. Uses the browser's
 *  Sec-Fetch-Site header only when present (absent = older client = allow);
 *  same-origin / same-site / none pass, anything else gets a JSON 403. */
if (!function_exists('requireSameSiteFetch')) {
    function requireSameSiteFetch(): void {
        $sfs = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
        if ($sfs === '') return;
        if (in_array(strtolower(trim($sfs)), ['same-origin', 'same-site', 'none'], true)) return;
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Cross-site request refused']);
        exit;
    }
}

// uploadsPathOrNull() — realpath containment of 'uploads/<file>' — lives in media-lib.php (the
// session-free preview.php needs it too).
require_once __DIR__ . '/media-lib.php';

/**
 * Fetch the full comment thread for one entity, oldest → newest.
 * Each row has actor, detail (the message text), and created_at.
 * Used to render chat-style comment history on posts and tire images.
 */
function commentThread(PDO $pdo, $entityType, $entityId) {
    // author_user_id / internal (notify-lib.php): named Joust authors; internal notes only for the admin seat
    $stmt = $pdo->prepare("
        SELECT actor, detail, created_at" . activityAuthorCols($pdo) . commentSelectCols($pdo) . "
          FROM activity_log
         WHERE entity_type = ?
           AND entity_id = ?
           AND action = 'commented'
           AND " . commentThreadWhere($pdo) . activityVisibleSql($pdo) . "
         ORDER BY created_at ASC, id ASC
    ");
    $stmt->execute([$entityType, (int)$entityId]);
    return $stmt->fetchAll();
}

/** Render the chat-thread HTML for one entity. Empty string if no messages. */
function renderCommentThread(PDO $pdo, $entityType, $entityId) {
    $msgs = commentThread($pdo, $entityType, $entityId);
    if (!$msgs) return '';
    $h = function ($s) {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $out = '<div class="comment-thread">';
    foreach ($msgs as $m) {
        if (trim((string)$m['detail']) === '') continue;   // a deleted comment (comment-edit-lib.php)
        $actor = $m['actor'] ?: 'unknown';
        $rel   = relativeTime($m['created_at']);
        $abs   = absoluteTime($m['created_at']);
        $out .= '<div class="comment-msg comment-msg-' . $h($actor) . '">'
              . '<div class="comment-msg-head">'
              . '<span class="comment-msg-actor">' . $h($actor) . '</span>'
              . '<span class="comment-msg-time" title="' . $h($abs) . '">' . $h($rel) . '</span>'
              . '</div>'
              . '<div class="comment-msg-body">' . nl2br($h($m['detail'])) . '</div>'
              . '</div>';
    }
    $out .= '</div>';
    return $out;
}

/**
 * Latest 'commented' timestamp per entity, keyed by entity_id.
 * Used to prefix client_comment displays with a date.
 */
function latestCommentDates(PDO $pdo, $entityType, array $entityIds) {
    if (!$entityIds) return [];
    $entityIds = array_values(array_unique(array_map('intval', $entityIds)));
    $placeholders = implode(',', array_fill(0, count($entityIds), '?'));
    $stmt = $pdo->prepare("
        SELECT entity_id, MAX(created_at) AS last_at
          FROM activity_log
         WHERE entity_type = ? AND action = 'commented'
           AND entity_id IN ($placeholders)" . activityVisibleSql($pdo) . "
         GROUP BY entity_id
    ");
    $stmt->execute(array_merge([$entityType], $entityIds));
    $out = [];
    foreach ($stmt as $row) { $out[(int)$row['entity_id']] = $row['last_at']; }
    return $out;
}

/**
 * Number of comments per entity (the rows commentThread() would return), keyed
 * by entity_id — ONE grouped query for a whole page of tiles (assets.php badges).
 * Ids without a comment are simply absent.
 */
function commentCounts(PDO $pdo, $entityType, array $entityIds) {
    if (!$entityIds) return [];
    $entityIds = array_values(array_unique(array_map('intval', $entityIds)));
    $placeholders = implode(',', array_fill(0, count($entityIds), '?'));
    $stmt = $pdo->prepare("
        SELECT entity_id, COUNT(*) AS n
          FROM activity_log
         WHERE entity_type = ? AND action = 'commented'
           AND detail IS NOT NULL AND detail <> ''
           AND entity_id IN ($placeholders)" . activityVisibleSql($pdo) . "
         GROUP BY entity_id
    ");
    $stmt->execute(array_merge([$entityType], $entityIds));
    $out = [];
    foreach ($stmt->fetchAll() as $row) { $out[(int)$row['entity_id']] = (int)$row['n']; }
    return $out;
}

/**
 * Pull recent activity for the feed panel. If $companyId is null, return
 * cross-client. Rows sharing a batch_id are returned grouped (one entry
 * with `actions` array) so the UI can collapse them.
 */
function recentActivity(PDO $pdo, $companyId = null, $limit = 20) {
    $sql = "
        SELECT a.id, a.company_id, a.entity_type, a.entity_id, a.action, a.actor,
               a.batch_id, a.summary, a.detail, a.created_at" . activityAuthorCols($pdo, 'a') . ",
               c.name AS company_name, c.slug AS company_slug, c.logo_url AS company_logo_url
          FROM activity_log a
          LEFT JOIN companies c ON c.id = a.company_id
    ";
    $params = [];
    if ($companyId) {
        $sql .= " WHERE a.company_id = ? ";
        $params[] = (int)$companyId;
    }
    // Internal notes (notify-lib.php) never reach the client seat's feed.
    $vis = activityVisibleSql($pdo, 'a');
    if ($vis !== '') $sql .= ($companyId ? '' : ' WHERE 1 = 1 ') . $vis . ' ';
    $sql .= " ORDER BY a.created_at DESC LIMIT " . (int)max(1, $limit * 3);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Collapse rows that share a non-null batch_id into one entry.
    $grouped = [];
    $byBatch = [];
    foreach ($rows as $r) {
        // a deleted comment (comment-edit-lib.php: detail emptied) is gone from every feed
        if ($r['action'] === 'commented' && trim((string)($r['detail'] ?? '')) === '') continue;
        if ($r['batch_id']) {
            $key = $r['batch_id'];
            if (!isset($byBatch[$key])) {
                $byBatch[$key] = [
                    'company_id'   => $r['company_id'],
                    'company_name' => $r['company_name'],
                    'company_slug' => $r['company_slug'],
                    'company_logo_url' => $r['company_logo_url'] ?? '',
                    'entity_type'  => $r['entity_type'],
                    'entity_id'    => $r['entity_id'],
                    'actor'        => $r['actor'],
                    'author_user_id' => $r['author_user_id'] ?? null,
                    'client_contact_id' => $r['client_contact_id'] ?? null,
                    'internal'     => (int)($r['internal'] ?? 0),
                    'created_at'   => $r['created_at'],
                    'batch_id'     => $r['batch_id'],
                    'actions'      => [],
                    'summaries'    => [],
                    'details'      => [],
                ];
                $grouped[] =& $byBatch[$key];
            }
            $byBatch[$key]['actions'][]   = $r['action'];
            $byBatch[$key]['summaries'][] = $r['summary'];
            if ($r['detail'] !== null && $r['detail'] !== '') {
                $byBatch[$key]['details'][] = ['action' => $r['action'], 'text' => $r['detail']];
            }
            // earliest created_at within batch (rows are DESC, so the last wins)
            $byBatch[$key]['created_at'] = $r['created_at'];
        } else {
            $grouped[] = [
                'company_id'   => $r['company_id'],
                'company_name' => $r['company_name'],
                'company_slug' => $r['company_slug'],
                'company_logo_url' => $r['company_logo_url'] ?? '',
                'entity_type'  => $r['entity_type'],
                'entity_id'    => $r['entity_id'],
                'actor'        => $r['actor'],
                'author_user_id' => $r['author_user_id'] ?? null,
                'client_contact_id' => $r['client_contact_id'] ?? null,
                'internal'     => (int)($r['internal'] ?? 0),
                'created_at'   => $r['created_at'],
                'batch_id'     => null,
                'actions'      => [$r['action']],
                'summaries'    => [$r['summary']],
                'details'      => ($r['detail'] !== null && $r['detail'] !== '')
                                  ? [['action' => $r['action'], 'text' => $r['detail']]]
                                  : [],
            ];
        }
    }
    unset($byBatch);

    // Sort by most-recent created_at within the grouped collection and trim to $limit
    usort($grouped, function ($a, $b) {
        return strcmp($b['created_at'], $a['created_at']);
    });
    $grouped = array_slice($grouped, 0, $limit);

    // -------------------------------------------------------------------
    // Enrich tire / tire_image rows so activityDeepLink() can deep-link to the
    // exact item (and image anchor) instead of dumping the user on a gallery.
    // Two batched lookups — only fire when we actually have rows that need them.
    // -------------------------------------------------------------------
    $imageIds   = [];
    $tireIds    = [];
    $postIds    = [];
    $libImgIds  = [];
    $taskIds    = [];
    $emailIds   = [];
    $flowIds    = [];
    $seriesIds  = [];
    $pageIds    = [];
    foreach ($grouped as $g) {
        if ($g['entity_type'] === 'tire_image')    { $imageIds[]  = (int)$g['entity_id']; }
        if ($g['entity_type'] === 'tire')          { $tireIds[]   = (int)$g['entity_id']; }
        if ($g['entity_type'] === 'post')          { $postIds[]   = (int)$g['entity_id']; }
        if ($g['entity_type'] === 'library_image') { $libImgIds[] = (int)$g['entity_id']; }
        if ($g['entity_type'] === 'task')          { $taskIds[]   = (int)$g['entity_id']; }
        if ($g['entity_type'] === 'email')         { $emailIds[]  = (int)$g['entity_id']; }
        if ($g['entity_type'] === 'email_flow')    { $flowIds[]   = (int)$g['entity_id']; }
        if ($g['entity_type'] === 'tire_series')   { $seriesIds[] = (int)$g['entity_id']; }
        if ($g['entity_type'] === 'page')          { $pageIds[]   = (int)$g['entity_id']; }
    }
    $withSeries = function_exists('hasTireSeries') && hasTireSeries($pdo);
    $imageMeta = [];
    if ($imageIds) {
        $imageIds = array_values(array_unique($imageIds));
        $ph = implode(',', array_fill(0, count($imageIds), '?'));
        // Pull display_name only if the column exists (backwards-compatible with pre-migrate dbs).
        static $hasDisplayName = null;
        if ($hasDisplayName === null) {
            $hasDisplayName = $pdo->query("SHOW COLUMNS FROM tire_images LIKE 'display_name'")->rowCount() > 0;
        }
        $nameSel   = $hasDisplayName ? 'ti.display_name' : "'' AS display_name";
        $seriesSel = $withSeries ? 'ti.series_id' : 'NULL AS series_id';
        $s = $pdo->prepare("
            SELECT ti.id AS image_id, ti.tire_id, ti.caption, {$nameSel}, {$seriesSel},
                   t.name AS tire_name, m.slug AS module_slug
              FROM tire_images ti
              INNER JOIN tires t ON t.id = ti.tire_id
              INNER JOIN modules m ON m.id = t.module_id
             WHERE ti.id IN ($ph)
        ");
        $s->execute($imageIds);
        foreach ($s->fetchAll() as $r) {
            $sid = isset($r['series_id']) && $r['series_id'] !== null ? (int)$r['series_id'] : 0;
            $imageMeta[(int)$r['image_id']] = [
                'tire_id'      => (int)$r['tire_id'],
                'tire_name'    => (string)($r['tire_name'] ?? ''),
                'module_slug'  => $r['module_slug'],
                'display_name' => $r['display_name'] ?? '',
                'caption'      => $r['caption'] ?? '',
                'series_id'    => $sid,
                'series_name'  => '',
            ];
            if ($sid > 0) { $seriesIds[] = $sid; }
        }
    }
    $seriesMeta = [];
    if ($seriesIds && $withSeries) {
        $seriesIds = array_values(array_unique($seriesIds));
        $ph = implode(',', array_fill(0, count($seriesIds), '?'));
        try {
            $s = $pdo->prepare("
                SELECT s.id, s.name, s.tire_id, t.name AS tire_name, m.slug AS module_slug
                  FROM tire_series s
                  INNER JOIN tires t ON t.id = s.tire_id
                  INNER JOIN modules m ON m.id = t.module_id
                 WHERE s.id IN ($ph)
            ");
            $s->execute($seriesIds);
            foreach ($s->fetchAll() as $r) {
                $seriesMeta[(int)$r['id']] = [
                    'name'        => (string)($r['name'] ?? ''),
                    'tire_id'     => (int)$r['tire_id'],
                    'tire_name'   => (string)($r['tire_name'] ?? ''),
                    'module_slug' => $r['module_slug'] ?? 'tires',
                ];
            }
        } catch (Throwable $e) {
            $seriesMeta = [];
        }
        foreach ($imageMeta as &$im) {
            if ($im['series_id'] > 0 && isset($seriesMeta[$im['series_id']])) {
                $im['series_name'] = $seriesMeta[$im['series_id']]['name'];
            }
        }
        unset($im);
    }
    $tireMeta = [];
    if ($tireIds) {
        $tireIds = array_values(array_unique($tireIds));
        $ph = implode(',', array_fill(0, count($tireIds), '?'));
        $s = $pdo->prepare("
            SELECT t.id AS tire_id, t.name AS tire_name, m.slug AS module_slug
              FROM tires t
              INNER JOIN modules m ON m.id = t.module_id
             WHERE t.id IN ($ph)
        ");
        $s->execute($tireIds);
        foreach ($s->fetchAll() as $r) {
            $tireMeta[(int)$r['tire_id']] = [
                'module_slug' => $r['module_slug'],
                'name'        => (string)($r['tire_name'] ?? ''),
            ];
        }
    }
    $taskMeta = [];
    if ($taskIds) {
        $taskIds = array_values(array_unique($taskIds));
        $ph = implode(',', array_fill(0, count($taskIds), '?'));
        try {
            $s = $pdo->prepare("SELECT id, title FROM tasks WHERE id IN ($ph)");
            $s->execute($taskIds);
            foreach ($s->fetchAll() as $r) {
                $taskMeta[(int)$r['id']] = ['title' => (string)($r['title'] ?? '')];
            }
        } catch (Throwable $e) {
            $taskMeta = [];
        }
    }
    $postMeta = [];
    if ($postIds) {
        $postIds = array_values(array_unique($postIds));
        $ph = implode(',', array_fill(0, count($postIds), '?'));
        // posts.name is optional — degrade gracefully if migrate hasn't run.
        $nameSel = hasPostsNameColumn($pdo) ? 'name' : "'' AS name";
        $s = $pdo->prepare("SELECT id, {$nameSel}, caption, status FROM posts WHERE id IN ($ph)");
        $s->execute($postIds);
        foreach ($s->fetchAll() as $r) {
            $postMeta[(int)$r['id']] = [
                'name'    => $r['name'] ?? '',
                'caption' => $r['caption'] ?? '',
                'status'  => (string)($r['status'] ?? ''),
            ];
        }
    }
    $libImgMeta = [];
    if ($libImgIds && hasLibraryImagesTable($pdo)) {
        $libImgIds = array_values(array_unique($libImgIds));
        $ph = implode(',', array_fill(0, count($libImgIds), '?'));
        $s = $pdo->prepare("SELECT id, filename FROM library_images WHERE id IN ($ph)");
        $s->execute($libImgIds);
        foreach ($s->fetchAll() as $r) {
            $libImgMeta[(int)$r['id']] = ['filename' => $r['filename']];
        }
    }
    $emailMeta = [];
    if ($emailIds && function_exists('hasEmailsTable') && hasEmailsTable($pdo)) {
        $emailIds = array_values(array_unique($emailIds));
        $ph = implode(',', array_fill(0, count($emailIds), '?'));
        try {
            $s = $pdo->prepare("SELECT id, code, title FROM emails WHERE id IN ($ph)");
            $s->execute($emailIds);
            foreach ($s->fetchAll() as $r) {
                $emailMeta[(int)$r['id']] = ['code' => (string)($r['code'] ?? ''), 'title' => (string)($r['title'] ?? '')];
            }
        } catch (Throwable $e) {
            $emailMeta = [];
        }
    }
    $flowMeta = [];
    if ($flowIds && function_exists('hasEmailFlowsTable') && hasEmailFlowsTable($pdo)) {
        $flowIds = array_values(array_unique($flowIds));
        $ph = implode(',', array_fill(0, count($flowIds), '?'));
        try {
            $s = $pdo->prepare("SELECT id, name, slug FROM email_flows WHERE id IN ($ph)");
            $s->execute($flowIds);
            foreach ($s->fetchAll() as $r) {
                $flowMeta[(int)$r['id']] = ['name' => (string)($r['name'] ?? ''), 'slug' => (string)($r['slug'] ?? '')];
            }
        } catch (Throwable $e) {
            $flowMeta = [];
        }
    }
    $pageMeta = [];
    if ($pageIds && function_exists('hasPagesTable') && hasPagesTable($pdo)) {
        $pageIds = array_values(array_unique($pageIds));
        $ph = implode(',', array_fill(0, count($pageIds), '?'));
        try {
            $s = $pdo->prepare("SELECT id, title, slug FROM pages WHERE id IN ($ph)");
            $s->execute($pageIds);
            foreach ($s->fetchAll() as $r) {
                $pageMeta[(int)$r['id']] = ['title' => (string)($r['title'] ?? ''), 'slug' => (string)($r['slug'] ?? '')];
            }
        } catch (Throwable $e) {
            $pageMeta = [];
        }
    }

    foreach ($grouped as &$g) {
        if ($g['entity_type'] === 'tire_image' && isset($imageMeta[(int)$g['entity_id']])) {
            $g['_meta'] = $imageMeta[(int)$g['entity_id']];
        } elseif ($g['entity_type'] === 'tire' && isset($tireMeta[(int)$g['entity_id']])) {
            $g['_meta'] = $tireMeta[(int)$g['entity_id']];
        } elseif ($g['entity_type'] === 'post' && isset($postMeta[(int)$g['entity_id']])) {
            $g['_meta'] = $postMeta[(int)$g['entity_id']];
        } elseif ($g['entity_type'] === 'library_image' && isset($libImgMeta[(int)$g['entity_id']])) {
            $g['_meta'] = $libImgMeta[(int)$g['entity_id']];
        } elseif ($g['entity_type'] === 'task' && isset($taskMeta[(int)$g['entity_id']])) {
            $g['_meta'] = $taskMeta[(int)$g['entity_id']];
        } elseif ($g['entity_type'] === 'email' && isset($emailMeta[(int)$g['entity_id']])) {
            $g['_meta'] = $emailMeta[(int)$g['entity_id']];
        } elseif ($g['entity_type'] === 'email_flow' && isset($flowMeta[(int)$g['entity_id']])) {
            $g['_meta'] = $flowMeta[(int)$g['entity_id']];
        } elseif ($g['entity_type'] === 'tire_series' && isset($seriesMeta[(int)$g['entity_id']])) {
            $g['_meta'] = $seriesMeta[(int)$g['entity_id']];
        } elseif ($g['entity_type'] === 'page' && isset($pageMeta[(int)$g['entity_id']])) {
            $g['_meta'] = $pageMeta[(int)$g['entity_id']];
        }
    }
    unset($g);

    // Drafts are Joust's work in progress: the client seat never sees a row about a post that is
    // a draft right now, nor the draft bookkeeping rows themselves (drafted / moved back to drafts).
    if (!(function_exists('isAdmin') && isAdmin())) {
        $grouped = array_values(array_filter($grouped, static function ($g) {
            if (($g['entity_type'] ?? '') !== 'post') return true;
            if (($g['_meta']['status'] ?? '') === 'draft') return false;
            return (bool)array_diff((array)($g['actions'] ?? []), ['drafted', 'moved_to_draft']);
        }));
        // …nor anything about an item in Joust's Trash (trash-lib.php): it is no longer there for the client.
        if (function_exists('trashFilterRows')) $grouped = trashFilterRows($pdo, $grouped);
    } elseif (function_exists('trashFilterRows')) {
        // Joust's feed: a trashed item is disregarded too — only its own "moved to Trash" row stays (the Trash
        // page holds the rest); the client's old comments on it no longer fill Home.
        $keep = [];
        foreach ($grouped as $i => $g) {
            if (array_intersect((array)($g['actions'] ?? []), ['trashed', 'restored'])) $keep[$i] = true;
        }
        $live = trashFilterRows($pdo, array_map(static function ($g, $i) { $g['_ti'] = $i; return $g; }, $grouped, array_keys($grouped)));
        foreach ($live as $g) $keep[(int)$g['_ti']] = true;
        $grouped = array_values(array_filter($grouped, static function ($i) use ($keep) { return isset($keep[$i]); }, ARRAY_FILTER_USE_KEY));
    }

    return $grouped;
}

/** Pretty label for an activity action ('approved' → 'approved'; 'edited_caption' → 'edited caption'). */
function actionLabel($action) {
    static $map = [
        'approved'             => 'approved',
        'denied'               => 'requested changes',     // the "Needs changes" button (one word per action)
        'reset_pending'        => 'sent for review',       // a resubmit reads like the first send
        'drafted'              => 'started a draft of',
        'moved_to_draft'       => 'moved back to drafts',
        'posted'               => 'marked scheduled',
        'unposted'             => 'unmarked scheduled',
        'commented'            => 'commented',
        'uncommented'          => 'cleared comment',
        'comment_edited'       => 'edited a comment on',     // comment-edit-lib.php (internal rows: the admin seat's history)
        'comment_deleted'      => 'deleted a comment on',
        'resolved'             => 'marked the note answered',   // Slack "Resolve" (an internal row: admin seat only)
        'edited_caption'       => 'edited caption',
        'edited_hashtags'      => 'edited hashtags',
        'edited_schedule'      => 'rescheduled',
        'edited_type'          => 'changed content type',
        'edited_image_caption' => 'edited image caption',
        'renamed_post'         => 'renamed',
        'renamed_image'        => 'renamed',
        'created'              => 'created',
        'updated'              => 'updated',
        'logo_changed'         => 'changed the logo of',
        'task_created'         => 'opened task',
        'task_updated'         => 'updated task',
        'task_toggled'         => 'toggled task',
        'task_deleted'         => 'deleted task',
        // emails (entity_type = 'email')
        'submitted'            => 'sent for review',
        'marked_live'          => 'marked live',
        'unmarked_live'        => 'unmarked live',
        'imported'             => 'imported',
        'deleted'              => 'deleted',
        'edited_subject'       => 'edited subject line',
        'edited_preview'       => 'edited preview text',
        'edited_trigger'       => 'edited trigger',
        'edited_send_at'       => 'changed send date',
        'edited_html_url'      => 'changed email link',
        'edited_code'          => 'changed ID',
        'edited_groups'        => 'edited audiences',
        'moved'                => 'moved to another client',
        // pages (entity_type = 'page'; 'uploaded' is shared with tire series below)
        'deleted_file'         => 'removed a file from',
        'extracted_assets'     => 'extracted embedded images from',
        'edited_slug'          => 'changed the address of',
        'edited_entry'         => 'changed the entry file of',
        'edited_source'        => 'changed the source of',
        // flows (entity_type = 'email_flow')
        'renamed'              => 'renamed',
        'step_added'           => 'added a step',
        'step_removed'         => 'removed a step',
        'step_moved'           => 'reordered a step',
        'step_timing'          => 'edited step timing',
        'reordered'            => 'reordered flows',
        'seeded'               => 'seeded from the email series',
        // tire series (entity_type = 'tire_series') + tire images
        'scanned'              => 'scanned in',
        'uploaded'             => 'uploaded',
        'set_reference'        => 'made the reference image',
        'unset_reference'      => 'moved out of the reference images',
        'drive_linked'         => 'linked a Google Drive folder to',
        'drive_unlinked'       => 'removed the Google Drive link from',
        // the Redo queue (redo-lib.php; internal rows — the admin seat only) + Library → tire moves (library-move.php)
        'redo_marked'          => 'marked for redo',
        'redo_cleared'         => 'took off the redo list',
        'moved_to_tire'        => 'moved',
        // the Trash (trash-lib.php; internal rows — the admin seat only)
        'trashed'              => 'moved to Trash',
        'restored'             => 'restored from Trash',
        // Drive storage view (entity_type = 'drive_snapshot', nightly collector)
        'snapshot'             => 'took a storage snapshot of',
    ];
    return $map[$action] ?? str_replace('_', ' ', $action);
}

/** Day bucket label (Today / Yesterday / "Mon May 5") for grouping a feed. */
function dayBucket($datetime) {
    if (!$datetime) return '';
    $ts    = is_int($datetime) ? $datetime : strtotime((string)$datetime);
    if (!$ts) return '';
    $today = strtotime('today');
    if ($ts >= $today)              return 'Today';
    if ($ts >= $today - 86400)      return 'Yesterday';
    return date(date('Y') === date('Y', $ts) ? 'D M j' : 'M j, Y', $ts);
}

// =====================================================================
// Humanized activity (spec §4.1 / §9: "Activity feed contains zero raw
// filenames"). Every sentence is built from entity_type + action + actor +
// the *parent's* name (post title, collection name, "Library", task title).
// The stored `summary` string is never printed — old rows embed filenames.
// `detail` is quoted only for `commented` rows.
// =====================================================================

/** True when a label is really a filename / upload stem (IMG_0042.jpg, hf-20260904-…, img_66f1…). */
if (!function_exists('activityLooksLikeFilename')) {
    function activityLooksLikeFilename(string $s): bool {
        $s = trim($s);
        if ($s === '') return false;
        if (preg_match('/\.(jpe?g|png|gif|webp|heic|mp4|mov|m4v|webm|avi|mkv)$/i', $s)) return true;
        if (preg_match('/^(img|vid|batch(_vid)?|feat|veh)_[0-9a-f.]+/i', $s)) return true;   // this app's upload prefixes
        if (preg_match('/^hf-\d{8}-\d{6}/i', $s)) return true;                                 // Higgsfield export stems
        if (preg_match('/^(IMG|DSC|DSCF|PXL|MVI|GOPR|DJI)[_-]?\d{3,}/i', $s)) return true;     // camera / phone stems
        return false;
    }
}

/**
 * Slide comments (the post sheet's "Slide" picker) are stored as "[Slide N] text" — no schema change.
 * commentSlideSplit("[Slide 3] Darker please") → [3, 'Darker please']; anything else → [0, $text].
 * commentSlideHuman() is the plain-text form for feed sentences, the digest and Home notes:
 * "on slide 3: Darker please" (the stored text is never rewritten).
 */
if (!function_exists('commentSlideSplit')) {
    function commentSlideSplit(string $text): array {
        if (preg_match('/^\[Slide (\d{1,2})\]\s*/u', $text, $m)) return [(int)$m[1], (string)substr($text, strlen($m[0]))];
        return [0, $text];
    }
}
if (!function_exists('commentSlideHuman')) {
    function commentSlideHuman(string $text): string {
        [$n, $rest] = commentSlideSplit($text);
        return $n > 0 ? 'on slide ' . $n . ': ' . $rest : $text;
    }
}

/**
 * Resolve the human "thing + parent" for one recentActivity() entry.
 *
 * Returns ['thing' => 'post'|'image'|'collection'|'task'|'item',
 *          'name'   => post title | task title | collection name | '' ,
 *          'parent' => collection name | 'Library' | '' ,
 *          'parent_key' => stable key used to collapse runs].
 * Never returns a filename: library images have no name at all (their
 * parent is "Library"), tire images are named by their collection.
 */
if (!function_exists('activityParentName')) {
    function activityParentName(array $entry): array {
        $meta = $entry['_meta'] ?? [];
        $id   = (int)($entry['entity_id'] ?? 0);
        $firstLine = static function ($s, $max = 60) {
            $s = trim((string)$s);
            if ($s === '') return '';
            $s = preg_split('/\r\n|\r|\n/', $s)[0];
            $s = trim(preg_replace('/\s+/', ' ', $s));
            if (function_exists('mb_strlen') && mb_strlen($s) > $max) {
                $s = rtrim(mb_substr($s, 0, $max - 1)) . '…';
            }
            return $s;
        };
        switch ($entry['entity_type'] ?? '') {
            case 'post':
                // Internal reference name first, then the caption's first line.
                // Either could have been typed as an upload stem — never show one.
                $name = trim((string)($meta['name'] ?? ''));
                if ($name === '' || activityLooksLikeFilename($name)) $name = $firstLine($meta['caption'] ?? '');
                if (activityLooksLikeFilename($name)) $name = '';
                return ['thing' => 'post', 'name' => $name, 'parent' => '', 'parent_key' => 'post:' . $id];
            case 'tire_image':
                $tireId = (int)($meta['tire_id'] ?? 0);
                $parent = trim((string)($meta['tire_name'] ?? ''));
                $key    = 'tire:' . ($tireId > 0 ? $tireId : 'unknown');
                // A render in a series: "<tire> · <series>", runs collapse per series.
                $sid = (int)($meta['series_id'] ?? 0);
                if ($sid > 0) {
                    $sname = trim((string)($meta['series_name'] ?? ''));
                    if ($sname !== '') { $parent = ($parent !== '' ? $parent . ' · ' : '') . $sname; }
                    $key .= ':series:' . $sid;
                }
                return ['thing' => 'image', 'name' => '', 'parent' => $parent, 'parent_key' => $key];
            case 'tire':
                return ['thing' => 'collection', 'name' => trim((string)($meta['name'] ?? '')),
                        'parent' => '', 'parent_key' => 'tire:' . $id];
            case 'tire_series':
                $tireName = trim((string)($meta['tire_name'] ?? ''));
                $sname    = trim((string)($meta['name'] ?? ''));
                $name     = ($tireName !== '' && $sname !== '') ? $tireName . ' · ' . $sname : ($sname !== '' ? $sname : $tireName);
                return ['thing' => 'series', 'name' => $name, 'parent' => '', 'parent_key' => 'tire_series:' . $id];
            case 'library_image':
                return ['thing' => 'image', 'name' => '', 'parent' => 'Library', 'parent_key' => 'library'];
            case 'task':
                return ['thing' => 'task', 'name' => $firstLine($meta['title'] ?? '', 80),
                        'parent' => '', 'parent_key' => 'task:' . $id];
            case 'email':
                // "C1 · Welcome" — code + first line of the title (either alone when the other is blank).
                $code  = trim((string)($meta['code'] ?? ''));
                $title = $firstLine($meta['title'] ?? '');
                $name  = ($code !== '' && $title !== '') ? $code . ' · ' . $title : ($code !== '' ? $code : $title);
                return ['thing' => 'email', 'name' => $name, 'parent' => '', 'parent_key' => 'email:' . $id];
            case 'email_flow':
                return ['thing' => 'flow', 'name' => $firstLine($meta['name'] ?? '', 80),
                        'parent' => '', 'parent_key' => 'email_flow:' . $id];
            case 'page':
                // Title, else the slug (the folder name) — pages-lib.php pageDisplayLabel() order.
                $pgTitle = $firstLine($meta['title'] ?? '', 80);
                return ['thing' => 'page', 'name' => $pgTitle !== '' ? $pgTitle : $firstLine($meta['slug'] ?? '', 80),
                        'parent' => '', 'parent_key' => 'page:' . $id];
            case 'company':
                // Studio → Clients: the company row itself (created / updated / logo_changed).
                return ['thing' => 'client', 'name' => $firstLine($entry['company_name'] ?? '', 80),
                        'parent' => '', 'parent_key' => 'company:' . $id];
            case 'drive_snapshot':
                // Nightly Drive snapshot: the stats live in our own generated summary ("Drive snapshot: 71% used, 12 candidates").
                $stats = '';
                foreach ((array)($entry['summaries'] ?? []) as $sum) {
                    if (preg_match('/^Drive snapshot: (.{1,120})$/u', trim((string)$sum), $m)) { $stats = $m[1]; break; }
                }
                return ['thing' => 'drive', 'name' => $stats, 'parent' => '', 'parent_key' => 'drive:' . $id];
            default:
                return ['thing' => 'item', 'name' => '', 'parent' => '',
                        'parent_key' => (string)($entry['entity_type'] ?? 'item') . ':' . $id];
        }
    }
}

/**
 * Deep link for an activity row using the redesign's URL contracts
 * (Posts detail sheet, Assets viewer / collection, Projects task anchor).
 * Cross-client feeds pass the entry's own company slug through clientUrl().
 * $collapsed = true → link to the parent (collection / Library) instead of
 * one item, because the row stands for several items.
 */
if (!function_exists('activityDeepLink')) {
    function activityDeepLink(array $entry, bool $collapsed = false): string {
        $slug = (string)($entry['company_slug'] ?? '');
        $qs   = $slug !== '' ? ['client' => $slug] : [];
        $id   = (int)($entry['entity_id'] ?? 0);
        $meta = $entry['_meta'] ?? [];
        switch ($entry['entity_type'] ?? '') {
            case 'post':
                return clientUrl('posts', $qs + ['post' => $id]);
            case 'tire_image':
                $tireId = (int)($meta['tire_id'] ?? 0);
                $p = $qs + ['view' => 'collections'];
                if ($tireId > 0) $p['item'] = $tireId;
                if ($tireId > 0 && (int)($meta['series_id'] ?? 0) > 0) $p['series'] = (int)$meta['series_id'];
                if (!$collapsed && $tireId > 0) { $p['asset'] = $id; $p['kind'] = 'tire'; }
                return clientUrl('assets', $p);
            case 'tire':
                return clientUrl('assets', $qs + ['view' => 'collections', 'item' => $id]);
            case 'tire_series':
                $tireId = (int)($meta['tire_id'] ?? 0);
                $p = $qs + ['view' => 'collections'];
                if ($tireId > 0) { $p['item'] = $tireId; $p['series'] = $id; }
                return clientUrl('assets', $p);
            case 'library_image':
                $p = $qs + ['view' => 'library'];
                if (!$collapsed) { $p['asset'] = $id; $p['kind'] = 'library'; }
                return clientUrl('assets', $p);
            case 'task':
                return clientUrl('projects', $qs) . '#task-' . $id;
            case 'email':
                return clientUrl('emails', $qs + ['email' => $id]);
            case 'page':
                return clientUrl('pages', $qs + ['page' => $id]);
            case 'email_flow':
                $flowSlug = (string)($meta['slug'] ?? '');
                return function_exists('emailFlowUrl')
                    ? emailFlowUrl(['slug' => $flowSlug], $qs)
                    : clientUrl('flows', $qs + ($flowSlug !== '' ? ['flow' => $flowSlug] : []));
            case 'company':
                // Manage → Clients with this client's card open (admin only; a client never sees company rows link there).
                return clientUrl('manage', $qs + ['section' => 'clients', 'edit' => $id]);
            case 'drive_snapshot':
                // The Drive storage view (admin-only, unscoped — never carries a client).
                return pagePath('drive') . '?' . http_build_query(['snapshot' => $id]);
            default:
                return clientUrl('index.php', $qs);
        }
    }
}

/** Pick the action that describes a batch (deny + comment in one request → "denied"). */
if (!function_exists('activityPrimaryAction')) {
    function activityPrimaryAction(array $actions): string {
        static $rank = [
            'denied' => 1, 'approved' => 2, 'reset_pending' => 3, 'submitted' => 3, 'moved_to_draft' => 3, 'drafted' => 6,
            'posted' => 4, 'unposted' => 5, 'marked_live' => 4, 'unmarked_live' => 5,
            'seeded' => 5, 'scanned' => 5, 'uploaded' => 5, 'created' => 6, 'deleted' => 7, 'imported' => 7,
            'set_reference' => 12, 'unset_reference' => 12, 'drive_linked' => 23, 'drive_unlinked' => 23,
            'task_created' => 8, 'task_toggled' => 9, 'task_deleted' => 10, 'task_updated' => 11,
            'edited_schedule' => 12, 'renamed_post' => 13, 'renamed' => 13, 'renamed_image' => 14,
            'edited_caption' => 15, 'edited_hashtags' => 16, 'edited_type' => 17,
            'type_changed' => 18, 'edited_image_caption' => 19,
            'step_added' => 20, 'step_removed' => 20, 'step_moved' => 21, 'reordered' => 21, 'step_timing' => 22,
            'commented' => 30, 'uncommented' => 31,
        ];
        $best = null; $bestRank = PHP_INT_MAX;
        foreach ($actions as $a) {
            $r = $rank[$a] ?? 25;
            if ($r < $bestRank) { $bestRank = $r; $best = $a; }
        }
        return (string)($best ?? ($actions[0] ?? 'updated'));
    }
}

/**
 * Turn recentActivity() entries into humanized rows.
 *
 *   humanizeActivityRows($entries, $role, $client)  → array of rows:
 *     text        plain sentence         "You requested changes on 3 images in Warhawk renders"
 *     html        escaped HTML sentence, names wrapped in <em>
 *     href        deep link (see activityDeepLink)
 *     icon        icon() name            checkmark | xmark | ellipsis | calendar | plus | grid | photo | checklist
 *     tone        approve | deny | accent | scheduled | neutral
 *     time        created_at of the newest merged row; time_rel / time_abs formatted
 *     count       how many items the row stands for (1 unless collapsed)
 *     children    [['text','slide','who','time','time_rel','href'], …]  comment texts (for the disclosure;
 *                 a "[Slide N] " prefix is split off into 'slide' = N, 0 otherwise)
 *     edits       ['caption','schedule',…] for edit batches
 *     who, is_you, actor, action, actions, verb, thing, name, parent, parent_key,
 *     entity_type, entity_id, entity_ids, company_id, company_name, company_slug, batch_id
 *
 * $viewerRole is 'client' or 'admin'; the matching actor renders as "You".
 * $client (the scoped company row) names the other party; cross-client
 * feeds fall back to each entry's company_name.
 */
if (!function_exists('humanizeActivityRows')) {
    function humanizeActivityRows(array $entries, string $viewerRole = 'client', ?array $client = null): array {
        $rows = [];
        foreach ($entries as $e) {
            $actor   = (string)($e['actor'] ?? 'unknown');
            $actions = array_values(array_unique((array)($e['actions'] ?? [])));
            $action  = activityPrimaryAction($actions);
            $pn      = activityParentName($e);
            $isYou   = ($actor === $viewerRole);
            // Named Joust authors (notify-lib.php) on the admin seat: a teammate's row reads "Sam", your own "You".
            // The client seat keeps "Joust" as the team's name in feed sentences.
            $named = ($actor === 'admin' && $viewerRole === 'admin' && function_exists('activityAuthorLabel'))
                ? activityAuthorLabel($e, 'admin') : '';
            // The client contact behind a client row (migrate.php 44), for Joust: "Jane Kenda (Kenda Tires)".
            $contactWho = ($actor === 'client' && $viewerRole === 'admin' && function_exists('activityClientLabel')) ? activityClientLabel($e) : '';
            if ($named !== '' && $named !== 'You') {
                $who = $named; $isYou = false;
            } elseif ($contactWho !== '' && !$isYou) {
                $who = $contactWho;
            } elseif ($isYou) {
                $who = 'You';
            } elseif ($actor === 'admin') {
                $who = 'Joust';
            } elseif ($actor === 'client') {
                $who = trim((string)(($client['name'] ?? '') ?: ($e['company_name'] ?? ''))) ?: 'Your team';
            } else {
                $who = 'Someone';
            }

            $children = [];
            foreach ((array)($e['details'] ?? []) as $d) {
                if (($d['action'] ?? '') === 'commented' && trim((string)($d['text'] ?? '')) !== '') {
                    // "[Slide 3] text" → slide 3 + the text; sentences say "on slide 3: …" (never the raw prefix)
                    [$slideNo, $body] = commentSlideSplit(trim((string)$d['text']));
                    $children[] = [
                        'text'     => trim($body),
                        'slide'    => $slideNo,
                        'who'      => $who,
                        'time'     => (string)($e['created_at'] ?? ''),
                        'time_rel' => relativeTime($e['created_at'] ?? null),
                        'href'     => activityDeepLink($e, false),
                    ];
                }
            }
            $edits = [];
            foreach ($actions as $a) {
                if ($a === 'edited_groups') $edits[] = 'audiences';   // email_groups = Audiences in the UI
                elseif (strpos($a, 'edited_') === 0) $edits[] = str_replace('_', ' ', substr($a, 7));
                elseif (strpos($a, 'renamed_') === 0) $edits[] = 'name';
                elseif ($a === 'type_changed') $edits[] = 'type';
            }
            $edits = array_values(array_unique($edits));

            $rows[] = [
                'key'          => $actor . '|' . $action . '|' . ($e['entity_type'] ?? '') . '|' . $pn['parent_key'],
                'entity_type'  => (string)($e['entity_type'] ?? ''),
                'entity_id'    => (int)($e['entity_id'] ?? 0),
                'entity_ids'   => [(int)($e['entity_id'] ?? 0)],
                'action'       => $action,
                'actions'      => $actions,
                'actor'        => $actor,
                'who'          => $who,
                'is_you'       => $isYou,
                'thing'        => $pn['thing'],
                'name'         => $pn['name'],
                'parent'       => $pn['parent'],
                'parent_key'   => $pn['parent_key'],
                'count'        => 1,
                'children'     => $children,
                'edits'        => $edits,
                'time'         => (string)($e['created_at'] ?? ''),
                'company_id'   => $e['company_id'] ?? null,
                'company_name' => (string)($e['company_name'] ?? ''),
                'company_slug' => (string)($e['company_slug'] ?? ''),
                'company_logo_url' => (string)($e['company_logo_url'] ?? ''),
                'batch_id'     => $e['batch_id'] ?? null,
                '_entry'       => $e,
            ];
        }
        return activityFinalizeRows($rows);
    }
}

/**
 * Collapse consecutive rows with the same actor + action + parent that fall
 * within $windowSec of each other (default 10 minutes) into one row whose
 * count is the number of items and whose children hold every comment.
 * Input must be newest-first (recentActivity() order). Rows sharing a
 * batch_id were already merged by recentActivity().
 */
if (!function_exists('collapseActivityRuns')) {
    function collapseActivityRuns(array $rows, int $windowSec = 600): array {
        $out = [];
        $prev = null;
        foreach ($rows as $r) {
            if ($prev !== null && $prev['key'] === $r['key']) {
                $tPrev = strtotime((string)$prev['_last_time']);
                $tCur  = strtotime((string)$r['time']);
                if ($tPrev !== false && $tCur !== false && abs($tPrev - $tCur) <= $windowSec) {
                    $prev['entity_ids'] = array_values(array_unique(array_merge($prev['entity_ids'], $r['entity_ids'])));
                    $prev['count']      = count($prev['entity_ids']);   // distinct items, not rows
                    $prev['children']   = array_merge($prev['children'], $r['children']);
                    $prev['edits']      = array_values(array_unique(array_merge($prev['edits'], $r['edits'])));
                    $prev['_last_time'] = $r['time'];
                    if ($prev['parent'] === '' && $r['parent'] !== '') $prev['parent'] = $r['parent'];
                    if ($prev['name'] === '' && $r['name'] !== '')     $prev['name']   = $r['name'];
                    continue;
                }
            }
            if ($prev !== null) $out[] = $prev;
            $prev = $r;
            $prev['_last_time'] = $r['time'];
        }
        if ($prev !== null) $out[] = $prev;
        foreach ($out as &$r) { unset($r['_last_time']); }
        unset($r);
        return activityFinalizeRows($out);
    }
}

/** (internal) Build text/html/href/icon/tone for rows after humanize or collapse. */
if (!function_exists('activityFinalizeRows')) {
    function activityFinalizeRows(array $rows): array {
        $h = static function ($s) {
            return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        foreach ($rows as &$r) {
            $n      = max(1, (int)$r['count']);
            $many   = $n > 1;
            // Object phrase, plain + html ("3 images in <em>Warhawk renders</em>", "<em>Dominator</em>")
            $objT = ''; $objH = '';
            switch ($r['thing']) {
                case 'post':
                    if (!$many && $r['name'] !== '')      { $objT = $r['name']; $objH = '<em>' . $h($r['name']) . '</em>'; }
                    elseif ($many)                        { $objT = $objH = $n . ' posts'; }
                    else                                  { $objT = $objH = 'a post'; }
                    break;
                case 'image':
                    $lead = $many ? $n . ' images' : 'an image';
                    if ($r['parent'] !== '') { $objT = $lead . ' in ' . $r['parent']; $objH = $h($lead) . ' in <em>' . $h($r['parent']) . '</em>'; }
                    else                     { $objT = $objH = $lead; }
                    break;
                case 'collection':
                    // (internal 'collection' = a tire; the UI only ever says "tire")
                    if (!$many && $r['name'] !== '') { $objT = $r['name']; $objH = '<em>' . $h($r['name']) . '</em>'; }
                    else                             { $objT = $objH = $many ? $n . ' tires' : 'a tire'; }
                    break;
                case 'task':
                    if (!$many && $r['name'] !== '') { $objT = $r['name']; $objH = '<em>' . $h($r['name']) . '</em>'; }
                    else                             { $objT = $objH = $many ? $n . ' tasks' : 'a task'; }
                    break;
                case 'email':
                    if (!$many && $r['name'] !== '') { $objT = $r['name']; $objH = '<em>' . $h($r['name']) . '</em>'; }
                    else                             { $objT = $objH = $many ? $n . ' emails' : 'an email'; }
                    break;
                case 'flow':
                    if (!$many && $r['name'] !== '') { $objT = $r['name']; $objH = '<em>' . $h($r['name']) . '</em>'; }
                    else                             { $objT = $objH = $many ? $n . ' flows' : 'a flow'; }
                    break;
                case 'page':
                    if (!$many && $r['name'] !== '') { $objT = $r['name']; $objH = '<em>' . $h($r['name']) . '</em>'; }
                    else                             { $objT = $objH = $many ? $n . ' pages' : 'a page'; }
                    break;
                case 'series':
                    if (!$many && $r['name'] !== '') { $objT = 'the ' . $r['name'] . ' series'; $objH = 'the <em>' . $h($r['name']) . '</em> series'; }
                    else                             { $objT = $objH = $many ? $n . ' series' : 'a series'; }
                    break;
                case 'client':
                    if (!$many && $r['name'] !== '') { $objT = 'the client ' . $r['name']; $objH = 'the client <em>' . $h($r['name']) . '</em>'; }
                    else                             { $objT = $objH = $many ? $n . ' clients' : 'a client'; }
                    break;
                case 'drive':
                    $objT = $objH = 'Google Drive';
                    break;
                default:
                    $objT = $objH = $many ? $n . ' items' : 'an item';
            }
            $who  = $r['who'];
            $whoH = $h($who);
            $a    = $r['action'];
            $icon = 'ellipsis'; $tone = 'neutral';
            switch ($a) {
                case 'approved':
                    $verb = 'approved'; $icon = 'checkmark'; $tone = 'approve';
                    $t = "$who approved $objT"; $hh = "$whoH approved $objH"; break;
                case 'denied':
                    $verb = 'requested changes'; $icon = 'xmark'; $tone = 'deny';
                    $t = "$who requested changes on $objT"; $hh = "$whoH requested changes on $objH"; break;
                case 'reset_pending':   // a resubmit: the same words as the first "Send for review"
                    $verb = 'sent for review'; $icon = 'grid'; $tone = 'accent';
                    $t = "$who sent $objT for review"; $hh = "$whoH sent $objH for review"; break;
                case 'posted':
                    $verb = 'scheduled'; $icon = 'calendar'; $tone = 'scheduled';
                    $t = "$who scheduled $objT"; $hh = "$whoH scheduled $objH"; break;
                case 'unposted':
                    $verb = 'unscheduled'; $icon = 'calendar'; $tone = 'neutral';
                    $t = "$who unscheduled $objT"; $hh = "$whoH unscheduled $objH"; break;
                case 'commented':
                    $verb = 'commented'; $icon = 'ellipsis'; $tone = 'accent';
                    $t = "$who commented on $objT"; $hh = "$whoH commented on $objH"; break;
                case 'resolved':
                    $verb = 'marked the note answered'; $icon = 'checkmark'; $tone = 'neutral';
                    $t = "$who marked the note on $objT answered"; $hh = "$whoH marked the note on $objH answered"; break;
                case 'uncommented':
                    $verb = 'cleared a comment'; $icon = 'ellipsis'; $tone = 'neutral';
                    $t = "$who cleared a comment on $objT"; $hh = "$whoH cleared a comment on $objH"; break;
                // comment editing (comment-edit-lib.php): internal rows — Joust's feed only, one line per comment
                case 'comment_edited':
                    $verb = 'edited a comment'; $icon = 'ellipsis'; $tone = 'neutral';
                    $t = "$who edited a comment on $objT"; $hh = "$whoH edited a comment on $objH"; break;
                case 'comment_deleted':
                    $verb = 'deleted a comment'; $icon = 'xmark'; $tone = 'neutral';
                    $t = "$who deleted a comment on $objT"; $hh = "$whoH deleted a comment on $objH"; break;
                case 'edited_schedule':
                    $verb = 'rescheduled'; $icon = 'calendar'; $tone = 'scheduled';
                    $t = "$who rescheduled $objT"; $hh = "$whoH rescheduled $objH"; break;
                // Copy edits (either seat — clients may edit captions until the post is scheduled).
                // A client's edit is something Joust needs to notice, so it takes the accent tone.
                case 'edited_caption':
                    $verb = 'edited the caption'; $icon = 'ellipsis'; $tone = $r['actor'] === 'client' ? 'accent' : 'neutral';
                    $t = "$who edited the caption on $objT"; $hh = "$whoH edited the caption on $objH";
                    if ($r['edits'] === ['caption']) $r['edits'] = [];   // the sentence already says it
                    break;
                case 'edited_hashtags':
                    $verb = 'edited the hashtags'; $icon = 'ellipsis'; $tone = $r['actor'] === 'client' ? 'accent' : 'neutral';
                    $t = "$who edited the hashtags on $objT"; $hh = "$whoH edited the hashtags on $objH";
                    if ($r['edits'] === ['hashtags']) $r['edits'] = [];
                    break;
                case 'created':
                    $icon = 'plus'; $tone = 'accent';
                    // A post that is still a Draft was never sent to the client: no "for review" (it says what it is)
                    if ($r['thing'] === 'post' && (($r['_entry']['_meta']['status'] ?? '') === 'draft')) { $verb = 'started a draft'; $t = "$who started a draft: $objT"; $hh = "$whoH started a draft: $objH"; }
                    elseif ($r['thing'] === 'post') { $verb = 'added'; $t = "$who added $objT for review"; $hh = "$whoH added $objH for review"; }
                    elseif ($r['thing'] === 'task') { $verb = 'opened'; $t = "$who opened $objT"; $hh = "$whoH opened $objH"; }
                    else                            { $verb = 'added'; $t = "$who added $objT"; $hh = "$whoH added $objH"; }
                    break;
                case 'deleted':
                    $verb = 'removed'; $icon = 'xmark'; $tone = 'neutral';
                    // The entity is gone, so no name resolves; say what kind of thing it was.
                    $kind = $r['thing'] === 'image' ? ($many ? $n . ' images' : 'an image')
                          : ($r['thing'] === 'collection' ? ($many ? $n . ' tires' : 'a tire')
                          : ($r['thing'] === 'post' ? ($many ? $n . ' posts' : 'a post')
                          : ($r['thing'] === 'email' ? ($many ? $n . ' emails' : 'an email')
                          : ($r['thing'] === 'flow' ? ($many ? $n . ' flows' : 'a flow')
                          : ($r['thing'] === 'page' ? ($many ? $n . ' pages' : 'a page')
                          : ($r['thing'] === 'series' ? ($many ? $n . ' series' : 'a series') : $objT))))));
                    $t = "$who removed $kind"; $hh = "$whoH removed " . $h($kind); break;
                // tire series (entity_type = 'tire_series') + their images
                case 'scanned':
                    $verb = 'added images'; $icon = 'photo'; $tone = 'accent';
                    $t = "$who added new images to $objT"; $hh = "$whoH added new images to $objH"; break;
                case 'uploaded':
                    $verb = 'uploaded'; $icon = 'photo'; $tone = 'accent';
                    // pages (entity_type = 'page'): files; tire series: images
                    $what = $r['entity_type'] === 'page' ? 'files' : 'images';
                    $t = "$who uploaded $what to $objT"; $hh = "$whoH uploaded $what to $objH"; break;
                case 'deleted_file':
                    $verb = 'removed a file'; $icon = 'xmark'; $tone = 'neutral';
                    $t = "$who removed a file from $objT"; $hh = "$whoH removed a file from $objH"; break;
                case 'set_reference':
                    $verb = 'made the reference'; $icon = 'photo'; $tone = 'neutral';
                    $t = "$who made $objT the reference"; $hh = "$whoH made $objH the reference"; break;
                case 'unset_reference':
                    $verb = 'moved out of the references'; $icon = 'photo'; $tone = 'neutral';
                    $t = "$who moved $objT back to its series"; $hh = "$whoH moved $objH back to its series"; break;
                case 'drive_linked':
                    $verb = 'linked Google Drive'; $icon = 'drive'; $tone = 'accent';
                    $t = "$who linked a Google Drive folder to $objT"; $hh = "$whoH linked a Google Drive folder to $objH"; break;
                case 'drive_unlinked':
                    $verb = 'removed the Google Drive link'; $icon = 'drive'; $tone = 'neutral';
                    $t = "$who removed the Google Drive link from $objT"; $hh = "$whoH removed the Google Drive link from $objH"; break;
                // flows (entity_type = 'email_flow')
                case 'renamed':
                    $verb = 'renamed'; $icon = 'mail'; $tone = 'neutral';
                    $t = "$who renamed $objT"; $hh = "$whoH renamed $objH"; break;
                case 'step_added':
                    $verb = 'added a step'; $icon = 'plus'; $tone = 'accent';
                    $t = "$who added a step to $objT"; $hh = "$whoH added a step to $objH"; break;
                case 'step_removed':
                    $verb = 'removed a step'; $icon = 'mail'; $tone = 'neutral';
                    $t = "$who removed a step from $objT"; $hh = "$whoH removed a step from $objH"; break;
                case 'step_moved':
                    $verb = 'reordered'; $icon = 'mail'; $tone = 'neutral';
                    $t = "$who reordered $objT"; $hh = "$whoH reordered $objH"; break;
                case 'step_timing':
                    $verb = 'updated timing'; $icon = 'mail'; $tone = 'neutral';
                    $t = "$who updated timing in $objT"; $hh = "$whoH updated timing in $objH"; break;
                case 'reordered':
                    $verb = 'reordered'; $icon = 'mail'; $tone = 'neutral';
                    $t = "$who reordered flows"; $hh = "$whoH reordered flows"; break;
                case 'seeded':
                    $verb = 'created'; $icon = 'plus'; $tone = 'accent';
                    $t = "$who created $objT from the email series"; $hh = "$whoH created $objH from the email series"; break;
                case 'moved':
                    // Move to client… (assign.php): logged on the client the item now belongs to
                    $verb = 'moved'; $icon = 'grid'; $tone = 'accent';
                    $dest = trim((string)($r['company_name'] ?? ''));
                    $t = "$who moved $objT" . ($dest !== '' ? " to $dest" : ''); $hh = "$whoH moved $objH" . ($dest !== '' ? ' to <em>' . $h($dest) . '</em>' : ''); break;
                // the Redo queue (internal rows: Joust only) and Library → tire moves
                case 'redo_marked':
                    $verb = 'marked for redo'; $icon = 'wand'; $tone = 'accent';
                    $t = "$who marked $objT for redo"; $hh = "$whoH marked $objH for redo"; break;
                case 'redo_cleared':
                    $verb = 'took off the redo list'; $icon = 'checkmark'; $tone = 'neutral';
                    $t = "$who took $objT off the redo list"; $hh = "$whoH took $objH off the redo list"; break;
                case 'trashed':
                    $verb = 'moved to Trash'; $icon = 'trash'; $tone = 'neutral';
                    $t = "$who moved $objT to the Trash"; $hh = "$whoH moved $objH to the Trash"; break;
                case 'restored':
                    $verb = 'restored from Trash'; $icon = 'checkmark'; $tone = 'neutral';
                    $t = "$who restored $objT from the Trash"; $hh = "$whoH restored $objH from the Trash"; break;
                case 'moved_to_tire':
                    $verb = 'moved'; $icon = 'grid'; $tone = 'accent';
                    $dest = '';
                    foreach ((array)($r['_entry']['summaries'] ?? []) as $sm) { if (preg_match('/^Moved to (.+)$/u', (string)$sm, $mm)) { $dest = trim($mm[1]); break; } }
                    $what = $many ? $n . ' Library images' : 'a Library image';   // the image is in the series now: say where it came from
                    $t = $dest !== '' ? "$who moved $what to $dest" : "$who moved $objT"; $hh = $dest !== '' ? "$whoH moved $what to <em>" . $h($dest) . '</em>' : "$whoH moved $objH"; break;
                case 'drafted':
                    $verb = 'started a draft'; $icon = 'plus'; $tone = 'neutral';
                    $t = "$who started a draft: $objT"; $hh = "$whoH started a draft: $objH"; break;
                case 'moved_to_draft':
                    $verb = 'moved back to drafts'; $icon = 'grid'; $tone = 'neutral';
                    $t = "$who moved $objT back to drafts"; $hh = "$whoH moved $objH back to drafts"; break;
                case 'submitted':
                    $verb = 'sent for review'; $icon = $r['thing'] === 'post' ? 'plus' : 'mail'; $tone = 'accent';
                    $t = "$who sent $objT for review"; $hh = "$whoH sent $objH for review"; break;
                case 'marked_live':
                    $verb = 'marked live'; $icon = 'mail'; $tone = 'scheduled';
                    $t = "$who marked $objT live"; $hh = "$whoH marked $objH live"; break;
                case 'unmarked_live':
                    $verb = 'took offline'; $icon = 'mail'; $tone = 'neutral';
                    $t = "$who took $objT offline"; $hh = "$whoH took $objH offline"; break;
                case 'imported':
                    $verb = 'imported'; $icon = 'download'; $tone = 'neutral';
                    $t = "$who imported $objT"; $hh = "$whoH imported $objH"; break;
                case 'task_created':
                    $verb = 'opened'; $icon = 'checklist'; $tone = 'accent';
                    $t = "$who opened $objT"; $hh = "$whoH opened $objH"; break;
                case 'task_updated':
                    $verb = 'updated'; $icon = 'checklist'; $tone = 'neutral';
                    $t = "$who updated $objT"; $hh = "$whoH updated $objH"; break;
                case 'task_toggled':
                    $icon = 'checklist'; $tone = 'approve';
                    // Direction comes from the stored status token only (never the free text).
                    $sum = implode(' ', (array)($r['_entry']['summaries'] ?? []));
                    $reopened = (bool)preg_match('/→\s*(open|in_progress)\b/u', $sum);
                    $verb = $reopened ? 'reopened' : 'completed';
                    if ($reopened) $tone = 'neutral';
                    $t = "$who $verb $objT"; $hh = "$whoH $verb $objH"; break;
                case 'task_deleted':
                    $verb = 'removed'; $icon = 'xmark'; $tone = 'neutral';
                    $t = "$who removed a task"; $hh = "$whoH removed a task"; break;
                // companies (entity_type = 'company', Studio → Clients)
                case 'logo_changed':
                    $verb = 'changed the logo of'; $icon = 'photo'; $tone = 'accent';
                    $t = "$who changed the logo of $objT"; $hh = "$whoH changed the logo of $objH"; break;
                case 'updated':
                    $verb = 'updated'; $icon = 'ellipsis'; $tone = 'neutral';
                    $t = "$who updated $objT"; $hh = "$whoH updated $objH"; break;
                // Drive storage view (entity_type = 'drive_snapshot'): an automated nightly row, so no actor in the sentence.
                case 'snapshot':
                    $verb = 'took a storage snapshot'; $icon = 'drive'; $tone = 'neutral';
                    $stats = $r['name'] !== '' ? $r['name'] : '';
                    if (preg_match('/^(\d+)% used/', $stats, $pm) && (int)$pm[1] >= 90) $tone = 'deny';
                    $t  = 'Drive snapshot' . ($stats !== '' ? ' — ' . $stats : '');
                    $hh = 'Drive snapshot' . ($stats !== '' ? ' — <em>' . $h($stats) . '</em>' : '');
                    break;
                default:
                    if (strpos($a, 'edited_') === 0 || strpos($a, 'renamed_') === 0 || $a === 'type_changed') {
                        $verb = 'updated'; $icon = 'ellipsis'; $tone = 'neutral';
                        $t = "$who updated $objT"; $hh = "$whoH updated $objH";
                    } else {
                        $verb = actionLabel($a); $icon = 'ellipsis'; $tone = 'neutral';
                        $t = "$who $verb $objT"; $hh = "$whoH " . $h($verb) . " $objH";
                    }
            }
            if ($r['entity_type'] === 'task' && $icon === 'ellipsis') $icon = 'checklist';
            if ($r['entity_type'] === 'email' && $icon === 'ellipsis') $icon = 'mail';
            if ($r['entity_type'] === 'email_flow' && $icon === 'ellipsis') $icon = 'mail';
            if ($r['entity_type'] === 'page' && in_array($icon, ['ellipsis', 'mail', 'photo'], true)) $icon = 'page';
            // One comment → quote it inline; several → the disclosure lists them.
            if (count($r['children']) === 1) {
                $q = $r['children'][0]['text'];
                $qShort = (function_exists('mb_strlen') && mb_strlen($q) > 240) ? rtrim(mb_substr($q, 0, 239)) . '…' : $q;
                $onSlide = !empty($r['children'][0]['slide']) ? 'on slide ' . (int)$r['children'][0]['slide'] . ': ' : '';
                $t  .= ' — ' . $onSlide . "'" . $qShort . "'";
                $hh .= ' — ' . $onSlide . '<q>' . $h($qShort) . '</q>';
            }
            $r['verb']     = $verb;
            $r['text']     = $t;
            $r['html']     = $hh;
            $r['icon']     = $icon;
            $r['tone']     = $tone;
            $r['href']     = activityDeepLink($r['_entry'], $many);
            $r['time_rel'] = relativeTime($r['time']);
            $r['time_abs'] = absoluteTime($r['time']);
        }
        unset($r);
        return $rows;
    }
}

/**
 * Render the activity feed panel HTML. $companyId optional (null = global).
 * Returns a string of HTML — caller is responsible for surrounding container.
 *
 * Signature unchanged (admin.php and index.php call it). Rows are now the
 * humanized, run-collapsed sentences from humanizeActivityRows() +
 * collapseActivityRuns(); the markup keeps the legacy class names
 * (.activity-day / .activity-row / .activity-actor / .activity-text /
 * .activity-detail / .activity-time) so existing page CSS still applies.
 */
function renderActivityFeed(PDO $pdo, $companyId = null, $limit = 20) {
    global $client;
    $entries = recentActivity($pdo, $companyId, (int)$limit * 2);
    if (!$entries) {
        return '<div class="activity-empty">No activity yet. Approvals, comments, and edits will show up here.</div>';
    }
    $h = function ($s) {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $viewerRole = isAdmin() ? 'admin' : 'client';
    $scoped = $companyId ? (is_array($client) && (int)($client['id'] ?? 0) === (int)$companyId ? $client : null) : null;
    $rows = collapseActivityRuns(humanizeActivityRows($entries, $viewerRole, $scoped));
    $rows = array_slice($rows, 0, max(1, (int)$limit));

    $out = '';
    $lastBucket = null;
    foreach ($rows as $r) {
        $bucket = dayBucket($r['time']);
        if ($bucket !== $lastBucket) {
            $out .= '<div class="activity-day">' . $h($bucket) . '</div>';
            $lastBucket = $bucket;
        }
        $actor = $r['actor'] ?: 'unknown';
        $pill  = $actor === 'admin' ? 'Joust' : ($actor === 'client' ? ($r['company_name'] !== '' ? $r['company_name'] : 'Client') : 'Unknown');
        $companyLine = ($companyId === null && $r['company_name'] !== '' && $actor !== 'client')
            ? '<span class="activity-company">' . $h($r['company_name']) . '</span> · '
            : '';
        $detailHtml = '';
        if (count($r['children']) > 1) {
            foreach ($r['children'] as $c) {
                $q = $c['text'];
                $detailHtml .= '<div class="activity-detail">' . (!empty($c['slide']) ? 'on slide ' . (int)$c['slide'] . ': ' : '') . '"' . $h(mb_substr($q, 0, 240))
                            . (mb_strlen($q) > 240 ? '…' : '') . '"</div>';
            }
        }
        $editList = $r['edits'] ? '<span class="activity-verb"> — ' . $h(implode(', ', $r['edits'])) . '</span>' : '';

        $out .= '<a class="activity-row" href="' . $h($r['href']) . '">'
              . '<span class="activity-actor activity-actor-' . $h($actor) . '">' . $h($pill) . '</span>'
              . '<span class="activity-text">'
              . $companyLine
              . '<span class="activity-target">' . $r['html'] . '</span>'
              . $editList
              . $detailHtml
              . '</span>'
              . '<span class="activity-time" title="' . $h($r['time_abs']) . '">' . $h($r['time_rel']) . '</span>'
              . '</a>';
    }
    return $out;
}

/**
 * Resolve a company's hand-entered `logo_url` into the URL to emit. Keeps a logo that
 * lives in this app's uploads/ working when the app folder is renamed, without touching
 * the row:
 *   - app-relative ('uploads/kenda-logo.png')                → basePath() . '/uploads/…'
 *   - root-rooted under a (possibly former) app folder
 *     ('/old-folder/uploads/kenda-logo.png')                  → basePath() . '/uploads/…'
 *     (uploads/ only ever exists inside the app folder, so re-rooting is always right)
 *   - anything else ('https://…', '/images/kenda.png', 'x.png') → unchanged
 * Idempotent, so it is safe to apply at more than one layer.
 */
function brandLogoUrl($url, string $slug = ''): string {
    static $cache = [];
    $url = trim((string)$url);
    $key = $url . '|' . $slug;
    if (array_key_exists($key, $cache)) return $cache[$key];

    if (preg_match('#^(?:[a-z][a-z0-9+.\-]*:|//)#i', $url)) { return $cache[$key] = $url; }     // scheme or protocol-relative
    if (preg_match('#(?:^|/)(uploads/.+)$#', $url, $m) && strpos($m[1], '..') === false) {
        $rel = $m[1];
        // 1. the file really is in this app's uploads/ → re-rooted to this folder
        if (is_file(__DIR__ . '/' . $rel)) { return $cache[$key] = basePath() . '/' . $rel; }
        // 1b. a root-rooted value whose file exists where it says (an uploads/ outside this
        //     app folder, or the former folder still holding it) → emitted as-is
        $docroot = rtrim(str_replace('\\', '/', (string)($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        if ($url[0] === '/' && $docroot !== '' && strpos($url, '..') === false && is_file($docroot . $url)) {
            return $cache[$key] = $url;
        }
        // 2. missing on disk → the bundled static/brand/<slug>.* mark, else nothing (initials)
        return $cache[$key] = brandStaticLogoUrl($slug);
    }
    if ($url !== '') { return $cache[$key] = $url; }     // '/images/x.png', 'x.png': not ours to check
    return $cache[$key] = brandStaticLogoUrl($slug);
}

/**
 * URL of the bundled fallback mark static/brand/<slug>.png|svg|jpg|jpeg|webp for a
 * company slug ('' when there is none). This is what shows for a client that has
 * no working logo_url — e.g. a client created in Studio → Clients before a logo
 * is uploaded, or a row whose old uploads/ file went missing.
 */
function brandStaticLogoUrl(string $slug): string {
    $slug = strtolower(trim($slug));
    if ($slug === '' || !preg_match('/^[a-z0-9\-]{1,60}$/', $slug)) return '';
    foreach (['png', 'svg', 'jpg', 'jpeg', 'webp'] as $ext) {
        if (is_file(__DIR__ . '/static/brand/' . $slug . '.' . $ext)) { return staticUrl('brand/' . $slug . '.' . $ext); }
    }
    return '';
}

/** Root-rooted URL of the Joust mark (static/brand/joust.png), '' when the file is missing. */
function joustLogoUrl(string $variant = ''): string {
    $name = 'joust' . ($variant !== '' ? '-' . preg_replace('/[^0-9]/', '', $variant) : '') . '.png';
    return is_file(__DIR__ . '/static/brand/' . $name) ? staticUrl('brand/' . $name) : '';
}

/**
 * The Joust avatar (same 36px rounded square as clientAvatar()): the bundled
 * static/brand/joust.png, or an orange "J" when the file is missing. Used for the
 * admin actor in comment threads / the activity feed, and as the admin seat's brand mark: the
 * sidebar brand (partials/tabbar.php), the nav bar's trailing slot on unscoped admin pages and
 * the phone nav eyebrow (partials/navbar.php). $alt '' when a visible "Joust Media" sits beside it.
 * The mark is round (transparent corners), so .ui-avatar--joust draws it as a circle with a
 * light backing ring in dark mode (static/css/base.css).
 */
function joustAvatar(string $class = '', string $alt = 'Joust Media'): string {
    $cls = trim('ui-avatar ui-avatar--joust ' . $class);
    $src = joustLogoUrl();
    if ($src !== '') {
        return '<img class="' . esc($cls) . '" src="' . esc($src) . '" alt="' . esc($alt) . '" width="36" height="36" decoding="async" data-joust-logo>';
    }
    return '<span class="' . esc($cls . ' ui-avatar--initial') . '"' . ($alt !== '' ? ' aria-label="' . esc($alt) . '"' : ' aria-hidden="true"') . ' data-joust-logo>J</span>';
}

/**
 * Avatar for an activity actor: 'admin' → the Joust mark, 'client' → the company's
 * logo / initials (clientAvatar()), anything else → nothing.
 */
function actorAvatar(string $actor, $client = null, string $class = ''): string {
    $actor = strtolower(trim($actor));
    if ($actor === 'admin') return joustAvatar($class);
    if ($actor === 'client') {
        if (empty($client) || empty($client['name'])) return '';
        return clientAvatar($client, $class);
    }
    return '';
}

/**
 * <link rel="icon"> / apple-touch-icon tags for the Joust mark (static/brand/joust*.png).
 * Shared by renderAppHead(), partials/layout-top.php and login.php (which builds the
 * same URLs itself because it does not load helpers.php).
 */
function appIconTags(): string {
    $out = '';
    $big = joustLogoUrl(); $touch = joustLogoUrl('180'); $small = joustLogoUrl('32');
    if ($small !== '') $out .= '<link rel="icon" type="image/png" sizes="32x32" href="' . esc($small) . '">' . "\n";
    if ($big !== '')   $out .= '<link rel="icon" type="image/png" sizes="512x512" href="' . esc($big) . '">' . "\n";
    if ($touch !== '') $out .= '<link rel="apple-touch-icon" sizes="180x180" href="' . esc($touch) . '">' . "\n";
    if ($out !== '')   $out .= '<meta name="application-name" content="Joust Portal">' . "\n"
                             . '<meta name="apple-mobile-web-app-title" content="Joust">' . "\n";
    return $out;
}

/**
 * window.AppAvatars = {admin: <html>, client: <html>} so the page scripts (posts.js,
 * assets.js, emails.js) can append a freshly sent bubble with the same avatar markup
 * commentBubble() renders server-side. 'client' is '' on unscoped pages.
 */
function avatarScriptTag($client = null): string {
    $data = ['admin' => joustAvatar('ui-avatar--xs'), 'client' => !empty($client['name']) ? clientAvatar($client, 'ui-avatar--xs') : '',
             'names' => ['client' => !empty($client['name']) ? (string)$client['name'] : '']];   // App.bubbleWho(): the client's name on the admin seat
    return '<script>window.AppAvatars = ' . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>' . "\n";
}

/**
 * Render the brand block (logo + name) for the client topbar.
 * Falls back to a "J" mark when unscoped or when the client has no logo.
 */
function renderBrand($client, $sub = '') {
    $h = function ($s) {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $logoUrl = brandLogoUrl($client['logo_url'] ?? '', (string)($client['slug'] ?? ''));
    $name    = $client ? $client['name'] : 'Joust Media';

    $mark = $logoUrl
        ? '<img class="brand-logo" src="' . $h($logoUrl) . '" alt="' . $h($name) . ' logo">'
        : '<div class="brand-mark">J</div>';

    $subHtml = $sub !== '' ? '<span class="brand-sub">' . $h($sub) . '</span>' : '';

    return '<div class="brand">' . $mark . '<span class="brand-name">' . $h($name) . '</span>' . $subHtml . '</div>';
}

// =====================================================================
// New shell (static/ + partials/) — see partials/layout-top.php for the
// page-level usage; the functions below are what the legacy pages call.
// =====================================================================

/**
 * 36px rounded-square client avatar: the logo when the company has one,
 * otherwise the first letter of the name on a tertiary fill. Unscoped → "J".
 */
if (!function_exists('clientAvatar')) {
    function clientAvatar($client, string $class = ''): string {
        $name = !empty($client['name']) ? (string)$client['name'] : 'Joust Media';
        $logo = brandLogoUrl($client['logo_url'] ?? '', (string)($client['slug'] ?? ''));   // DB value → uploads/ → static/brand/<slug> → ''
        $cls  = trim('ui-avatar ' . $class);
        if ($logo !== '') {
            return '<img class="' . esc($cls) . '" src="' . esc($logo) . '" alt="' . esc($name) . '" width="36" height="36" loading="lazy">';
        }
        $initial = function_exists('mb_substr') ? mb_substr($name, 0, 1, 'UTF-8') : substr($name, 0, 1);
        $initial = function_exists('mb_strtoupper') ? mb_strtoupper($initial, 'UTF-8') : strtoupper($initial);
        return '<span class="' . esc($cls . ' ui-avatar--initial') . '" aria-label="' . esc($name) . '">' . esc($initial) . '</span>';
    }
}

/** Root-rooted URL for a file under static/, cache-busted by mtime. */
function staticUrl(string $path): string {
    $path = ltrim($path, '/');
    $file = __DIR__ . '/static/' . $path;
    $v    = is_file($file) ? (string)filemtime($file) : '';
    return basePath() . '/static/' . $path . ($v !== '' ? '?v=' . $v : '');
}

/** The four shared stylesheets, in cascade order. */
function appStylesheets(): string {
    $out = '';
    foreach (['tokens', 'base', 'components', 'motion'] as $name) {
        $out .= '<link rel="stylesheet" href="' . esc(staticUrl('css/' . $name . '.css')) . '">' . "\n";
    }
    return $out;
}

/** app.js — deferred so it can sit in <head> on legacy pages. */
function appScript(): string {
    return '<script src="' . esc(staticUrl('js/app.js')) . '" defer></script>' . "\n";
}

/**
 * Appearance (Light / Dark / Auto) — the visitor's choice lives in
 * localStorage['portal.theme'] ('light' | 'dark'; absent = Auto, follow the device).
 *
 * themeBootScript() is an inline <script> that must sit in <head> BEFORE the
 * stylesheets: it copies the stored choice onto <html data-theme> before first
 * paint (no flash) and pins the theme-color metas to match. A page that already
 * pins data-theme server-side (the legacy tool pages) is marked data-theme-pinned
 * and left alone. App.theme (app.js) switches live and keeps the metas in sync.
 * login.php does not load helpers.php and carries a copy of the same script.
 */
function themeBootScript(): string {
    return '<script data-theme-boot>(function(){var d=document.documentElement;if(d.hasAttribute("data-theme")){d.setAttribute("data-theme-pinned","");return;}'
         . 'try{var t=localStorage.getItem("portal.theme");if(t==="light"||t==="dark"){d.setAttribute("data-theme",t);'
         . 'var c=t==="dark"?"#000000":"#F2F2F7",m=document.querySelectorAll(\'meta[name="theme-color"]\');for(var i=0;i<m.length;i++)m[i].setAttribute("content",c);}}catch(e){}})();</script>' . "\n";
}

/**
 * The compact sun / moon / auto button for the nav bar's trailing slot (and the
 * login page). All three glyphs are in the markup; tokens/components.css shows
 * the one matching <html data-theme> so the icon is right before app.js runs.
 * App.theme sets the aria-label / title to the current state and cycles
 * Light → Dark → Auto on click.
 */
function themeToggleButton(string $class = ''): string {
    $cls = trim('ui-btn ui-btn--gray ui-btn--icon ui-theme-toggle ' . $class);
    return '<button type="button" class="' . esc($cls) . '" data-theme-toggle aria-label="Appearance" title="Appearance: Light, Dark or Auto">'
         . icon('sun') . icon('moon') . icon('sun-moon')
         . '</button>';
}

/**
 * The full Appearance segmented control (Light · Dark · Auto). No segment is
 * active server-side (the choice is client-side); components.css marks the
 * matching one from <html data-theme> and App.theme keeps aria-selected right.
 */
function appearanceControl(array $opts = []): string {
    $items = [
        ['label' => 'Light', 'value' => 'light', 'attrs' => ['data-theme-value' => 'light', 'title' => 'Always light']],
        ['label' => 'Dark',  'value' => 'dark',  'attrs' => ['data-theme-value' => 'dark',  'title' => 'Always dark']],
        ['label' => 'Auto',  'value' => 'auto',  'attrs' => ['data-theme-value' => 'auto',  'title' => 'Follow your device']],
    ];
    $cls = trim('ui-theme-control ' . ($opts['class'] ?? ''));
    return segmented($items, ['class' => $cls, 'auto' => !empty($opts['auto']), 'label' => 'Appearance']);
}

/**
 * Everything a legacy page needs in its existing <head> to render inside the
 * new shell: the appearance boot script, color-scheme/theme-color metas, the
 * stylesheets and app.js. (New pages use partials/layout-top.php instead.)
 */
function renderAppHead(): string {
    global $client;
    return "\n" . '<meta name="color-scheme" content="light dark">' . "\n"
         . '<meta name="theme-color" content="#F2F2F7" media="(prefers-color-scheme: light)">' . "\n"
         . '<meta name="theme-color" content="#000000" media="(prefers-color-scheme: dark)">' . "\n"
         . themeBootScript()
         . '<meta name="format-detection" content="telephone=no">' . "\n"
         . appIconTags()
         . appStylesheets()
         . appScript()
         . avatarScriptTag($client ?? null);
}

/**
 * Nav bar + role-aware tab bar as one HTML string. Safe to call from any
 * page scope: the partials get $pdo/$client/$role via `global` here.
 *
 *   $opts: 'subtitle' (eyebrow), 'back' (['href','label']), 'leading' (HTML),
 *          'trailing' (HTML; default client avatar; '' hides),
 *          'links' ([['label','href','primary']]), 'wide' (bool),
 *          'width' ('900px' — content column to align the nav with),
 *          'active' (tab id), 'tabs' (bool; default: client scoped or admin)
 */
function renderAppChrome(string $pageTitle, array $opts = []): string {
    global $pdo, $client, $clientSlug, $role;

    $navSubtitle = isset($opts['subtitle']) ? (string)$opts['subtitle'] : '';
    $navBack     = isset($opts['back']) && is_array($opts['back']) ? $opts['back'] : null;
    $navLeading  = isset($opts['leading']) ? (string)$opts['leading'] : '';
    $navTrailing = array_key_exists('trailing', $opts) ? $opts['trailing'] : null;
    $navLinks    = isset($opts['links']) && is_array($opts['links']) ? $opts['links'] : [];
    $navWide     = !empty($opts['wide']);
    $navWidth    = isset($opts['width']) && preg_match('/^\d{2,4}px$/', (string)$opts['width']) ? (string)$opts['width'] : '';
    $activeTab   = isset($opts['active']) ? $opts['active'] : null;
    $showTabs    = array_key_exists('tabs', $opts) ? (bool)$opts['tabs'] : (!empty($client) || isAdmin());

    ob_start();
    include __DIR__ . '/partials/navbar.php';
    if ($showTabs) {
        include __DIR__ . '/partials/tabbar.php';
    }
    return (string)ob_get_clean();
}

// Tire asset series helpers (hasTireSeries, syncTireSeries, tireImageSrc/Thumb/Path, …).
// Function definitions only — no DB work at load; see scratchpad tire-series-design.md.
require_once __DIR__ . '/tire-series-lib.php';

// Emails module helpers (hasEmailsTable, companyHasEmails, emailsForCompany, …).
// Function definitions only — no DB work at load; see scratchpad emails-design.md.
require_once __DIR__ . '/emails-lib.php';

// Google Drive storage view (hasDriveTables, driveLatestSnapshot, driveClients, driveCandidates, …).
// Function definitions only — no DB work at load; see scratchpad drive-design.md.
require_once __DIR__ . '/drive-lib.php';

// Image previews (previewUrl, previewImgAttrs, previewAfterStore, previewDelete, …): sm 480 / lg 1600 derivatives
// in <dir>/.thumbs/. Function definitions only — no DB work at load; see scratchpad previews-design.md.
require_once __DIR__ . '/preview-lib.php';

// Render-side wrappers over preview-lib.php: pvImg() / pvUrls() / pvSizes() (sm tiles, lg viewer). Definitions only.
require_once __DIR__ . '/preview-ui.php';

// Notifications (named authors, internal notes, Slack / email outbox) and the Joust-side status transitions shared
// by the portal endpoints and the Slack buttons. Function definitions only.
require_once __DIR__ . '/transitions-lib.php';
require_once __DIR__ . '/notify-lib.php';

// Email through Google (Gmail API transport, OAuth, inbound replies), client notification emails (Ready for review /
// Joust replied / Live, preferences, unsubscribe) and tracking (Joust Inbox, unread markers, weekly report).
// Function definitions only.
require_once __DIR__ . '/gmail-lib.php';
require_once __DIR__ . '/client-notify-lib.php';
require_once __DIR__ . '/tracking-lib.php';
require_once __DIR__ . '/redo-lib.php';         // the Redo queue (migrate.php 52): redoMark / redoAfterReplace / redoItems …
require_once __DIR__ . '/comment-edit-lib.php'; // comment editing (migrate.php 53): commentEditApply / commentRevisionMeta / the Slack update …
require_once __DIR__ . '/sentback-lib.php';     // the client's "Sent back" (its Needs changes items): counts, lists, the sheet panel, Home
require_once __DIR__ . '/trash-lib.php';        // the Trash (migrate.php 54): trashMove / trashRestore / trashAnd() filters …
