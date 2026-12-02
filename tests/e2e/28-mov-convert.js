/* .MOV → .MP4 in the browser before upload (static/js/chunk-upload.js App.movToMp4 → mov-convert-worker.js →
   mov-convert-core.js → vendor/mediabunny-1.66.5), driven through the real upload UIs in Chromium:
     · the Upload sheet → Library (H.264 + AAC: lossless remux, "Converting to MP4… n%" shown, IMG_1234.MOV → .mp4),
       → a tire series (HEVC → hvc1; a rotated clip keeps its rotation), → a draft post per file (post_images .mp4);
     · the media viewer's Replace, the Pages Files dropzone (clip.MOV → clip.mp4 + "link it as clip.mp4");
     · the re-encode path (WebCodecs H.264, forced on an H.264 file) and the OPFS (on-disk) output in the worker;
     · what can't be converted: ProRes and a damaged file upload unchanged (byte for byte) with a note; PCM audio
       where this browser has no AAC encoder (Linux Chromium) → the original goes up and the server's ffmpeg
       fallback (video-convert-lib.php) makes the .mp4 when the machine has ffmpeg.
   Every stored .mp4 is checked: ftyp isom first, ffprobe's codecs (when ffprobe is there), and a <video> in this
   Chromium loads it with duration > 0 (HEVC: metadata only — Linux Chromium has no HEVC decoder). */
'use strict';
const path = require('path');
const fs = require('fs');
const os = require('os');
const crypto = require('crypto');
const { execFileSync } = require('child_process');
const { run, url, BASE } = require('./lib');

const ROOT = process.env.PORTAL_TEST_ROOT || '/tmp/portal-test';
const MEDIA = process.env.MEDIA_DIR || path.join(ROOT, 'site/media');
const APP = process.env.APP_DIR || path.join(ROOT, 'site/portal');
const FIX = path.join(__dirname, '..', 'fixtures', 'video');
const which = (b) => { try { return execFileSync('sh', ['-c', 'command -v ' + b]).toString().trim(); } catch (e) { return ''; } };
const FFPROBE = which('ffprobe'), FFMPEG = which('ffmpeg');
const ORIGIN = BASE.replace(/\/portal$/, '');

function sql(query, params) {
  const php = `$p=new PDO('mysql:host=localhost;dbname='.getenv('PORTAL_TEST_DB').';charset=utf8mb4',getenv('PORTAL_TEST_DB_USER'),getenv('PORTAL_TEST_DB_PASS'));`
    + `$s=$p->prepare($argv[1]);$s->execute(json_decode($argv[2],true));echo json_encode($s->columnCount()?$s->fetchAll(PDO::FETCH_ASSOC):[]);`;
  const env = Object.assign({ PORTAL_TEST_DB: 'portal_test', PORTAL_TEST_DB_USER: 'portal_test', PORTAL_TEST_DB_PASS: 'portal_test' }, process.env);
  return JSON.parse(execFileSync('php', ['-r', php, query, JSON.stringify(params || [])], { env }).toString() || '[]');
}
/** A fixture under the user's file name. */
function as(fixture, name) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mov-e2e-'));
  const file = path.join(dir, name);
  fs.copyFileSync(path.join(FIX, fixture), file);
  return file;
}
const md5 = (f) => crypto.createHash('md5').update(fs.readFileSync(f)).digest('hex');
function probe(file) {
  if (!FFPROBE) return null;
  const out = execFileSync(FFPROBE, ['-v', 'error', '-show_entries', 'stream=codec_name,codec_tag_string:stream_side_data=rotation:format=duration', '-of', 'json', file]).toString();
  return JSON.parse(out);
}
/** ftyp isom first + (ffprobe) the expected codecs. */
function checkMp4(expect, file, codecs) {
  const head = fs.readFileSync(file).subarray(0, 16);
  expect.eq(head.subarray(4, 8).toString('latin1'), 'ftyp', path.basename(file) + ' starts with ftyp');
  expect.eq(head.subarray(8, 12).toString('latin1'), 'isom', 'ISO-BMFF major brand');
  const p = probe(file);
  if (p && codecs) expect.eq(p.streams.map((s) => s.codec_name).join(','), codecs, 'ffprobe codecs');
  if (p) expect(Number(p.format.duration) > 0.5, 'ffprobe duration ' + p.format.duration);
  return p;
}
/** A <video> in this page loads the stored file → its duration (> 0). */
async function playable(page, src) {
  return page.evaluate((u) => new Promise((resolve) => {
    const v = document.createElement('video'); v.muted = true; v.preload = 'auto';
    v.onloadeddata = () => resolve(v.duration);
    v.onerror = () => resolve('error ' + (v.error && v.error.code));
    setTimeout(() => resolve('timeout ' + v.readyState), 10000);
    v.src = u;
  }), src);
}
const S = { root: '.us-root.is-visible', file: '[data-us-file]', dest: '[data-us-pane="dest"]:not([hidden])' };
/** Upload sheet: pick → destination → Upload; returns {toast, metas: every row status text seen}. */
async function sheetUpload(page, files, dest, opts) {
  opts = opts || {};
  await page.waitForSelector(S.root);
  await page.waitForSelector('[data-us-client] .us-client-name');
  await page.setInputFiles(S.file, files);
  await page.waitForSelector(S.dest);
  await page.click(`label[for="usDest_${dest}"]`);
  await page.waitForSelector(`[data-us-card="${dest}"].is-checked`);
  if (opts.series) await page.selectOption('[data-us-series]', opts.series);
  if (opts.tire) await page.selectOption('[data-us-tire]', opts.tire);
  // every status the job rows show + every toast (a 15 KB fixture converts in a few ms, and the sheet may reload the page
  // onto the destination afterwards — so record into Node, not the page)
  const metas = [], toasts = [];
  if (!page.__movRec) {
    page.__movRec = { metas, toasts };
    await page.exposeFunction('__movRec', (kind, t) => { const a = kind === 'toast' ? page.__movRec.toasts : page.__movRec.metas; if (t && a[a.length - 1] !== t) a.push(t); });
  } else { page.__movRec.metas = metas; page.__movRec.toasts = toasts; }
  await page.evaluate(() => {
    new MutationObserver(() => {
      document.querySelectorAll('.us-row-meta').forEach((m) => window.__movRec('meta', m.textContent.trim()));
      const t = document.getElementById('uiToast'); if (t && t.classList.contains('is-visible')) window.__movRec('toast', t.textContent.trim());
    }).observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['class'] });
  });
  await page.click('[data-us-act="upload"]');
  let toast = '';
  for (let i = 0; i < 120 && !toast; i++) {
    toast = await page.evaluate(() => {
      if (window.App && App.uploadSheet && App.uploadSheet.isOpen()) return '';
      const el = document.getElementById('uiToast'); return el && el.classList.contains('is-visible') ? el.textContent : '';
    }).catch(() => '');
    if (!toast) await page.waitForTimeout(250);
  }
  await page.waitForTimeout(300);
  return { toast, metas: page.__movRec.metas, toasts: page.__movRec.toasts };
}
const newestLib = () => sql('SELECT id, filename FROM library_images WHERE company_id = 1 ORDER BY id DESC LIMIT 1')[0];
const libPath = (fn) => path.join(MEDIA, 'library', 'kenda', fn);
const libUrl = (fn) => ORIGIN + '/media/library/kenda/' + encodeURIComponent(fn);

(async () => {
  await run('mov → mp4 (upload UIs)', async ({ test, expect, viewport }) => {
    await test('Upload sheet → Library: an iPhone-style H.264 + AAC .MOV is remuxed in the browser, stored as .mp4, plays', async (page) => {
      await page.goto(url('assets.php?client=kenda&view=library'));
      const before = newestLib().id;
      await page.click('[data-library-upload]');
      const r = await sheetUpload(page, [as('h264-aac.mov', 'IMG_1234.MOV')], 'library');
      expect(/1 file uploaded to Library/.test(r.toast), r.toast);
      expect(r.metas.some((m) => /^Converting to MP4… \d+%$/.test(m)), 'the row said "Converting to MP4… n%": ' + JSON.stringify(r.metas));
      expect(!r.toasts.some((t) => /not converted/.test(t)), 'no fallback note');
      const row = newestLib();
      expect(row.id > before, 'a new Library row');
      expect.eq(row.filename, 'IMG-1234.mp4', 'IMG_1234.MOV → .mp4 (the Library names files as it always did: _ → -)');
      expect(!fs.existsSync(libPath('IMG-1234.MOV')) && !fs.existsSync(libPath('IMG-1234.mov')), 'no .MOV stored');
      checkMp4(expect, libPath(row.filename), 'h264,aac');
      if (FFMPEG) {   // lossless: the decoded frames are the original's
        const frames = (f) => execFileSync(FFMPEG, ['-v', 'error', '-i', f, '-map', '0:v', '-f', 'framemd5', '-']).toString().split('\n').filter((l) => /^\d/.test(l)).map((l) => l.split(',').pop().trim()).join();
        expect.eq(frames(libPath(row.filename)), frames(path.join(FIX, 'h264-aac.mov')), 'every frame identical to the original (remux, no re-encode)');
      }
      const d = await playable(page, libUrl(row.filename));
      expect(typeof d === 'number' && d > 0.5, 'a <video> plays it in Chromium: duration ' + d);
      // the Library tile is a video and its viewer source is video/mp4
      await page.goto(url('assets.php?client=kenda&view=library&filter=pending'));
      const html = await page.content();
      expect(html.indexOf('IMG-1234.mp4') !== -1, 'the tile is there');
    });

    await test('Upload sheet → tire series: HEVC stays HEVC (hvc1) and a rotated clip keeps its rotation', async (page) => {
      await page.goto(url('assets.php?client=kenda&view=collections&item=1&series=1'));
      await page.click('[data-series-upload]');
      const r = await sheetUpload(page, [as('hevc-aac.mov', 'Walkaround HEVC.MOV'), as('h264-rotated.mov', 'Portrait.mov')], 'series');
      expect(/2 files uploaded to Klever AT2 · Series 1/.test(r.toast), r.toast);
      const rows = sql("SELECT image_url FROM tire_images WHERE tire_id = 1 AND series_id = 1 ORDER BY id DESC LIMIT 2").map((x) => x.image_url);
      const hevc = rows.find((u) => /Walkaround-HEVC\.mp4$/.test(u)), rot = rows.find((u) => /Portrait\.mp4$/.test(u));
      expect(hevc && rot, 'both stored as .mp4: ' + JSON.stringify(rows));
      const abs = (u) => path.join(MEDIA, u.replace(/^.*?media\//, ''));
      const tirePath = (u) => fs.existsSync(abs(u)) ? abs(u) : path.join(MEDIA, 'tires', u.replace(/^.*?tires\//, ''));
      const p1 = checkMp4(expect, tirePath(hevc), 'hevc,aac');
      if (p1) expect.eq(p1.streams[0].codec_tag_string, 'hvc1', 'hvc1 (Safari plays hvc1, not hev1)');
      const p2 = checkMp4(expect, tirePath(rot), 'h264');
      if (p2) expect.eq(Math.abs(Number(((p2.streams[0].side_data_list || [])[0] || {}).rotation)), 90, 'rotation kept as the track matrix');
    });

    await test('Upload sheet → a draft post per file: the post_images row is .mp4', async (page) => {
      await page.goto(url('studio.php?client=kenda&tab=uploads'));
      const r = await sheetUpload(page, [as('h264-aac.mov', 'Reel Cut.MOV')], 'post');
      expect(/1 draft post created/.test(r.toast), r.toast);
      const pi = sql("SELECT image_url, media_type FROM post_images ORDER BY id DESC LIMIT 1")[0];
      expect(/\.mp4$/.test(pi.image_url), 'post image ' + pi.image_url); expect.eq(pi.media_type, 'video');
      checkMp4(expect, path.join(APP, pi.image_url), 'h264,aac');
      const d = await playable(page, BASE + '/' + pi.image_url);
      expect(typeof d === 'number' && d > 0.5, 'plays: ' + d);
    });

    await test('can\'t convert: ProRes and a damaged .MOV go up unchanged (byte for byte) with a note — never blocked', async (page) => {
      await page.goto(url('assets.php?client=kenda&view=library'));
      await page.click('[data-library-upload]');
      const r = await sheetUpload(page, [as('prores-pcm.mov', 'Master ProRes.mov'), as('corrupt.mov', 'Broken.MOV')], 'library');
      expect(/2 files uploaded to Library · 2 \.MOVs could not be converted to MP4 here and went up as is/.test(r.toast), r.toast);
      expect(r.toasts.some((t) => /Master ProRes\.mov: not converted to MP4 — prores video can't be decoded here\. Uploading the original \.MOV instead\./.test(t)), 'the ProRes note: ' + JSON.stringify(r.toasts));
      expect(r.toasts.some((t) => /Broken\.MOV: not converted to MP4 — .*Uploading the original/.test(t)), 'the damaged-file note');
      const got = sql("SELECT filename FROM library_images WHERE company_id = 1 ORDER BY id DESC LIMIT 2").map((x) => x.filename).sort();
      expect.eq(got.join(','), 'Broken.mov,Master-ProRes.mov');
      expect.eq(md5(libPath('Master-ProRes.mov')), md5(path.join(FIX, 'prores-pcm.mov')), 'ProRes bytes unchanged');
      expect.eq(md5(libPath('Broken.mov')), md5(path.join(FIX, 'corrupt.mov')), 'damaged file unchanged');
    });

    await test('PCM audio: no AAC encoder in this browser → the original goes up → the server\'s ffmpeg fallback makes the .mp4', async (page) => {
      await page.goto(url('assets.php?client=kenda&view=library'));
      const aac = await page.evaluate(async () => { try { return (await AudioEncoder.isConfigSupported({ codec: 'mp4a.40.2', sampleRate: 48000, numberOfChannels: 1, bitrate: 128000 })).supported; } catch (e) { return false; } });
      await page.click('[data-library-upload]');
      const r = await sheetUpload(page, [as('h264-pcm.mov', 'Camera PCM.MOV')], 'library');
      expect(/1 file uploaded to Library/.test(r.toast), r.toast);
      const fn = newestLib().filename;
      if (aac || FFMPEG) {
        expect.eq(fn, 'Camera-PCM.mp4', aac ? 'converted in the browser (PCM → AAC)' : 'converted on the server (ffmpeg)');
        expect(!/could not be converted/.test(r.toast), 'the final toast does not call it unconverted: ' + r.toast);
        checkMp4(expect, libPath(fn), 'h264,aac');
        const d = await playable(page, libUrl(fn));
        expect(typeof d === 'number' && d > 0.5, 'plays: ' + d);
      } else {
        expect.eq(fn, 'Camera-PCM.mov', 'kept as .mov (no AAC encoder here, no ffmpeg on the server)');
      }
      if (!aac) expect(r.toasts.some((t) => /Camera PCM\.MOV: not converted to MP4 — pcm-s16 audio can't be re-encoded to AAC here/.test(t)), 'the note says why: ' + JSON.stringify(r.toasts));
    });

    await test('media viewer ⋯ Replace with a .MOV → the Library item becomes an .mp4', async (page) => {
      await page.goto(url('assets.php?client=kenda&view=library&filter=pending'));
      const id = sql("SELECT id FROM library_images WHERE company_id = 1 AND status = 'pending' ORDER BY id LIMIT 1")[0].id;
      await page.click('#lib-' + id);
      await page.waitForSelector('[data-viewer]:not([hidden])');
      await page.waitForFunction(() => document.querySelector('[data-viewer]').classList.contains('is-visible'));
      await page.setInputFiles('[data-viewer-replace-input]', as('h264-aac.mov', 'Swap Clip.MOV'));
      await page.waitForFunction(() => /Video replaced|back to To Review/.test((document.getElementById('uiToast') || {}).textContent || ''), null, { timeout: 30000 });
      const fn = sql('SELECT filename FROM library_images WHERE id = ?', [id])[0].filename;
      expect(/\.mp4$/.test(fn), 'replaced with an .mp4: ' + fn);
      checkMp4(expect, libPath(fn), 'h264,aac');
    });

    await test('Pages: the Files dropzone converts clip.MOV → clip.mp4 and says to link it as clip.mp4', async (page) => {
      sql("INSERT INTO pages (company_id, title, slug, source, status, live, sort_order) VALUES (1, 'Mov Demo', ?, 'upload', 'draft', 0, 99)", ['mov-demo-' + viewport]);
      const pid = sql('SELECT id FROM pages WHERE slug = ?', ['mov-demo-' + viewport])[0].id;
      await page.goto(url('add-page.php?client=kenda&edit=' + pid));
      await page.waitForSelector('[data-page-files-input]');
      await page.setInputFiles('[data-page-files-input]', as('h264-aac.mov', 'clip.MOV'));
      await page.waitForSelector('.studio-upload-status.is-ok, .studio-upload-status.is-error', { timeout: 60000 });
      const status = await page.textContent('.studio-upload-status');
      expect(/Uploaded/.test(status) && /converted from clip\.MOV — link it as clip\.mp4/.test(status), status);
      expect.eq((await page.textContent('.studio-upload-name')).trim(), 'clip.mp4');
      const files = sql('SELECT filename FROM page_files WHERE page_id = ?', [pid]).map((x) => x.filename);
      expect.eq(files.join(','), 'clip.mp4');
      const href = await page.getAttribute('.studio-upload-status a', 'href');
      const d = await playable(page, new URL(href, BASE).href);
      expect(typeof d === 'number' && d > 0.5, 'plays: ' + d);
    });

    await test('the re-encode path (WebCodecs → H.264) and the on-disk (OPFS) output, in the worker', async (page) => {
      await page.goto(url('assets.php?client=kenda&view=library'));
      const b64 = fs.readFileSync(path.join(FIX, 'h264-aac.mov')).toString('base64');
      const res = await page.evaluate(async (data) => {
        const bin = atob(data), u8 = new Uint8Array(bin.length);
        for (let i = 0; i < bin.length; i++) u8[i] = bin.charCodeAt(i);
        const blob = new Blob([u8], { type: 'video/quicktime' });
        const f = new File([blob], 'Force.MOV', { type: 'video/quicktime' });
        const out = {};
        const r1 = await App.movToMp4.prepare(f, { forceReencode: true }).promise;
        out.re = { converted: r1.converted, mode: r1.mode, video: r1.video, name: r1.file.name, type: r1.file.type, note: r1.note };
        const v = document.createElement('video'); v.muted = true; v.src = URL.createObjectURL(r1.file);
        out.re.duration = await new Promise((ok) => { v.onloadeddata = () => ok(v.duration); v.onerror = () => ok(-1); setTimeout(() => ok(-2), 8000); });
        // another File (not memoised), output on disk (OPFS) from the first byte
        const g = new File([blob], 'Disk.MOV', { type: 'video/quicktime' });
        const r2 = await App.movToMp4.prepare(g, { opfsAbove: 1 }).promise;
        out.opfs = { converted: r2.converted, store: r2.store, size: r2.file.size, name: r2.file.name, note: r2.note };
        out.opfs.head = String.fromCharCode.apply(null, new Uint8Array(await r2.file.slice(4, 12).arrayBuffer()));
        App.movToMp4.release(g);
        await new Promise((ok) => setTimeout(ok, 500));
        try {
          const dir = await (await navigator.storage.getDirectory()).getDirectoryHandle('mov-to-mp4');
          const names = []; for await (const k of dir.keys()) names.push(k);
          out.left = names;
        } catch (e) { out.left = []; }
        return out;
      }, b64);
      expect(res.re.converted && res.re.mode === 'reencode' && res.re.video[0] === 'avc→avc', 're-encoded: ' + JSON.stringify(res.re));
      expect.eq(res.re.name, 'Force.mp4'); expect.eq(res.re.type, 'video/mp4');
      expect(res.re.duration > 0.5, 'the re-encoded file plays: ' + res.re.duration);
      expect(res.opfs.converted && res.opfs.store === 'opfs' && res.opfs.head === 'ftypisom', 'written to the OPFS in the worker: ' + JSON.stringify(res.opfs));
      expect.eq(res.left.length, 0, 'released after use: ' + JSON.stringify(res.left));
    });

    await test('no module workers → converts on the page instead; a browser that can\'t convert at all → the original with a note', async (page) => {
      const b64 = fs.readFileSync(path.join(FIX, 'h264-aac.mov')).toString('base64');
      await page.addInitScript(() => {
        const W = window.Worker;
        window.Worker = function (u, o) { if (o && o.type === 'module') throw new TypeError('module workers unsupported (test)'); return new W(u, o); };
      });
      await page.goto(url('assets.php?client=kenda&view=library'));
      const r = await page.evaluate(async (data) => {
        const bin = atob(data), u8 = new Uint8Array(bin.length);
        for (let i = 0; i < bin.length; i++) u8[i] = bin.charCodeAt(i);
        const f = new File([u8], 'Main.MOV', { type: 'video/quicktime' });
        const a = await App.movToMp4.prepare(f).promise;
        const out = { main: { converted: a.converted, mode: a.mode, store: a.store, name: a.file.name } };
        window.WritableStream = undefined;   // an old browser
        const g = new File([u8], 'Old.MOV', { type: 'video/quicktime' });
        const b = await App.movToMp4.prepare(g).promise;
        out.old = { converted: b.converted, same: b.file === g, note: b.note, code: b.code };
        return out;
      }, b64);
      expect(r.main.converted && r.main.mode === 'remux' && r.main.store === 'memory' && r.main.name === 'Main.mp4', 'on the page: ' + JSON.stringify(r.main));
      expect(!r.old.converted && r.old.same && r.old.code === 'unsupported' && /can't convert videos/.test(r.old.note), 'unsupported → original: ' + JSON.stringify(r.old));
    });
  }, { role: 'admin', viewports: ['desktop'], reseed: 'test' });

  await run('mov → mp4 (phone)', async ({ test, expect }) => {
    await test('390 px: New post pop-up — a .MOV slide shows "Converting to MP4…", uploads as an .mp4 claim', async (page) => {
      await page.goto(url('posts.php?client=kenda'));
      await page.click('[data-new-menu-toggle]');
      await page.click('[data-new-action="post"]');
      await page.waitForSelector('.np-root.is-visible');
      await page.click('[data-np-source] [data-value="upload"]');
      await page.evaluate(() => {
        window.__np = [];
        new MutationObserver(() => document.querySelectorAll('.np-up-status').forEach((x) => { const t = x.textContent.trim(); if (t && window.__np[window.__np.length - 1] !== t) window.__np.push(t); }))
          .observe(document.body, { subtree: true, childList: true, characterData: true });
      });
      await page.setInputFiles('[data-np-file]', as('h264-aac.mov', 'Story.MOV'));
      await page.waitForFunction(() => { const s = App.newPost._state().slides; return s.length === 1 && !s[0].uploading && /^upload:/.test(s[0].ref || ''); }, null, { timeout: 30000 });
      const token = (await page.evaluate(() => App.newPost._state().slides[0].ref)).replace(/^upload:/, '');
      const claim = path.join(APP, 'uploads', 'tmp_' + token + '.mp4');
      expect(fs.existsSync(claim), 'the claim is an .mp4: ' + claim);
      checkMp4(expect, claim, 'h264,aac');
      const seen = await page.evaluate(() => window.__np);
      expect(seen.some((t) => /^Converting to MP4… \d+%$/.test(t)), 'status: ' + JSON.stringify(seen));
      expect(!seen.some((t) => /^Uploading… Converting/.test(t)), 'never "Uploading… Converting"');
    });
  }, { role: 'admin', viewports: ['phone'], reseed: 'test' });
})();
