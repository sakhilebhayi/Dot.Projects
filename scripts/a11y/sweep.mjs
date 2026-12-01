// EA-6 (X-03): axe-core over every page a signed-in project manager reaches, desktop and phone, light and dark.
// Crawls same-origin links from the dashboard (GET only, no logout, no downloads), up to --max pages, and fails on any
// serious or critical WCAG 2.0-2.2 A/AA violation. Also fails on horizontal overflow at 375 px and on page errors.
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
for (const [label, width, height, scheme] of [['desktop light', 1440, 900, 'light'], ['phone dark', 375, 812, 'dark']]) {
    await page.setViewportSize({ width, height });
    await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' });
    for (const url of pages) {
        await page.goto(url, { waitUntil: 'networkidle' });
        // The app's own theme switch follows the stored choice; mirror the scheme so dark is really tested.
        await page.evaluate((s) => { document.documentElement.classList.toggle('dark', s === 'dark'); document.documentElement.dataset.theme = s; }, scheme);
        await page.addScriptTag({ content: AXE });
        const r = await page.evaluate(async () => {
            const out = await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] } });
            return out.violations.filter((v) => ['serious', 'critical'].includes(v.impact)).map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.length, target: v.nodes[0]?.target?.join(' '), detail: v.id === 'color-contrast' ? (({ fgColor, bgColor, contrastRatio }) => `${fgColor} on ${bgColor} = ${contrastRatio}`)(v.nodes[0]?.any?.[0]?.data ?? {}) : '' }));
        });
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
await browser.close();
for (const e of errors) console.log('ERROR ' + e);
if (OUT) writeFileSync(OUT, JSON.stringify({ pages, results, errors }, null, 2));
console.log(`== ${pages.length} pages x 2 states; ${failed} failing page states; ${errors.length} page errors`);
process.exit(failed || errors.length ? 1 : 0);
