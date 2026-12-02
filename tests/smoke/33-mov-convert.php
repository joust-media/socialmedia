<?php
/**
 * .MOV → .MP4 (no migration). The browser converts before uploading (static/js/chunk-upload.js App.movToMp4 →
 * mov-convert-worker.js → mov-convert-core.js → vendor/mediabunny-1.66.5; tests/e2e/28-mov-convert.js drives it);
 * a .MOV that still reaches the server (that browser could not convert it) is converted there by
 * video-convert-lib.php when ffmpeg is usable, else stored exactly as uploaded. This suite covers the server half:
 * the allowlists (mp4 + mov everywhere a video goes, Pages too), the runtime ffmpeg detection (never fatal, 'off',
 * a bad path), the fallback through every store function (upload-chunk.php single + chunked: library / post claim /
 * replace; tire-upload.php; page-upload.php; replace-image.php), ProRes / a damaged file kept byte for byte, and the
 * static files the browser loads. Fixtures: tests/fixtures/video/*.mov (README there).
 */
require __DIR__ . '/lib.php';

$FIX = realpath(__DIR__ . '/../fixtures/video');
$media = (getenv('MEDIA_DIR') ?: ((getenv('PORTAL_TEST_ROOT') ?: '/tmp/portal-test') . '/site/media'));
$app = (getenv('APP_DIR') ?: ((getenv('PORTAL_TEST_ROOT') ?: '/tmp/portal-test') . '/site/portal'));
$GLOBALS['FIX'] = $FIX; $GLOBALS['media'] = $media; $GLOBALS['app'] = $app;
$GLOBALS['ffmpeg'] = trim((string)@shell_exec('command -v ffmpeg 2>/dev/null'));
$GLOBALS['ffprobe'] = trim((string)@shell_exec('command -v ffprobe 2>/dev/null'));

/** A fixture under the name the user's file had (curl sends basename()). */
function fixture(string $fixture, string $as): string {
    $dir = sys_get_temp_dir() . '/smoke-mov-' . getmypid();
    @mkdir($dir, 0777, true);
    copy($GLOBALS['FIX'] . '/' . $fixture, $dir . '/' . $as);
    return $dir . '/' . $as;
}
function head4(string $file, int $off): string { return (string)substr((string)file_get_contents($file, false, null, 0, 64), $off, 4); }
/** The codecs ffprobe sees: "h264,aac" (or '' without ffprobe). */
function probeCodecs(string $file): string {
    if ($GLOBALS['ffprobe'] === '') return '';
    return trim(str_replace("\n", ',', (string)shell_exec(escapeshellarg($GLOBALS['ffprobe']) . ' -v error -show_entries stream=codec_name -of csv=p=0 ' . escapeshellarg($file))), ',');
}
function libFile(string $name): string { return $GLOBALS['media'] . '/library/kenda/' . $name; }
function hasFfmpeg(): bool { return $GLOBALS['ffmpeg'] !== ''; }
/** php -r in the test site with the libs loaded (server-side functions, no HTTP). */
function sitePhp(string $code): string {
    $boot = 'require ' . var_export($GLOBALS['app'] . '/url-lib.php', true) . '; require ' . var_export($GLOBALS['app'] . '/video-convert-lib.php', true) . '; ';
    return trim((string)shell_exec('php -r ' . escapeshellarg($boot . $code) . ' 2>&1'));
}

// ---------------------------------------------------------------------
// allowlists + static files
// ---------------------------------------------------------------------
test('allowlists: mp4 and mov accepted by every video upload path (probe exts), Pages takes mov now', function () {
    foreach (['upload-chunk.php?action=probe&client=kenda', 'tire-upload.php?action=probe&client=kenda'] as $ep) {
        $j = status(post($ep, ['action' => 'probe', 'client' => 'kenda']), 200, $ep)['json'];
        ok(in_array('mp4', $j['exts'] ?? [], true) && in_array('mov', $j['exts'] ?? [], true), "$ep exts: " . json_encode($j['exts'] ?? null));
    }
    $j = status(post('page-upload.php?client=kenda', ['action' => 'probe', 'client' => 'kenda']), 200)['json'];
    ok(in_array('mov', $j['exts'] ?? [], true) && in_array('mp4', $j['exts'] ?? [], true), 'page exts');
    ok(in_array('mov', $j['video_exts'] ?? [], true), 'page video_exts (4 GB chunked cap)');
});

test('the browser half is served: the worker, the core module and the pinned, licensed Mediabunny bundle', function () {
    $root = preg_replace('#/portal$#', '', base());
    foreach (['static/js/mov-convert-worker.js', 'static/js/mov-convert-core.js', 'static/js/vendor/mediabunny-1.66.5/mediabunny.min.js'] as $p) {
        $r = status(get(base() . '/' . $p, 'anon'), 200, $p);
        has(strtolower($r['headers']['content-type'] ?? ''), 'javascript', "$p is served as JavaScript (module scripts need it)");
    }
    $core = (string)file_get_contents(__DIR__ . '/../../static/js/mov-convert-core.js');
    has($core, "from './vendor/mediabunny-1.66.5/mediabunny.min.js'", 'the core imports the pinned version');
    $lic = (string)@file_get_contents(__DIR__ . '/../../static/js/vendor/mediabunny-1.66.5/LICENSE');
    has($lic, 'Mozilla Public License Version 2.0', 'license file next to the bundle');
    is(hash_file('sha256', __DIR__ . '/../../static/js/vendor/mediabunny-1.66.5/mediabunny.min.js'), '42d6f069c9a96836f97be3a93a5c4fdceb3695217e04a07bf345ae597c0dc9c4', 'the vendored file is the unmodified release (README)');
    $cu = (string)file_get_contents(__DIR__ . '/../../static/js/chunk-upload.js');
    has($cu, 'App.movToMp4', 'chunk-upload.js carries the converter (every page with uploads loads it)');
    has($cu, "new Function('u', 'return import(u)')", 'import() kept out of the classic script\'s syntax (old browsers still parse the file)');
});

// ---------------------------------------------------------------------
// runtime detection — never fatal
// ---------------------------------------------------------------------
test('ffmpeg detection: a bad path / off → "" (the .MOV is kept); the real binary is found when present', function () {
    is(sitePhp('echo json_encode(videoServerFfmpeg("/nonexistent/ffmpeg"));'), '""', 'missing binary');
    is(sitePhp('echo json_encode(videoServerFfmpeg("/bin/sh; rm -rf /"));'), '""', 'a path with shell characters is never run');
    is(sitePhp('echo json_encode(videoServerFfmpeg("/bin/true"));'), '""', 'something that is not ffmpeg');
    is(sitePhp('$GLOBALS["config"] = ["ffmpeg_path" => "off"]; echo json_encode(videoServerFfmpeg());'), '""', "config 'off'");
    is(sitePhp('$GLOBALS["config"] = ["ffmpeg_path" => false]; echo json_encode(videoServerFfmpeg());'), '""', 'config false');
    $auto = sitePhp('$GLOBALS["config"] = []; echo videoServerFfmpeg();');
    if (hasFfmpeg()) ok($auto !== '' && strpos($auto, 'ffmpeg') !== false, 'auto-detected: ' . $auto);
    else is($auto, '', 'no ffmpeg on this machine');
    // disable_functions=exec → '' even with the binary there
    $boot = 'require ' . var_export($GLOBALS['app'] . '/url-lib.php', true) . '; require ' . var_export($GLOBALS['app'] . '/video-convert-lib.php', true) . '; ';
    is(trim((string)shell_exec('php -d disable_functions=exec -r ' . escapeshellarg($boot . '$GLOBALS["config"] = []; echo json_encode(videoServerFfmpeg());') . ' 2>&1')), '""', 'exec disabled');
    // not a .mov / no ffmpeg → unchanged
    is(sitePhp('echo json_encode(videoServerNormalizeMov("/tmp/x.mp4", "x.mp4", "mp4", true));'), '{"src":"\/tmp\/x.mp4","name":"x.mp4","ext":"mp4","uploaded":true,"converted":false}');
    is(sitePhp('$GLOBALS["config"] = ["ffmpeg_path" => "off"]; echo json_encode(videoServerNormalizeMov(' . var_export($GLOBALS['FIX'] . '/h264-pcm.mov', true) . ', "a.mov", "mov", true)["converted"]);'), 'false', 'off → kept');
});

// ---------------------------------------------------------------------
// the server fallback through every store function
// ---------------------------------------------------------------------
test('Library (upload-chunk.php single request): a .MOV the browser could not convert → .mp4 with AAC when ffmpeg is there', function () {
    $r = status(post('upload-chunk.php?client=kenda', ['action' => 'upload', 'purpose' => 'library', 'client' => 'kenda'], 'admin', ['file' => fixture('h264-pcm.mov', 'IMG-2001.MOV')]), 200)['json'];
    $name = (string)$r['image']['filename'];
    if (!hasFfmpeg()) { is(strtolower($name), 'img-2001.mov', 'kept as uploaded without ffmpeg'); return; }
    is($name, 'IMG-2001.mp4', 'stem kept, .mp4');
    is($r['server_converted'] ?? '', 'mov', 'the reply says the server converted it');
    is((string)q1("SELECT filename FROM library_images WHERE id = ?", [(int)$r['image']['id']]), 'IMG-2001.mp4', 'row');
    $f = libFile('IMG-2001.mp4');
    ok(is_file($f) && !is_file(libFile('IMG-2001.MOV')), 'only the .mp4 on disk');
    is(head4($f, 4), 'ftyp'); is(head4($f, 8), 'isom', 'ISO-BMFF brand');
    is(substr(sprintf('%o', fileperms($f)), -4), '0644', 'readable by Apache');
    if ($GLOBALS['ffprobe'] !== '') is(probeCodecs($f), 'h264,aac', 'video copied, PCM → AAC');
    // the media URL serves it as video/mp4
    $u = preg_replace('#/portal$#', '', base()) . '/media/library/kenda/IMG-2001.mp4';
    $h = get($u, 'anon');
    is($h['code'], 200); has(strtolower($h['headers']['content-type'] ?? ''), 'video/mp4');
});

test('ProRes and a damaged .MOV are kept byte for byte (no server-side picture re-encode, never an error)', function () {
    foreach (['prores-pcm.mov' => 'CLIP-PRORES.mov', 'corrupt.mov' => 'BROKEN.mov'] as $fx => $as) {
        $r = status(post('upload-chunk.php?client=kenda', ['action' => 'upload', 'purpose' => 'library', 'client' => 'kenda'], 'admin', ['file' => fixture($fx, $as)]), 200, $fx)['json'];
        is((string)$r['image']['filename'], $as, "$fx kept as .mov");
        ok(!isset($r['server_converted']), 'not converted');
        is(md5_file(libFile($as)), md5_file($GLOBALS['FIX'] . '/' . $fx), "$fx bytes unchanged");
    }
});

test('chunked (3 pieces) post upload → claim → Draft: the fallback runs at chunk_finish, the post_images row is .mp4', function () {
    $file = fixture('h264-pcm.mov', 'Reel Take 3.MOV');
    $bytes = file_get_contents($file); $size = strlen($bytes);
    $init = status(post('upload-chunk.php?client=kenda', ['action' => 'chunk_init', 'purpose' => 'batch', 'client' => 'kenda', 'name' => 'Reel Take 3.MOV', 'size' => $size, 'type' => 'video/quicktime']), 200)['json'];
    $id = (string)$init['upload_id']; $piece = (int)ceil($size / 3);
    for ($i = 0, $off = 0; $off < $size; $i++, $off += $piece) {
        $part = sys_get_temp_dir() . "/smoke_mov_part_{$i}.bin";
        file_put_contents($part, substr($bytes, $off, $piece));
        status(post('upload-chunk.php?client=kenda', ['action' => 'chunk_put', 'upload_id' => $id, 'index' => $i, 'offset' => $off], 'admin', ['file' => $part]), 200, "piece $i");
    }
    $fin = status(post('upload-chunk.php?client=kenda', ['action' => 'chunk_finish', 'upload_id' => $id]), 200, 'finish')['json'];
    ok(!empty($fin['token']));
    is($fin['ext'] ?? '', hasFfmpeg() ? 'mp4' : 'mov', 'the claim carries the stored extension');
    $r = status(post('batch-process.php?client=kenda', ['claimed' => [$fin['token']], 'client' => 'kenda']), 200)['json'];
    $postId = (int)($r['created'][0]['post_id'] ?? 0);
    is((string)($r['created'][0]['filename'] ?? ''), hasFfmpeg() ? 'Reel Take 3.mp4' : 'Reel Take 3.MOV', 'the original stem');
    ok($postId > 0, 'draft created: ' . json_encode($r));
    $url = (string)q1("SELECT image_url FROM post_images WHERE post_id = ?", [$postId]);
    ok(preg_match(hasFfmpeg() ? '/\.mp4$/' : '/\.mov$/', $url) === 1, 'post_images url ' . $url);
    is((string)q1("SELECT media_type FROM post_images WHERE post_id = ?", [$postId]), 'video', 'still a video (Reel)');
    if (hasFfmpeg()) { $abs = $GLOBALS['app'] . '/' . $url; is(head4($abs, 4), 'ftyp'); if ($GLOBALS['ffprobe'] !== '') is(probeCodecs($abs), 'h264,aac'); }
});

test('tire series (tire-upload.php) and Replace (upload-chunk.php purpose=replace, replace-image.php)', function () {
    $r = status(post('tire-upload.php?client=kenda', ['action' => 'upload', 'client' => 'kenda', 'tire_id' => 1, 'series_id' => 1, 'batch' => 'smokemov'], 'admin', ['file' => fixture('h264-pcm.mov', 'Spin 360.MOV')]), 200)['json'];
    $url = (string)q1("SELECT image_url FROM tire_images WHERE tire_id = 1 ORDER BY id DESC LIMIT 1");
    ok(preg_match(hasFfmpeg() ? '/Spin-?360\.mp4$|Spin_360\.mp4$|Spin360\.mp4$/' : '/\.MOV$/i', $url) === 1, 'tire image ' . $url . ' ' . json_encode($r));
    // replace a Library image with a .MOV
    $libId = (int)q1("SELECT id FROM library_images WHERE company_id = 1 ORDER BY id LIMIT 1");
    $r = status(post('upload-chunk.php?client=kenda', ['action' => 'upload', 'purpose' => 'replace', 'replace_kind' => 'library', 'replace_id' => $libId, 'client' => 'kenda'], 'admin', ['file' => fixture('h264-pcm.mov', 'swap.MOV')]), 200)['json'];
    $fn = (string)q1("SELECT filename FROM library_images WHERE id = ?", [$libId]);
    ok(preg_match(hasFfmpeg() ? '/\.mp4$/' : '/\.mov$/i', $fn) === 1, 'library replace → ' . $fn);
    // replace-image.php (the old contract) on a post image
    $piId = (int)q1("SELECT id FROM post_images ORDER BY id LIMIT 1");
    $r = status(post('replace-image.php?client=kenda', ['image_id' => $piId, 'type' => 'post', 'client' => 'kenda'], 'admin', ['image' => fixture('h264-pcm.mov', 'old-contract.mov')]), 200);
    $u = (string)q1("SELECT image_url FROM post_images WHERE id = ?", [$piId]);
    ok(preg_match(hasFfmpeg() ? '/\.mp4$/' : '/\.mov$/', $u) === 1, 'post image replace → ' . $u);
});

test('Pages (page-upload.php): .mov accepted; converted to clip.mp4 when ffmpeg is there; ProRes kept as .mov', function () {
    status(post('add-page.php?client=kenda', ['action' => 'create', 'title' => 'Mov Page', 'source' => 'upload', 'status' => 'draft']), 302, 'create');
    $row = rows("SELECT id, slug FROM pages WHERE company_id = 1 AND title = 'Mov Page' ORDER BY id DESC LIMIT 1")[0];
    $r = status(post('page-upload.php?client=kenda', ['action' => 'upload', 'client' => 'kenda', 'page_id' => (int)$row['id']], 'admin', ['file' => fixture('h264-pcm.mov', 'clip.MOV')]), 200)['json'];
    is(strtolower($r['file']['name']), hasFfmpeg() ? 'clip.mp4' : 'clip.mov');
    $files = array_column(rows("SELECT filename FROM page_files WHERE page_id = ?", [(int)$row['id']]), 'filename');
    ok(in_array($r['file']['name'], $files, true), 'page_files row: ' . json_encode($files));
    $r = status(post('page-upload.php?client=kenda', ['action' => 'upload', 'client' => 'kenda', 'page_id' => (int)$row['id']], 'admin', ['file' => fixture('prores-pcm.mov', 'master.mov')]), 200, 'a .mov the browser could not convert is not refused')['json'];
    is($r['file']['name'], 'master.mov');
    // a renamed non-video is still refused
    $bad = sys_get_temp_dir() . '/smoke-mov-fake.mov'; file_put_contents($bad, '<html>not a video</html>');
    status(post('page-upload.php?client=kenda', ['action' => 'upload', 'client' => 'kenda', 'page_id' => (int)$row['id']], 'admin', ['file' => $bad]), 422);
});

finish();
