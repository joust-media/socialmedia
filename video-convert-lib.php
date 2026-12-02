<?php
/**
 * .MOV → .MP4 on the server — the FALLBACK. The browser normally converts a .MOV before it uploads
 * (static/js/chunk-upload.js App.movToMp4: a lossless remux, or a WebCodecs re-encode); a .MOV only reaches the
 * server when that browser could not (no WebCodecs / an AAC encoder, a codec it can't read, too large for the device).
 *
 * Here it is converted only when this host can run ffmpeg — checked at runtime, never fatal:
 *   exec() exists and is not in disable_functions, the binary is found (config 'ffmpeg_path', else the usual
 *   places) and `ffmpeg -version` answers. config 'ffmpeg_path' => 'off' (or false) switches it off.
 * Only cheap work: the video is COPIED (H.264 / HEVC — tagged hvc1 so Safari plays it), the audio is copied when it
 * is AAC / MP3 and re-encoded to AAC otherwise (PCM from a camera); faststart; bounded by `timeout` when the host has
 * it. Anything else (ProRes, a damaged file, no ffmpeg, no disk space, a failure) keeps the .MOV exactly as uploaded.
 *
 *   videoServerFfmpeg(?string $override)                 → the usable ffmpeg path, or '' (cached per request)
 *   videoServerMovToMp4(string $src, ?string $ffmpeg)    → path of a new .mp4 next to $src, or null
 *   videoServerNormalizeMov($src, $name, $ext, $uploaded) → ['src', 'name', 'ext', 'uploaded', 'converted'] — what the
 *        upload handlers call right before storing: a converted .MOV comes back as <stem>.mp4 (a plain tmp file, so
 *        $uploaded = false → rename), anything else comes back unchanged.
 *
 * Every function is function_exists-guarded and does no work at load.
 */

if (!function_exists('videoServerExecAllowed')) {
    function videoServerExecAllowed(): bool {
        if (!function_exists('exec') || !is_callable('exec')) return false;
        $off = array_map('trim', explode(',', strtolower((string)ini_get('disable_functions'))));
        return !in_array('exec', $off, true);
    }
}

if (!function_exists('videoServerFfmpeg')) {
    function videoServerFfmpeg(?string $override = null): string {
        static $cache = [];
        $cfg = $override;
        if ($cfg === null) {
            $v = function_exists('portalConfig') ? portalConfig('ffmpeg_path', '') : '';
            if ($v === false || (is_string($v) && in_array(strtolower(trim($v)), ['off', 'no', 'false', '0', 'none'], true))) return '';
            $cfg = is_string($v) ? trim($v) : '';
        }
        if (array_key_exists($cfg, $cache)) return $cache[$cfg];
        $found = '';
        if (videoServerExecAllowed()) {
            $cands = $cfg !== '' ? [$cfg] : ['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/bin/ffmpeg', '/opt/bin/ffmpeg', '/opt/homebrew/bin/ffmpeg'];
            foreach ($cands as $c) {
                if (!preg_match('~^/[A-Za-z0-9._/\-]+$~', $c) || !@is_file($c) || !@is_executable($c)) continue;
                $out = []; $rc = 1;
                try { @exec(escapeshellarg($c) . ' -hide_banner -version 2>&1', $out, $rc); } catch (Throwable $e) { $rc = 1; }
                if ($rc === 0 && isset($out[0]) && stripos((string)$out[0], 'ffmpeg version') === 0) { $found = $c; break; }
            }
        }
        return $cache[$cfg] = $found;
    }
}

if (!function_exists('videoServerTimeoutBin')) {
    function videoServerTimeoutBin(): string {
        foreach (['/usr/bin/timeout', '/bin/timeout'] as $t) { if (@is_file($t) && @is_executable($t)) return $t; }
        return '';
    }
}

if (!function_exists('videoServerStreams')) {
    /** The streams ffmpeg reports for $src → [['type' => 'video'|'audio', 'codec' => 'h264' …], …] ([] when unreadable). */
    function videoServerStreams(string $ffmpeg, string $src): array {
        $out = []; $rc = 1;
        $t = videoServerTimeoutBin();
        $cmd = ($t !== '' ? escapeshellarg($t) . ' -k 5 30 ' : '') . escapeshellarg($ffmpeg) . ' -nostdin -hide_banner -i ' . escapeshellarg($src) . ' 2>&1';
        try { @exec($cmd, $out, $rc); } catch (Throwable $e) { return []; }
        $streams = [];
        foreach ($out as $line) {
            if (preg_match('/^\s*Stream #\d+:\d+(?:\[[^\]]*\])?(?:\([^)]*\))?: (Video|Audio): ([a-z0-9_]+)/i', (string)$line, $m)) {
                if (stripos((string)$line, '(attached pic)') !== false) continue;
                $streams[] = ['type' => strtolower($m[1]), 'codec' => strtolower($m[2])];
            }
        }
        return $streams;
    }
}

if (!function_exists('videoServerMovToMp4')) {
    function videoServerMovToMp4(string $src, ?string $ffmpeg = null, int $timeoutSec = 600): ?string {
        $ffmpeg = $ffmpeg ?? videoServerFfmpeg();
        if ($ffmpeg === '' || !@is_file($src)) return null;
        $size = (int)@filesize($src);
        if ($size <= 0) return null;
        $dir = dirname($src);
        if (!@is_writable($dir)) return null;
        $free = @disk_free_space($dir);
        if ($free !== false && $free < $size * 1.2 + 16 * 1048576) return null;

        $streams = videoServerStreams($ffmpeg, $src);
        $video = array_values(array_filter($streams, function ($s) { return $s['type'] === 'video'; }));
        $audio = array_values(array_filter($streams, function ($s) { return $s['type'] === 'audio'; }));
        if (!$video) return null;
        foreach ($video as $v) { if (!in_array($v['codec'], ['h264', 'hevc'], true)) return null; }   // never a server-side picture re-encode
        $copyAudio = true;
        foreach ($audio as $a) { if (!in_array($a['codec'], ['aac', 'mp3'], true)) $copyAudio = false; }

        $dst = $dir . '/mov2mp4-' . bin2hex(random_bytes(6)) . '.mp4';
        $args = ['-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', $src, '-map', '0:v', '-map', '0:a?', '-c:v', 'copy'];
        if ($video[0]['codec'] === 'hevc') { array_push($args, '-tag:v', 'hvc1'); }
        if ($audio) { $args = array_merge($args, $copyAudio ? ['-c:a', 'copy'] : ['-c:a', 'aac', '-b:a', '192k']); }
        $args = array_merge($args, ['-map_metadata', '0', '-movflags', '+faststart', '-f', 'mp4', $dst]);
        $t = videoServerTimeoutBin();
        $cmd = ($t !== '' ? escapeshellarg($t) . ' -k 10 ' . max(10, $timeoutSec) . ' ' : '') . escapeshellarg($ffmpeg) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        if (function_exists('set_time_limit')) { @set_time_limit(max(60, $timeoutSec + 60)); }
        $out = []; $rc = 1;
        try { @exec($cmd, $out, $rc); } catch (Throwable $e) { $rc = 1; }
        $ok = $rc === 0 && @is_file($dst) && (int)@filesize($dst) > 0
            && (!function_exists('videoFileLooksValid') || videoFileLooksValid($dst, 'mp4'));
        if (!$ok) { if (@is_file($dst)) { @unlink($dst); } return null; }
        @chmod($dst, 0600);
        return $dst;
    }
}

if (!function_exists('videoServerNormalizeMov')) {
    function videoServerNormalizeMov(string $src, string $name, string $ext, bool $uploaded): array {
        $same = ['src' => $src, 'name' => $name, 'ext' => $ext, 'uploaded' => $uploaded, 'converted' => false];
        if (strtolower($ext) !== 'mov') return $same;
        try { $mp4 = videoServerMovToMp4($src); } catch (Throwable $e) { $mp4 = null; }
        if ($mp4 === null) return $same;
        // Whatever happens next, the tmp .mp4 never outlives the request (once stored it has been renamed away).
        register_shutdown_function(function () use ($mp4) { if (@is_file($mp4)) { @unlink($mp4); } });
        $stem = pathinfo(basename(str_replace('\\', '/', $name)), PATHINFO_FILENAME);
        return ['src' => $mp4, 'name' => ($stem !== '' ? $stem : 'video') . '.mp4', 'ext' => 'mp4', 'uploaded' => false, 'converted' => true];
    }
}
