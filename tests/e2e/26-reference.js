/* Tires: Reference (product) images vs Series renders in the browser — the Tires list's two tally lines, the
   "Reference images" focus (overview, state chips, rows), the tire page's two state lines, and the viewer's
   "Not a reference image…" sheet (admin). Phones: no sideways scroll. Screenshots (1440 dark, 390 light, 320 light) →
   $REF_SHOTS_DIR (default $PORTAL_TEST_ROOT/shots/reference). */
'use strict';
const path = require('path');
const fs = require('fs');
const { execFileSync } = require('child_process');
const { run, url } = require('./lib');

const ROOT = process.env.PORTAL_TEST_ROOT || '/tmp/portal-test';
const SHOTS = process.env.REF_SHOTS_DIR || path.join(ROOT, 'shots', 'reference');
fs.mkdirSync(SHOTS, { recursive: true });
const shot = (name) => path.join(SHOTS, name);
const noOverflow = (page) => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
const theme = (ctx, mode) => ctx.addInitScript((m) => { try { localStorage.setItem('portal.theme', m); } catch (e) {} }, mode);

function sql(query, params) {
  const php = `$p=new PDO('mysql:host=localhost;dbname='.getenv('PORTAL_TEST_DB').';charset=utf8mb4',getenv('PORTAL_TEST_DB_USER'),getenv('PORTAL_TEST_DB_PASS'));`
    + `$s=$p->prepare($argv[1]);$s->execute(json_decode($argv[2],true));echo json_encode($s->columnCount()?$s->fetchAll(PDO::FETCH_ASSOC):[]);`;
  const env = Object.assign({ PORTAL_TEST_DB: 'portal_test', PORTAL_TEST_DB_USER: 'portal_test', PORTAL_TEST_DB_PASS: 'portal_test' }, process.env);
  return JSON.parse(execFileSync('php', ['-r', php, query, JSON.stringify(params || [])], { env }).toString() || '[]');
}

(async () => {
  await run('reference vs series (admin)', async ({ test, expect, viewport, ctx }) => {
    const tag = viewport === 'desktop' ? '1440-dark' : (viewport === 'phone' ? '390-light' : '320-light');
    await theme(ctx, viewport === 'desktop' ? 'dark' : 'light');

    await test('Tires list: a Reference line and a Series line per tire; the focus shows reference images only', async (page) => {
      sql("UPDATE tire_images SET status = 'denied' WHERE id = 2");
      await page.goto(url('assets.php?client=kenda&view=collections'));
      const ref = await page.textContent('[data-collection="1"] [data-tally="reference"]');
      const ser = await page.textContent('[data-collection="1"] [data-tally="series"]');
      expect(/Reference\s+2 approved · 1 needs changes/.test(ref), 'reference line: ' + ref);
      expect(/2 series\s+2 to review · 10 approved · 2 need changes/.test(ser), 'series line: ' + ser);
      expect(await page.isVisible('[data-collection="1"] [data-tally="series"]'), 'both lines visible');
      expect(await noOverflow(page), 'no horizontal overflow');
      await page.screenshot({ path: shot(`list-${tag}.png`), fullPage: true });
      await page.click('[data-focus-chip="ref"]');
      await page.waitForSelector('[data-ref-overview]');
      expect(!(await page.$('[data-tally="series"]')), 'no series numbers in the focus');
      expect(await page.isVisible('[data-collection="1"] [data-ref-mini]'), 'the reference images themselves');
      expect.eq(await page.$$eval('[data-collection="1"] [data-ref-mini-tile][data-status="denied"]', (els) => els.length), 1, 'the one that needs changes');
      expect(await noOverflow(page), 'no horizontal overflow (focus)');
      await page.screenshot({ path: shot(`focus-${tag}.png`), fullPage: true });
      await page.click('[data-ref-state-chip="denied"]');
      await page.waitForSelector('[data-ref-state-chip="denied"][aria-current="page"]');
      expect.eq(await page.$$eval('[data-collection]', (els) => els.length), 1, 'only the tire whose reference images need changes');
    });

    await test('tire page: Reference images and Series images, each with its own state; Show only these', async (page) => {
      await page.goto(url('assets.php?client=kenda&view=collections&item=1'));
      await page.waitForSelector('[data-tire-kinds]');
      expect.eq(await page.getAttribute('[data-tire-kind="reference"]', 'data-kind-state'), 'allok');
      expect.eq(await page.getAttribute('[data-tire-kind="series"]', 'data-kind-state'), 'denied');
      expect(await noOverflow(page), 'no horizontal overflow');
      await page.screenshot({ path: shot(`tire-${tag}.png`), fullPage: false });
      await page.click('[data-ref-only-link]');
      await page.waitForSelector('#assetsGrid[data-series="ref"]');
    });

    await test('viewer ⋯ "Not a reference image…" → the sheet, the series of its folder preselected, back with the renders', async (page) => {
      sql('UPDATE tire_images SET series_id = NULL, sort_order = 0 WHERE id = 5');   // a Series 1 render promoted to reference
      await page.goto(url('assets.php?client=kenda&view=collections&item=1&series=ref&filter=approved'));
      await page.click('#image-5');
      await page.waitForFunction(() => document.querySelector('[data-viewer]').classList.contains('is-visible'));
      await page.click('[data-viewer-more]');
      await page.waitForSelector('[data-viewer-menu]:not([hidden])');
      expect(await page.isVisible('[data-viewer-unset-reference]'), 'the menu item');
      await page.click('[data-viewer-unset-reference]');
      await page.waitForFunction(() => { const s = document.getElementById('asActionSheet'); return s && s.classList.contains('is-visible'); });
      expect.eq(await page.$eval('[data-unref-series]', (s) => s.options[s.selectedIndex].textContent), 'Series 1', 'its own folder preselected');
      await page.waitForTimeout(300);
      await page.screenshot({ path: shot(`unref-sheet-${tag}.png`) });
      await Promise.all([page.waitForNavigation(), page.click('[data-unref-submit]')]);
      expect.eq(sql('SELECT series_id FROM tire_images WHERE id = 5')[0].series_id, 1, 'back in Series 1');
      expect(!(await page.$('#image-5')), 'gone from the reference grid');
    });
  }, { role: 'admin', viewports: ['desktop', 'phone', 'w320'], reseed: 'test' });

  await run('reference vs series (client)', async ({ test, expect }) => {
    await test('the client has the focus too, never the admin menu item', async (page) => {
      await page.goto(url('assets.php?client=kenda&view=collections&focus=ref'));
      await page.waitForSelector('[data-ref-overview]');
      expect(await noOverflow(page), 'no horizontal overflow');
      await page.goto(url('assets.php?client=kenda&view=collections&item=1&series=ref&filter=approved'));
      expect(!(await page.$('[data-viewer-unset-reference]')), 'no admin menu row');
    });
  }, { role: 'client', viewports: ['phone'], reseed: 'test' });
})();
