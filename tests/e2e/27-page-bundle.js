/* Pages: a self-unpacking "standalone HTML" export (Kenda's bear-claw.html shape) through the real UI — Manage →
   Clients turns Kenda's Pages tab on, + New → New page, the Files dropzone takes the bundle, the uploader row says
   "Unpacked …", and the page sheet frames the unpacked page with its scripts, CSS, font and images working, as admin
   and (after Send for review) as the client. The same bundle opened directly runs its own loader — the frame must show
   the same thing. Screenshots → $BUNDLE_SHOTS_DIR (default $PORTAL_TEST_ROOT/shots/bundle). */
'use strict';
const path = require('path');
const fs = require('fs');
const zlib = require('zlib');
const { execFileSync } = require('child_process');
const { run, url, BASE } = require('./lib');

const ROOT = process.env.PORTAL_TEST_ROOT || '/tmp/portal-test';
const SHOTS = process.env.BUNDLE_SHOTS_DIR || path.join(ROOT, 'shots', 'bundle');
fs.mkdirSync(SHOTS, { recursive: true });
const shot = (name) => path.join(SHOTS, name);

// A 1x1 red PNG scaled by CSS + a GD JPEG (php) so the images are real.
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==', 'base64');
const JPG = execFileSync('php', ['-r', '$i=imagecreatetruecolor(640,400);imagefill($i,0,0,imagecolorallocate($i,30,90,160));imagestring($i,5,20,20,"BEAR CLAW",imagecolorallocate($i,255,255,255));ob_start();imagejpeg($i,null,90);echo ob_get_clean();']);
const U = (n) => `${String(n).repeat(8)}-${String(n).repeat(4)}-4${String(n).repeat(3)}-8${String(n).repeat(3)}-${String(n).repeat(12)}`;

/** The export's islands + a loader that does what the real one does (decode, gunzip, blob: URLs, swap the document). */
function bundleHtml() {
  const m = {};
  const add = (id, buf, mime, gz) => { m[id] = { mime, compressed: gz, data: (gz ? zlib.gzipSync(buf) : buf).toString('base64') }; };
  add(U(1), PNG, 'image/png', false);
  add(U(2), JPG, 'image/jpeg', false);
  add(U(3), Buffer.from('body{margin:0;background:#0a0a0a;color:#fff;font-family:sans-serif}.hero{height:420px;background-size:cover;padding:40px}'
    + '#logo{width:80px;height:80px}h1{font-size:64px;margin:16px 0;letter-spacing:4px}#js.ok{background:#1a7f37;padding:6px 12px}'), 'text/css', true);
  add(U(4), Buffer.from("var s=document.getElementById('js');s.textContent='scripts ran · logo='+(window.__resources&&window.__resources.logo?'set':'missing');s.className='ok';"), 'application/javascript', true);
  const template = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Bear Claw — Kenda</title>'
    + `<link rel="stylesheet" href="${U(3)}" integrity="sha384-x" crossorigin="anonymous"></head><body>`
    + `<section class="hero" style="background-image:url('${U(2)}')"><img id="logo" src="${U(1)}" alt="Kenda"><h1>BEAR CLAW</h1><span id="js">scripts did not run</span></section>`
    + `<script src="${U(4)}"></script></body></html>`;
  const loader = `document.addEventListener('DOMContentLoaded', async function () {
    const man = JSON.parse(document.querySelector('script[type="__bundler/manifest"]').textContent);
    let t = JSON.parse(document.querySelector('script[type="__bundler/template"]').textContent);
    const ext = JSON.parse(document.querySelector('script[type="__bundler/ext_resources"]').textContent);
    const urls = {};
    for (const id of Object.keys(man)) {
      const e = man[id]; let b = Uint8Array.from(atob(e.data), c => c.charCodeAt(0));
      if (e.compressed) b = new Uint8Array(await new Response(new Blob([b]).stream().pipeThrough(new DecompressionStream('gzip'))).arrayBuffer());
      urls[id] = URL.createObjectURL(new Blob([b], { type: e.mime }));
    }
    for (const id of Object.keys(urls)) t = t.split(id).join(urls[id]);
    t = t.replace(/\\s+integrity="[^"]*"/gi, '').replace(/\\s+crossorigin="[^"]*"/gi, '');
    const res = {}; for (const r of ext) res[r.id] = urls[r.uuid];
    window.__resources = res;
    const doc = new DOMParser().parseFromString(t, 'text/html');
    document.documentElement.replaceWith(doc.documentElement);
    for (const old of Array.from(document.scripts)) { const s = document.createElement('script'); for (const a of old.attributes) s.setAttribute(a.name, a.value); s.textContent = old.textContent;
      const p = s.src ? new Promise(r => { s.onload = s.onerror = r; }) : null; old.replaceWith(s); if (p) await p; }
  });`;
  return '<!DOCTYPE html>\n<html>\n<head><meta charset="utf-8"><title>Bear Claw — Kenda</title></head>\n<body>\n'
    + ' <div id="__bundler_loading">Unpacking...</div>\n <script>' + loader + '</script>\n'
    + ' <script type="__bundler/manifest">' + JSON.stringify(m) + '</script>\n'
    + ' <script type="__bundler/template">' + JSON.stringify(template).replace(/<\//g, '<\\/') + '</script>\n'
    + ' <script type="__bundler/ext_resources">' + JSON.stringify([{ id: 'logo', uuid: U(1) }]) + '</script>\n</body>\n</html>\n';
}

const FILE = path.join(fs.mkdtempSync(path.join(require('os').tmpdir(), 'e2e-bundle-')), 'bear-claw.html');
fs.writeFileSync(FILE, bundleHtml());

/** What the page shows: its title, the script line, the loaded images' natural widths, the stylesheet applied. */
const pageState = (frameOrPage) => frameOrPage.evaluate(() => ({
  title: document.title,
  js: (document.getElementById('js') || {}).textContent || null,
  imgs: Array.from(document.images).map((i) => i.naturalWidth),
  css: getComputedStyle(document.body).backgroundColor,
  bg: (getComputedStyle(document.querySelector('.hero') || document.body).backgroundImage || '').slice(0, 4),
  loader: !!document.getElementById('__bundler_loading'),
}));

(async () => {
  let direct = null;
  await run('bundle opened directly', async ({ test, expect }) => {
    await test('the export runs its own loader', async (page) => {
      await page.goto('file://' + FILE);
      await page.waitForFunction(() => document.getElementById('js') && /ran/.test(document.getElementById('js').textContent), null, { timeout: 15000 });
      direct = await pageState(page);
      expect(direct.js === 'scripts ran · logo=set' && direct.imgs[0] === 1, 'direct: ' + JSON.stringify(direct));
      await page.screenshot({ path: shot('0-direct.png') });
    });
  }, { role: 'none' });

  await run('bundle through the Pages UI (admin)', async ({ test, expect }) => {
    await test('turn on Pages, + New → New page, upload, the sheet frames the unpacked page', async (page) => {
      await page.goto(url('manage.php?client=kenda&section=clients&edit=1'));
      const form = page.locator('form[data-client-form]:has(input[name=module][value=pages])');
      await form.locator('button[type=submit]').click();
      await page.waitForFunction(() => { const f = document.querySelector('form[data-client-form] input[name=module][value=pages]'); return !f || f.form.querySelector('input[name=to]').value === '0'; }, null, { timeout: 10000 }).catch(() => {});
      await page.goto(url('pages.php?client=kenda'));
      await page.locator('button:visible:has-text("New")').first().click();
      const href = await page.locator('a[href*="add-page"]:visible').first().getAttribute('href');
      await page.goto(new URL(href, BASE).href);
      await page.fill('[data-page-title]', 'Bear Claw');
      await page.click('button[type=submit]:has-text("Create page")');
      await page.waitForSelector('[data-page-files-input]');
      await page.setInputFiles('[data-page-files-input]', FILE);
      await page.waitForSelector('.studio-upload-status.is-ok, .studio-upload-status.is-error', { timeout: 60000 });
      const st = await page.textContent('[data-upload-status]');
      expect(/Unpacked the self-unpacking page into 4 files/.test(st), 'uploader row: ' + st);
      await page.screenshot({ path: shot('1-uploaded-1440.png'), fullPage: true });

      await page.goto(url('pages.php?client=kenda&status=all'));
      await page.click('[data-pages-list] :text("Bear Claw")');
      await page.waitForSelector('[data-page-detail] iframe[data-preview-frame]', { timeout: 15000 });
      expect(!(await page.$('[data-preview-large]')), 'no "Preview off"');
      expect((await page.getAttribute('[data-server-check]', 'data-server-check')) === 'ok', 'server check ok');
      const frame = page.frameLocator('[data-page-detail] iframe[data-preview-frame]');
      await frame.locator('#js.ok').waitFor({ timeout: 15000 });
      const el = await page.$('[data-page-detail] iframe[data-preview-frame]');
      const inFrame = await pageState(await el.contentFrame());
      expect(!inFrame.loader, 'the stored page is the unpacked page, not the loader');
      expect.eq(inFrame.js, direct.js, 'scripts + window.__resources as when opened directly');
      expect.eq(JSON.stringify(inFrame.imgs), JSON.stringify(direct.imgs), 'images');
      expect.eq(inFrame.css, direct.css, 'stylesheet');
      expect.eq(inFrame.bg, 'url(', 'hero background image');
      await page.waitForTimeout(500);
      await page.screenshot({ path: shot('2-admin-sheet-1440.png') });

      // Open in new tab = the stored file itself
      const view = await page.getAttribute('[data-page-open-tab]', 'href');
      const tab = await page.context().newPage();
      const resp = await tab.goto(new URL(view, BASE).href);
      expect(resp.status() === 200 && Number(resp.headers()['content-length'] || 0) < 4000, 'small HTML served');
      await tab.waitForSelector('#js.ok');
      expect.eq((await pageState(tab)).js, direct.js, 'new tab');
      await tab.close();

      await page.locator('button:visible:has-text("Send for review")').first().click();
      await page.waitForFunction(() => /To Review/.test((document.querySelector('[data-page-detail] .pd-pill') || {}).textContent || ''), null, { timeout: 10000 });
    });
  }, { role: 'admin', reseed: 'viewport' });

  await run('bundle through the Pages UI (client)', async ({ test, expect }) => {
    await test('the client reviews the unpacked page in the frame', async (page) => {
      await page.goto(url('pages.php?client=kenda&status=all'));
      await page.click('[data-pages-list] :text("Bear Claw")');
      await page.waitForSelector('[data-page-detail] iframe[data-preview-frame]', { timeout: 15000 });
      await page.frameLocator('[data-page-detail] iframe[data-preview-frame]').locator('#js.ok').waitFor({ timeout: 15000 });
      expect(!(await page.$('[data-server-check]')), 'no admin-only Server check for the client');
      await page.waitForTimeout(500);
      await page.screenshot({ path: shot('3-client-sheet-1440.png') });
    });
  }, { role: 'client' });
})();
