// EA-6 (X-03), deepened in EA-8 (A-02): axe-core over every page a signed-in project manager reaches, at three widths
// (desktop 1440, tablet 768, phone 375) in light AND dark, so six states per page. Crawls same-origin links from the
// dashboard (GET only, no logout, no downloads), up to --max pages, and fails on any moderate, serious or critical
// WCAG 2.0-2.2 A/AA violation that is not in ALLOW below. Also fails on horizontal overflow below 768 px and on page errors.
// Then a keyboard smoke test (Tab through the board, move a card by keyboard and hear it, delete-confirm focus, open the
// notification bell and close it with Escape). Any of these failing fails the job.
//   node scripts/a11y/sweep.mjs --base http://127.0.0.1:8490 --email test@example.com --password password [--max 80]
import { chromium } from 'playwright-core';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';

const arg = (name, fallback) => { const i = process.argv.indexOf('--' + name); return i > -1 ? process.argv[i + 1] : fallback; };
const BASE = arg('base', 'http://127.0.0.1:8490');
const MAX = Number(arg('max', '80'));
const OUT = arg('json', null);
const SHOTS = arg('shots', null); // a folder: full-page screenshots of the pages listed in --shot-paths (comma separated)
const SHOT_PATHS = (arg('shot-paths', '/dashboard,/projects/1/board,/teams/2') || '').split(',');
const AXE = readFileSync(new URL('../../node_modules/axe-core/axe.min.js', import.meta.url), 'utf8');
const CHROME = [process.env.CHROME_BIN, '/usr/bin/google-chrome', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'].filter(Boolean).find((p) => existsSync(p));
// Accepted findings, each with the reason. Empty means nothing is accepted. An entry is { id: 'axe-rule-id', target: /regex on the first node's selector/, reason: '...' }.
const ALLOW = [];
const IMPACTS = ['moderate', 'serious', 'critical'];
const allowed = (v) => ALLOW.some((a) => a.id === v.id && (!a.target || a.target.test(v.target ?? '')));
const SKIP = /\/(logout|sso\/|auth\/|user\/profile-photo|reports\/.*export|.*\.csv|.*\/download|documents\/\d+$|guardian|up\b|ready\b|csp-report|\.well-known)/;

const browser = await chromium.launch({ executablePath: CHROME, headless: true });
const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, bypassCSP: true }); // only so axe can be injected; the app's CSP is tested elsewhere
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(`${page.url()}: ${e.message}`));

await page.goto(BASE + '/login');
await page.fill('input[name=email]', arg('email', 'test@example.com'));
await page.fill('input[name=password]', arg('password', 'password'));
await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
if (page.url().includes('/login')) { console.error('sign-in failed'); process.exit(2); }

const norm = (u) => { const x = new URL(u, BASE); x.hash = ''; return x.toString(); };
const queue = [norm('/dashboard')];
const seen = new Set(queue);
const pages = [];
while (queue.length && pages.length < MAX) {
    const url = queue.shift();
    const res = await page.goto(url, { waitUntil: 'networkidle' }).catch(() => null);
    if (!res || res.status() >= 400 || !res.headers()['content-type']?.includes('text/html')) {
        if (res && res.status() >= 500) errors.push(`${url}: HTTP ${res.status()}`);
        continue;
    }
    pages.push(url);
    const links = await page.$$eval('a[href]', (as) => as.map((a) => a.href));
    for (const l of links) {
        if (!l.startsWith(BASE)) continue;
        const n = norm(l);
        // One of each record page is enough: collapse numeric ids in the path for de-duplication.
        const shape = new URL(n).pathname.replace(/\/\d+/g, '/#');
        if (SKIP.test(new URL(n).pathname) || [...seen].some((s) => new URL(s).pathname.replace(/\/\d+/g, '/#') === shape)) continue;
        seen.add(n); queue.push(n);
    }
}

const results = [];
let failed = 0;
const STATES = [];
for (const scheme of ['light', 'dark']) for (const [name, width, height] of [['desktop', 1440, 900], ['tablet', 768, 1024], ['phone', 375, 812]]) STATES.push([`${name} ${scheme}`, width, height, scheme]);
for (const [label, width, height, scheme] of STATES) {
    await page.setViewportSize({ width, height });
    await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' });
    for (const url of pages) {
        await page.goto(url, { waitUntil: 'networkidle' });
        // The app's own theme switch follows the stored choice; mirror the scheme so dark is really tested.
        await page.evaluate((s) => { document.documentElement.classList.toggle('dark', s === 'dark'); document.documentElement.dataset.theme = s; }, scheme);
        await page.addScriptTag({ content: AXE });
        const r = (await page.evaluate(async (impacts) => {
            const out = await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] } });
            return out.violations.filter((v) => impacts.includes(v.impact)).map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.length, target: v.nodes[0]?.target?.join(' '), detail: v.id === 'color-contrast' ? (({ fgColor, bgColor, contrastRatio }) => `${fgColor} on ${bgColor} = ${contrastRatio}`)(v.nodes[0]?.any?.[0]?.data ?? {}) : '' }));
        }, IMPACTS)).filter((v) => !allowed(v));
        if (SHOTS && SHOT_PATHS.includes(url.replace(BASE, ''))) {
            await page.screenshot({ path: `${SHOTS}/${label.replace(' ', '-')}${url.replace(BASE, '').replace(/\//g, '_')}.png`, fullPage: false });
        }
        const overflow = width < 768 ? await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth) : 0;
        if (r.length || overflow > 1) failed++;
        results.push({ label, url: url.replace(BASE, ''), violations: r, overflow });
        for (const v of r) console.log(`FAIL ${label} ${url.replace(BASE, '')} ${v.id} (${v.impact}, ${v.nodes} nodes) ${v.target} ${v.detail}`);
        if (overflow > 1) console.log(`FAIL ${label} ${url.replace(BASE, '')} horizontal overflow ${overflow}px`);
    }
}
// ---- keyboard smoke test (EA-8, A-02): what a person without a mouse does on the busiest screens.
await page.setViewportSize({ width: 1440, height: 900 });
await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' });
const kb = [];
const kbFail = (msg) => { kb.push(msg); console.log('FAIL keyboard ' + msg); };
const activeInfo = () => page.evaluate(() => { const a = document.activeElement; return a ? { tag: a.tagName, type: a.type || '', id: a.id, text: (a.getAttribute('aria-label') || a.textContent || '').trim().slice(0, 40), visible: a.matches(':focus-visible'), outline: getComputedStyle(a).outlineStyle !== 'none' && parseFloat(getComputedStyle(a).outlineWidth) > 0 || getComputedStyle(a).boxShadow !== 'none' } : null; });
const boardUrl = pages.find((u) => /\/projects\/\d+\/board$/.test(u));
const taskUrl = pages.find((u) => /\/projects\/\d+\/tasks\/\d+$/.test(u));
if (!boardUrl) kbFail('no board page was reached by the crawl');
else {
    await page.goto(boardUrl, { waitUntil: 'networkidle' });
    // 1. Tab through the page: focus moves on every press (no trap), always shows a ring, and reaches the card controls.
    await page.evaluate(() => document.activeElement?.blur());
    let last = '', same = 0; const seen = new Set(); const noRing = [];
    for (let i = 0; i < 80; i++) {
        await page.keyboard.press('Tab');
        const a = await activeInfo();
        const key = a ? `${a.tag}#${a.id}:${a.text}` : '';
        same = key === last ? same + 1 : 0; last = key; seen.add(key);
        // Date and time fields hand focus to their own native parts (day, month, year, picker), which the browser rings itself.
        if (a && a.tag !== 'BODY' && !a.outline && !['date', 'time'].includes(a.type)) noRing.push(key);
        // A date field legitimately keeps focus through its day, month and year parts.
        if (same >= (a?.type === 'date' || a?.type === 'time' ? 8 : 3)) { kbFail(`Tab is stuck on ${key} (keyboard trap)`); break; }
    }
    if (seen.size < 10) kbFail(`Tab reached only ${seen.size} distinct controls on the board`);
    if (noRing.length) kbFail(`focused controls with no focus ring: ${[...new Set(noRing)].join(' | ')}`);
    // 2. Move a card with the keyboard: it is announced, and focus is back on that card's select.
    // A card that is not waiting on another (a blocked card refuses to move and says why in a role=alert notice).
    const sel = page.locator('.pg-task:not(:has(.pg-pill--warning)) select.pg-task-move').first();
    if (await sel.count()) {
        const id = await sel.getAttribute('id');
        await sel.focus();
        const options = await sel.locator('option').evaluateAll((os) => os.map((o) => o.value));
        const here = await sel.inputValue();
        await sel.selectOption(options.find((o) => o !== here && o !== 'done') ?? options[0]);
        const said = await page.waitForFunction(() => /^Moved /.test(document.getElementById('board-announce')?.textContent?.trim() ?? ''), null, { timeout: 5000 }).then(() => true).catch(() => false);
        if (!said) kbFail('moving a card by keyboard is not announced in the status region');
        const ok = await page.waitForFunction((i) => document.activeElement?.id === i, id, { timeout: 5000 }).then(() => true).catch(() => false);
        if (!ok) kbFail(`after moving a card by keyboard, focus is not back on ${id}`);
    } else kbFail('the board has no keyboard move select');
    // 3. The notification bell opens by keyboard, and Escape closes it and returns focus to it.
    const bell = page.locator('[data-dh-bell] [data-dh-menu-trigger]').first();
    if (await bell.count()) {
        // Poll for each state: Alpine and Livewire settle a moment after the key press, and a single read races them.
        const settle = (fn) => page.waitForFunction(fn, null, { timeout: 4000 }).then(() => true).catch(() => false);
        const expanded = (want) => settle(`document.querySelector('[data-dh-bell] [data-dh-menu-trigger]')?.getAttribute('aria-expanded') === '${want}'`);
        await bell.focus(); await page.keyboard.press('Enter');
        if (!(await expanded('true'))) kbFail('the notification bell does not open with Enter');
        await page.keyboard.press('Escape');
        if (!(await expanded('false'))) kbFail('Escape does not close the notification bell');
        if (!(await settle(`document.activeElement === document.querySelector('[data-dh-bell] [data-dh-menu-trigger]')`))) kbFail('after Escape, focus is not back on the notification bell');
    } else kbFail('no notification bell on the board page');
}
// 4. A destructive confirm puts focus on the safe button and gives it back on cancel.
if (!taskUrl) kbFail('no task page was reached by the crawl');
else {
    await page.goto(taskUrl, { waitUntil: 'networkidle' });
    const del = page.locator('#task-delete-open');
    if (await del.count()) {
        await del.focus(); await page.keyboard.press('Enter');
        const safe = await page.waitForFunction(() => document.activeElement?.textContent?.trim() === 'Keep it', null, { timeout: 5000 }).then(() => true).catch(() => false);
        if (!safe) kbFail('opening the delete-task confirm does not put focus on "Keep it"');
        if (!(await page.locator('[role=alert]').filter({ hasText: 'cannot be undone' }).count())) kbFail('the delete-task prompt is not announced (role=alert)');
        await page.keyboard.press('Enter');
        const back = await page.waitForFunction(() => document.activeElement?.id === 'task-delete-open', null, { timeout: 5000 }).then(() => true).catch(() => false);
        if (!back) kbFail('cancelling the delete-task confirm does not return focus to "Delete task"');
    } else kbFail('the task page has no delete button for this account');
}
failed += kb.length;

await browser.close();
for (const e of errors) console.log('ERROR ' + e);
if (OUT) writeFileSync(OUT, JSON.stringify({ pages, results, keyboard: kb, errors }, null, 2));
console.log(`== ${pages.length} pages x ${STATES.length} states + keyboard smoke (${kb.length} failing); ${failed} failing page states; ${errors.length} page errors`);
process.exit(failed || errors.length ? 1 : 0);
