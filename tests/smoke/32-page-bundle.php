<?php
/**
 * Pages: self-unpacking "standalone HTML" exports (pages-lib.php pageUnpackBundle; no migration).
 *
 * Kenda's bear-claw.html (31 MB) is such a file: a thumbnail + an "Unpacking..." loader script, every asset
 * base64 (JS / CSS / fonts gzipped) in JSON <script type="__bundler/manifest">, the real page a JSON string in
 * <script type="__bundler/template"> referring to the assets by uuid. It has no data: URI, so the old
 * extraction found nothing: the HTML stayed tens of MB (preview off, ModSecurity 500 on the host) and
 * "Extract embedded images" answered "Nothing to extract". Now the upload (single + chunked) and the
 * extract_inline button unpack it into assets/ files + the plain page.
 */
require __DIR__ . '/lib.php';

const PU = 'page-upload.php?client=kenda';
$media = (getenv('MEDIA_DIR') ?: ((getenv('PORTAL_TEST_ROOT') ?: '/tmp/portal-test') . '/site/media'));
$GLOBALS['media'] = $media;
function mediaUrl(string $rel): string { return preg_replace('#/portal$#', '', base()) . '/media/' . ltrim($rel, '/'); }

const U_LOGO = '11111111-1111-4111-8111-111111111111';
const U_PHOTO = '22222222-2222-4222-8222-222222222222';
const U_CSS = '33333333-3333-4333-8333-333333333333';
const U_JS = '44444444-4444-4444-8444-444444444444';
const U_FONT = '55555555-5555-4555-8555-555555555555';
const U_MP3 = '66666666-6666-4666-8666-666666666666';
const U_ODD = '77777777-7777-4777-8777-777777777777';
const U_SVG = '88888888-8888-4888-8888-888888888888';
const U_PHPJS = '99999999-9999-4999-8999-999999999999';
const U_PAGE = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

function pngBytes(): string { $im = imagecreatetruecolor(120, 40); imagefill($im, 0, 0, imagecolorallocate($im, 216, 30, 38)); ob_start(); imagepng($im); return (string)ob_get_clean(); }
function jpgBytes(): string { return (string)file_get_contents(tmpImage('bear claw photo', 800, 500)); }
function cssText(): string { return "body{background:#0a0a0a;color:#fff}\n.hero h1{font-family:'BC Display';letter-spacing:4px}\n"; }
function jsText(): string { return "document.getElementById('js').textContent='ran:'+(window.__resources&&window.__resources.logo);"; }
function fontBytes(): string { return 'wOF2' . str_repeat("\x00\x01\x02\x03", 64); }
function mp3Bytes(): string { return 'ID3' . "\x03\x00\x00\x00\x00\x00\x00" . str_repeat("\xFF\xFB\x90\x00", 200); }

/** A bundle in the export's exact island format (the loader script is irrelevant to the server; a stand-in keeps it short). */
function bundle(array $opts = []): string {
    $m = [];
    $add = static function (string $uuid, string $bytes, string $mime, bool $gz) use (&$m) {
        $m[$uuid] = ['mime' => $mime, 'compressed' => $gz, 'data' => base64_encode($gz ? gzencode($bytes) : $bytes)];
    };
    $add(U_LOGO, pngBytes(), 'image/png', false);
    $add(U_PHOTO, $opts['photo'] ?? jpgBytes(), 'image/jpeg', false);
    $add(U_CSS, cssText(), 'text/css', true);
    $add(U_JS, jsText(), 'application/javascript', true);
    $add(U_FONT, fontBytes(), 'font/woff2', true);
    $add(U_MP3, mp3Bytes(), 'audio/mpeg', false);
    $add(U_ODD, 'opaque-bytes-of-an-unknown-type', 'application/x-bear', false);
    $add(U_SVG, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'image/svg+xml', true);
    $add(U_PHPJS, "var a = 1; // <?php echo 'x'; ?>", 'application/javascript', true);
    $pageOrder = [];
    $frame = '';
    if (!empty($opts['nested'])) {
        $inner = '<!DOCTYPE html><html><head><title>Inner</title></head><body><img id="inner-logo" src="' . U_LOGO . '"></body></html>';
        $innerBundle = '<!DOCTYPE html><html><head></head><body><script>/* loader */</script>'
            . '<script type="__bundler/manifest">{}</script>'
            . '<script type="__bundler/template">' . str_replace('</', '<\/', json_encode($inner)) . '</script></body></html>';
        $add(U_PAGE, $innerBundle, 'text/html', true);
        $pageOrder = [U_PAGE];
        $frame = '<iframe src="about:blank#' . U_PAGE . '"></iframe>';
    }
    $template = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Bear Claw — Kenda</title>'
        . '<link rel="stylesheet" href="' . U_CSS . '" integrity="sha384-abc" crossorigin="anonymous">'
        . '<style>@font-face{font-family:\'BC Display\';src:url(' . U_FONT . ') format(\'woff2\')}</style></head>'
        . '<body><section class="hero" style="background-image:url(\'' . U_PHOTO . '\')"><img id="logo" src="' . U_LOGO . '" alt="Kenda"><h1>BEAR CLAW</h1>'
        . '<span id="js">no js</span><audio src="' . U_MP3 . '"></audio><img id="odd" src="' . U_ODD . '"><img id="svg" src="' . U_SVG . '"></section>'
        . $frame . '<script src="' . U_PHPJS . '"></script><script src="' . U_JS . '"></script></body></html>';
    $manifest = $opts['manifest'] ?? json_encode($m);
    return "<!DOCTYPE html>\n<html>\n<head>\n <meta charset=\"utf-8\">\n <title>Bear Claw — Kenda</title>\n</head>\n<body>\n"
        . " <div id=\"__bundler_thumbnail\"><svg viewBox=\"0 0 10 10\"></svg></div>\n <div id=\"__bundler_loading\">Unpacking...</div>\n"
        . " <script>document.addEventListener('DOMContentLoaded', async function () { /* the export's loader */ });</script>\n"
        . " <script type=\"__bundler/manifest\">\n" . $manifest . "\n </script>\n"
        . ($pageOrder ? " <script type=\"__bundler/page_order\">" . json_encode($pageOrder) . "</script>\n" : '')
        . " <script type=\"__bundler/template\">\n" . str_replace('</', '<\/', json_encode($template)) . "\n </script>\n"
        . " <script type=\"__bundler/ext_resources\">" . json_encode([['id' => 'logo', 'uuid' => U_LOGO]]) . "</script>\n</body>\n</html>\n";
}
function bundleFile(string $body, string $name = 'bear-claw.html'): string {
    $dir = sys_get_temp_dir() . '/smoke_bundle_' . bin2hex(random_bytes(3));
    @mkdir($dir, 0777, true);
    file_put_contents($dir . '/' . $name, $body);
    return $dir . '/' . $name;
}
/** Create an upload page for Kenda through add-page.php (the real form) → [id, slug]. */
function newPage(string $title): array {
    status(post('add-page.php?client=kenda', ['action' => 'create', 'title' => $title, 'source' => 'upload', 'status' => 'draft']), 302, 'create');
    $row = rows("SELECT id, slug FROM pages WHERE company_id = 1 AND title = ? ORDER BY id DESC LIMIT 1", [$title])[0];
    return [(int)$row['id'], (string)$row['slug']];
}
function upload(int $pageId, string $file, string $role = 'admin'): array {
    return post(PU, ['action' => 'upload', 'client' => 'kenda', 'page_id' => $pageId], $role, ['file' => $file]);
}
function chunkedUpload(array $fields, string $file, int $pieces = 3): array {
    $bytes = file_get_contents($file); $size = strlen($bytes);
    $init = status(post(PU, $fields + ['action' => 'chunk_init', 'name' => basename($file), 'size' => $size, 'type' => 'text/html']), 200, 'chunk_init');
    $id = (string)$init['json']['upload_id'];
    $piece = (int)ceil($size / $pieces);
    for ($i = 0, $off = 0; $off < $size; $i++, $off += $piece) {
        $part = sys_get_temp_dir() . "/smoke_bundle_part_{$i}.bin";
        file_put_contents($part, substr($bytes, $off, $piece));
        status(post(PU, ['action' => 'chunk_put', 'upload_id' => $id, 'index' => $i, 'offset' => $off, 'client' => 'kenda'], 'admin', ['file' => $part]), 200, "piece {$i}");
    }
    return post(PU, ['action' => 'chunk_finish', 'upload_id' => $id, 'client' => 'kenda']);
}
function assetName(string $bytes, string $ext): string { return substr(sha1($bytes), 0, 12) . '.' . $ext; }

test('upload: a self-unpacking export is unpacked into assets/ files + the plain page', function () use ($media) {
    [$id, $slug] = newPage('Bear Claw');
    $photo = jpgBytes();
    $src = bundle(['photo' => $photo]);
    $r = status(upload($id, bundleFile($src)), 200)['json'];
    $ex = $r['extract'];
    ok(is_array($ex['bundle']) && $ex['bundle']['ok'] === true, 'bundle unpacked');
    is($ex['bundle']['assets'], 6, 'png, jpg, css, js, woff2, mp3 as files');
    is($ex['bundle']['inlined'], 3, 'unknown type, scripted SVG, JS with a PHP tag kept inline');
    has($ex['summary'], 'Unpacked the self-unpacking page into 6 files');
    is($ex['html_bytes_before'], strlen($src));
    ok($ex['html_bytes_after'] < 3000, 'the stored page is small: ' . $ex['html_bytes_after']);
    $dir = "$media/pages/kenda/$slug";
    $html = (string)file_get_contents("$dir/bear-claw.html");
    is(strlen($html), $ex['html_bytes_after']);
    hasNot($html, '__bundler', 'no loader / islands left');
    hasNot($html, 'Unpacking...');
    foreach ([U_LOGO, U_PHOTO, U_CSS, U_JS, U_FONT, U_MP3, U_ODD, U_SVG, U_PHPJS] as $u) hasNot($html, $u, "uuid $u replaced");
    $logo = assetName(pngBytes(), 'png');
    has($html, '<img id="logo" src="assets/' . $logo . '"');
    has($html, "url('assets/" . assetName($photo, 'jpg') . "')");
    has($html, '<link rel="stylesheet" href="assets/' . assetName(cssText(), 'css') . '">', 'integrity + crossorigin dropped like the loader does');
    has($html, 'src:url(assets/' . assetName(fontBytes(), 'woff2') . ')');
    has($html, '<script src="assets/' . assetName(jsText(), 'js') . '"></script>');
    has($html, '<audio src="assets/' . assetName(mp3Bytes(), 'mp3') . '">');
    has($html, '<img id="odd" src="data:application/x-bear;base64,' . base64_encode('opaque-bytes-of-an-unknown-type') . '"');
    has($html, '<img id="svg" src="data:image/svg+xml;base64,');
    hasNot($html, '<?php', 'a PHP tag never lands in plain text');
    has($html, '<head><script>window.__resources = {"logo":"assets/' . $logo . '"}; window.__resourceBlobs = {};</script><meta charset="utf-8">');
    // the files: exact bytes (gunzipped), 0644, registered in page_files; nothing with a PHP tag on disk
    is((string)file_get_contents("$dir/assets/" . assetName(cssText(), 'css')), cssText());
    is((string)file_get_contents("$dir/assets/" . assetName($photo, 'jpg')), $photo);
    is(decoct(fileperms("$dir/assets/$logo") & 0777), '644');
    is(count(glob("$dir/assets/*")), 6);
    foreach (glob("$dir/assets/*") as $f) ok(strpos((string)file_get_contents($f), '<?php') === false, basename($f) . ' has no PHP tag');
    $files = array_column(rows("SELECT filename, size FROM page_files WHERE page_id = ?", [$id]), 'size', 'filename');
    is(count($files), 7);
    is((int)$files['bear-claw.html'], strlen($html), 'the recorded size is the unpacked page');
    is((int)$files['assets/' . $logo], strlen(pngBytes()));
    is(q1("SELECT entry FROM pages WHERE id = ?", [$id]), 'bear-claw.html');
    has((string)q1("SELECT detail FROM activity_log WHERE entity_type = 'page' AND entity_id = ? AND action = 'uploaded' ORDER BY id DESC LIMIT 1", [$id]), 'Unpacked the self-unpacking page');
    // served statically, small, and the sheet frames it again (no "Preview off", no size warning)
    $v = status(get(mediaUrl("pages/kenda/$slug/bear-claw.html"), 'anon'), 200);
    is(strlen($v['body']), strlen($html));
    status(get(mediaUrl("pages/kenda/$slug/assets/" . assetName(jsText(), 'js')), 'anon'), 200);
    $sheet = status(get('pages.php?client=kenda&page=' . $id . '&partial=1'), 200)['body'];
    has($sheet, 'data-preview-frame');
    hasNot($sheet, 'data-preview-large');
    hasNot($sheet, 'data-page-extract');
    has($sheet, 'data-server-check="ok"');
});

test('upload again: content-addressed, the same files are reused', function () use ($media) {
    [$id, $slug] = newPage('Bear Claw again');
    $f = bundleFile(bundle(['photo' => $photo = jpgBytes()]));
    status(upload($id, $f), 200);
    $before = glob("$media/pages/kenda/$slug/assets/*");
    $r = status(upload($id, bundleFile(bundle(['photo' => $photo]))), 200)['json'];
    is($r['file']['replaced'], 1);
    is($r['extract']['bundle']['assets'], 6);
    is(glob("$media/pages/kenda/$slug/assets/*"), $before);
    is((int)q1("SELECT COUNT(*) FROM page_files WHERE page_id = ?", [$id]), 7);
});

test('chunked upload (the path a 31 MB file takes) unpacks at finish', function () use ($media) {
    [$id, $slug] = newPage('Bear Claw chunked');
    // ~2.4 MB of photo noise so the file is well over the 400 KB warning line
    $im = imagecreatetruecolor(1600, 1000);
    for ($i = 0; $i < 30000; $i++) imagesetpixel($im, random_int(0, 1599), random_int(0, 999), imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
    ob_start(); imagejpeg($im, null, 100); $photo = (string)ob_get_clean();
    $src = bundle(['photo' => $photo]);
    ok(strlen($src) > 400 * 1024, 'fixture is large: ' . strlen($src));
    $r = status(chunkedUpload(['client' => 'kenda', 'page_id' => $id], bundleFile($src), 4), 200)['json'];
    ok($r['extract']['bundle']['ok'] ?? false, 'unpacked at chunk_finish');
    ok($r['file']['size'] < 3000, 'stored page size ' . $r['file']['size']);
    is((string)file_get_contents("$media/pages/kenda/$slug/assets/" . assetName($photo, 'jpg')), $photo);
});

test('nested page bundles (page_order + about:blank#uuid frames) become their own unpacked HTML', function () use ($media) {
    [$id, $slug] = newPage('Bear Claw nested');
    $r = status(upload($id, bundleFile(bundle(['nested' => true]))), 200)['json'];
    is($r['extract']['bundle']['pages'], 1);
    $html = (string)file_get_contents("$media/pages/kenda/$slug/bear-claw.html");
    ok((bool)preg_match('#<iframe src="assets/([0-9a-f]{12})\.html"></iframe>#', $html, $m), 'frame points at the unpacked page');
    $inner = (string)file_get_contents("$media/pages/kenda/$slug/assets/{$m[1]}.html");
    has($inner, '<title>Inner</title>');
    has($inner, '<img id="inner-logo" src="' . assetName(pngBytes(), 'png') . '">', 'a sibling in assets/: a bare name');
    hasNot($inner, '__bundler');
    ok((int)q1("SELECT COUNT(*) FROM page_files WHERE page_id = ? AND filename = ?", [$id, "assets/{$m[1]}.html"]) === 1, 'registered');
});

test('a bundle that cannot be read is kept as uploaded and says so', function () use ($media) {
    [$id, $slug] = newPage('Bear Claw broken');
    $src = bundle(['manifest' => '{"11111111-1111-4111-8111-111111111111":{"mime":"image/png","data":']);
    $r = status(upload($id, bundleFile($src)), 200)['json'];
    is($r['extract']['bundle']['ok'], false);
    has($r['extract']['summary'], 'Could not unpack this self-unpacking page');
    is((string)file_get_contents("$media/pages/kenda/$slug/bear-claw.html"), $src);
    ok(!is_dir("$media/pages/kenda/$slug/assets"), 'nothing written');
});

test('"Extract embedded images" unpacks a bundle uploaded before this fix', function () use ($media) {
    [$id, $slug] = newPage('Bear Claw old upload');
    $src = bundle();
    $dir = "$media/pages/kenda/$slug";
    @mkdir($dir, 0755, true);
    file_put_contents("$dir/bear-claw.html", $src);
    db()->prepare("INSERT INTO page_files (page_id, filename, size) VALUES (?, 'bear-claw.html', ?)")->execute([$id, strlen($src)]);
    db()->prepare("UPDATE pages SET entry = 'bear-claw.html' WHERE id = ?")->execute([$id]);
    // the old state: the sheet offers the button and turns the preview off (the file is "large" by the recorded size only
    // when over 400 KB, so check the reply instead)
    $r = status(post(PU, ['action' => 'extract_inline', 'client' => 'kenda', 'page_id' => $id]), 200)['json'];
    is($r['totals']['extracted'], 6 + 0, 'six files from the manifest');
    has($r['summary'], 'unpacked the self-unpacking page into 6 files');
    hasNot((string)file_get_contents("$dir/bear-claw.html"), '__bundler');
    is((int)q1("SELECT size FROM page_files WHERE page_id = ? AND filename = 'bear-claw.html'", [$id]), filesize("$dir/bear-claw.html"));
    is((int)q1("SELECT COUNT(*) FROM activity_log WHERE entity_type = 'page' AND entity_id = ? AND action = 'extracted_assets'", [$id]), 1);
    // idempotent: a second run finds a plain page
    $r = status(post(PU, ['action' => 'extract_inline', 'client' => 'kenda', 'page_id' => $id]), 200)['json'];
    is($r['totals']['extracted'], 0);
});

test('plain HTML is untouched by the unpacker (bundle null); a page merely mentioning __bundler is not a bundle', function () use ($media) {
    [$id, $slug] = newPage('Plain page');
    $body = '<!DOCTYPE html><html><head><title>x</title></head><body><p>See __bundler/manifest in the docs.</p></body></html>';
    $r = status(upload($id, bundleFile($body, 'index.html')), 200)['json'];
    is($r['extract']['bundle'], null);
    is((string)file_get_contents("$media/pages/kenda/$slug/index.html"), $body);
});

test('audio files upload (mp3 / m4a / ogg / wav) and are sniffed; seats unchanged', function () {
    [$id] = newPage('Audio page');
    $mp3 = bundleFile(mp3Bytes(), 'theme.mp3');
    is(status(upload($id, $mp3), 200)['json']['file']['name'], 'theme.mp3');
    status(upload($id, bundleFile('<html>not audio</html>', 'fake.mp3')), 422);
    status(upload($id, bundleFile("OggS\x00\x02" . str_repeat("\x00", 40), 'a.ogg')), 200);
    status(upload($id, bundleFile("RIFF\x24\x00\x00\x00WAVEfmt " . str_repeat("\x00", 20), 'a.wav')), 200);
    status(upload($id, bundleFile(bundle()), 'client'), 403);
    status(upload($id, $mp3, 'anon'), 403);
    has(get('add-page.php?client=kenda&edit=' . $id)['body'], '.mp3,.m4a,.ogg,.wav');
});

// ---------------------------------------------------------------------
// Unpack limits (pages-lib.php PAGE_UNPACK_*): 64 MB per file, 400 MB per unpack, 2,000 files, 1 GB left free.
// ---------------------------------------------------------------------

function uuidN(int $i): string { return sprintf('%08x-0000-4000-8000-%012x', $i, $i); }
/** A bundle from raw manifest entries ([uuid => [mime, compressed, data]]) around a one-line page. */
function rawBundle(array $manifest, string $body = '<p>x</p>', array $pageOrder = []): string {
    $template = '<!DOCTYPE html><html><head><title>Raw</title></head><body>' . $body . '</body></html>';
    return "<!DOCTYPE html>\n<html><head></head><body><div id=\"__bundler_loading\">Unpacking...</div>\n"
        . '<script type="__bundler/manifest">' . json_encode($manifest) . "</script>\n"
        . ($pageOrder ? '<script type="__bundler/page_order">' . json_encode($pageOrder) . "</script>\n" : '')
        . '<script type="__bundler/template">' . str_replace('</', '<\/', json_encode($template)) . "</script>\n</body></html>\n";
}
/** Every file under the page folder except the uploaded HTML itself. */
function pageLeftovers(string $dir, string $keep): array {
    $left = [];
    if (!is_dir($dir)) return $left;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) { $rel = substr($f->getPathname(), strlen($dir) + 1); if ($rel !== $keep) $left[] = $rel; }
    return $left;
}
function assertRefusedKept(array $r, string $dir, string $src, int $id, string $why): void {
    $ex = $r['extract'];
    has((string)$ex['summary'], 'Page too large to unpack — kept original', 'the upload row says so');
    has((string)$ex['limit'], $why);
    is($ex['extracted'], 0);
    ok($ex['skipped'] > 0, 'counted so the row shows the message');
    is($ex['files'], []);
    is((string)file_get_contents("$dir/bear-claw.html"), $src, 'the original HTML is kept byte for byte');
    is(pageLeftovers($dir, 'bear-claw.html'), [], 'nothing else left on disk');
    is(array_column(rows("SELECT filename FROM page_files WHERE page_id = ?", [$id]), 'filename'), ['bear-claw.html']);
}

test('limits: a gzip bomb (8 × 60 MB of zeros in < 1 MB) is refused before anything is written; the original is kept', function () use ($media) {
    [$id, $slug] = newPage('Bear Claw bomb');
    $m = [];
    for ($i = 0; $i < 8; $i++) {
        $m[uuidN($i)] = ['mime' => 'application/javascript', 'compressed' => true, 'data' => base64_encode(gzencode("/*$i*/" . str_repeat("\0", 60 * 1048576), 9))];
    }
    $src = rawBundle($m);
    ok(strlen($src) < 1048576, 'the upload is small: ' . strlen($src));
    $r = status(upload($id, bundleFile($src)), 200)['json'];
    is($r['extract']['bundle']['ok'], false);
    is($r['extract']['bundle']['limit'], true);
    assertRefusedKept($r, "$media/pages/kenda/$slug", $src, $id, 'more than 400 MB');
    has((string)q1("SELECT detail FROM activity_log WHERE entity_type = 'page' AND entity_id = ? AND action = 'uploaded' ORDER BY id DESC LIMIT 1", [$id]), 'Page too large to unpack');
    // the button path refuses it the same way
    $x = status(post(PU, ['action' => 'extract_inline', 'client' => 'kenda', 'page_id' => $id]), 200)['json'];
    has($x['summary'], 'page too large to unpack — kept original');
    is(pageLeftovers("$media/pages/kenda/$slug", 'bear-claw.html'), []);
});

test('limits: one file over 64 MB once inflated is left out with a warning, the rest unpacks', function () use ($media) {
    [$id, $slug] = newPage('Bear Claw one huge');
    $m = [uuidN(1) => ['mime' => 'image/png', 'compressed' => false, 'data' => base64_encode(pngBytes())],
          uuidN(2) => ['mime' => 'application/javascript', 'compressed' => true, 'data' => base64_encode(gzencode(str_repeat("\0", 65 * 1048576), 9))]];
    $r = status(upload($id, bundleFile(rawBundle($m, '<img src="' . uuidN(1) . '"><script src="' . uuidN(2) . '"></script>'))), 200)['json'];
    $ex = $r['extract'];
    is($ex['bundle']['ok'], true);
    is($ex['bundle']['too_large'], 1);
    is($ex['bundle']['assets'], 1);
    has($ex['summary'], '1 file over 64 MB left out');
    is(pageLeftovers("$media/pages/kenda/$slug", 'bear-claw.html'), ['assets', 'assets/' . assetName(pngBytes(), 'png')]);
});

test('limits: more than 2,000 files is refused (nothing written); exactly 2,000 unpacks', function () use ($media) {
    [$id, $slug] = newPage('Bear Claw many');
    $m = [];
    for ($i = 0; $i < 2001; $i++) $m[uuidN($i)] = ['mime' => 'application/javascript', 'compressed' => false, 'data' => base64_encode("var a = $i;")];
    $src = rawBundle($m);
    $r = status(upload($id, bundleFile($src)), 200)['json'];
    assertRefusedKept($r, "$media/pages/kenda/$slug", $src, $id, 'more than 2,000 files');
    unset($m[uuidN(2000)]);
    $r = status(upload($id, bundleFile(rawBundle($m))), 200)['json'];
    is($r['extract']['bundle']['ok'], true);
    is(count(glob("$media/pages/kenda/$slug/assets/*")), 2000);
});

test('limits: a nested page that passes the budget after the root wrote its files → everything written is deleted', function () use ($media) {
    [$id, $slug] = newPage('Bear Claw nested over');
    $m = [];
    for ($i = 0; $i < 1999; $i++) $m[uuidN($i)] = ['mime' => 'application/javascript', 'compressed' => false, 'data' => base64_encode("var r = $i;")];
    $inner = [];
    for ($i = 0; $i < 5; $i++) $inner[uuidN(5000 + $i)] = ['mime' => 'application/javascript', 'compressed' => false, 'data' => base64_encode("var n = $i;")];
    $m[uuidN(9999)] = ['mime' => 'text/html', 'compressed' => true, 'data' => base64_encode(gzencode(rawBundle($inner)))];
    $src = rawBundle($m, '<iframe src="about:blank#' . uuidN(9999) . '"></iframe>', [uuidN(9999)]);
    $r = status(upload($id, bundleFile($src)), 200)['json'];
    assertRefusedKept($r, "$media/pages/kenda/$slug", $src, $id, 'more than 2,000 files');
});

test('limits: "Extract embedded images" (data: URIs) has the same file cap and cleanup', function () use ($media) {
    [$id, $slug] = newPage('Bear Claw many data URIs');
    $imgs = '';
    for ($i = 0; $i < 2001; $i++) {
        $im = imagecreatetruecolor(12, 12); imagefill($im, 0, 0, imagecolorallocate($im, $i % 256, intdiv($i, 256), 7));
        imagesetpixel($im, 3, 3, imagecolorallocate($im, 255, 255, 255));
        ob_start(); imagepng($im, null, 0); $png = (string)ob_get_clean();
        $imgs .= '<img src="data:image/png;base64,' . base64_encode($png) . '">';
    }
    $src = '<!DOCTYPE html><html><head><title>many</title></head><body>' . $imgs . '</body></html>';
    $r = status(upload($id, bundleFile($src)), 200)['json'];
    is($r['extract']['bundle'], null);
    assertRefusedKept($r, "$media/pages/kenda/$slug", $src, $id, 'more than 2,000 files');
});

test('limits: too little disk space left → refused, nothing written (a child PHP with the floor raised past any disk)', function () {
    $dir = sys_get_temp_dir() . '/smoke_bundle_disk_' . bin2hex(random_bytes(3));
    @mkdir($dir, 0777, true);
    $src = rawBundle([uuidN(1) => ['mime' => 'image/png', 'compressed' => false, 'data' => base64_encode(pngBytes())]], '<img src="' . uuidN(1) . '">');
    file_put_contents("$dir/in.html", $src);
    $code = 'define("PAGE_UNPACK_MIN_FREE_BYTES", PHP_INT_MAX); require ' . var_export(dirname(__DIR__, 2) . '/pages-lib.php', true) . ';'
          . '$r = pageUnpackBundle(file_get_contents($argv[1]), $argv[2]); echo json_encode(["ok" => $r["ok"], "limit" => $r["limit"], "error" => $r["error"]]);';
    $out = shell_exec('php -r ' . escapeshellarg($code) . ' ' . escapeshellarg("$dir/in.html") . ' ' . escapeshellarg($dir) . ' 2>&1');
    $j = json_decode((string)$out, true);
    ok(is_array($j), 'child output: ' . $out);
    is($j['ok'], false); is($j['limit'], true);
    has($j['error'], 'disk space');
    ok(!is_dir("$dir/assets"), 'nothing written');
    // and with disk_free_space() disabled the other caps still apply and it unpacks
    $out = shell_exec('php -d disable_functions=disk_free_space -r ' . escapeshellarg(str_replace('define("PAGE_UNPACK_MIN_FREE_BYTES", PHP_INT_MAX); ', '', $code)) . ' ' . escapeshellarg("$dir/in.html") . ' ' . escapeshellarg($dir) . ' 2>&1');
    is(json_decode((string)$out, true)['ok'] ?? null, true, 'disk_free_space disabled: ' . $out);
});

test('limits: the real Bear Claw export still unpacks (PAGE_BUNDLE_FIXTURE)', function () use ($media) {
    $fixture = (string)getenv('PAGE_BUNDLE_FIXTURE');
    if ($fixture === '' || !is_file($fixture)) { echo "    (skipped: set PAGE_BUNDLE_FIXTURE to a real standalone-HTML export)\n"; return; }
    [$id, $slug] = newPage('Bear Claw real');
    $copy = bundleFile((string)file_get_contents($fixture));
    $r = status(chunkedUpload(['client' => 'kenda', 'page_id' => $id], $copy, 4), 200)['json'];
    $ex = $r['extract'];
    is($ex['bundle']['ok'], true, 'unpacked: ' . ($ex['summary'] ?? ''));
    is($ex['limit'], '');
    is($ex['bundle']['too_large'], 0);
    ok($ex['bundle']['assets'] > 0, 'assets: ' . $ex['bundle']['assets']);
    ok($r['file']['size'] < 1048576, 'the stored page is small: ' . $r['file']['size']);
    hasNot((string)file_get_contents("$media/pages/kenda/$slug/bear-claw.html"), '__bundler/manifest');
});

finish();
