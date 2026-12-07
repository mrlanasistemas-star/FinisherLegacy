/**
 * Studio renders of the Finisher Legacy Tag designs (docs/cambios), made
 * from the SAME three.js model as the site (resources/js/components/three/
 * tagModel.ts), rasterized by headless Edge/Chrome (WebGL via SwiftShader)
 * and encoded to WebP with PHP GD (tools/renders/towebp.php).
 *
 *   node tools/renders/tags3d/render.mjs                    # everything
 *   node tools/renders/tags3d/render.mjs carmesi:hero group # some jobs
 *   FL_FAST=1 node tools/renders/tags3d/render.mjs ...      # half size preview
 *   ... --out-png <dir>                                     # also keep PNGs
 *   ... --locale en                                         # English set (default: es)
 *
 * stage.ts is bundled with rolldown (`@` → resources/js), the repo is
 * served on a random local port (public/ first, so /images and /build
 * resolve like on the site), stage.html renders at 2× the largest output
 * and hands back a PNG data URL over CDP. One set per language — the
 * phrase, "ACERCA TU CELULAR"/"TAP NFC" and the back line are printed in
 * that language, never mixed. Output (never overwrites other folders):
 * public/images/collections/tag-art-v2/{es|en}/
 *   {design}-{hero|front|back|detail}-{480|800|1200}.webp
 *   coleccion-signature-{w}.webp, coleccion-signature-noche-{w}.webp
 * (the loose files directly in tag-art-v2/ are the first, English-phrase
 * set from before 2026-12-07, kept for old links.)
 */
import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { build } from 'rolldown';

const here = path.dirname(new URL(import.meta.url).pathname.replace(/^\/(\w:)/, '$1'));
const root = path.resolve(here, '../../..');
const args = process.argv.slice(2);
const localeArg = args.indexOf('--locale');
const locale = localeArg >= 0 ? args.splice(localeArg, 2)[1] : 'es';

if (!['es', 'en'].includes(locale)) {
    throw new Error(`Unknown locale ${locale} (es | en)`);
}

const outDir = path.join(root, 'public/images/collections/tag-art-v2', locale);
const SIZES = [480, 800, 1200];
const k = process.env.FL_FAST ? 0.5 : 1;
const PORTRAIT = { width: 2400 * k, height: 3000 * k };
const WIDE = { width: 3200 * k, height: 2000 * k };
const DESIGNS = ['carmesi', 'rose', 'grafito-oro', 'carbono-forjado'];
const VIEWS = ['hero', 'front', 'back', 'detail'];

const BROWSERS = [
    process.env.FL_BROWSER,
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
].filter(Boolean);

const pngArg = args.indexOf('--out-png');
const pngDir = pngArg >= 0 ? args.splice(pngArg, 2)[1] : null;
const all = [...DESIGNS.flatMap((d) => VIEWS.map((v) => `${d}:${v}`)), 'group', 'group-night'];
const jobs = (args.length ? args : all).map((a) => {
    if (a === 'group' || a === 'group-night') {
        return { design: 'carmesi', view: a, size: WIDE, name: a === 'group' ? 'coleccion-signature' : 'coleccion-signature-noche' };
    }

    const [design, view = 'hero', variant] = a.split(':');

    if (!DESIGNS.includes(design)) {
        throw new Error(`Unknown design ${design}`);
    }

    return { design, view, size: PORTRAIT, phrase: variant !== 'tap', name: `${design}-${view}${variant === 'tap' ? '-tap' : ''}` };
});

// --- bundle stage.ts (same modules as the site) ------------------------------
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'fl-tags3d-'));
await build({
    input: path.join(here, 'stage.ts'),
    resolve: { alias: { '@': path.join(root, 'resources/js') } },
    output: { file: path.join(tmp, 'stage.js'), format: 'esm', codeSplitting: false },
    logLevel: 'warn',
});

// --- static server -------------------------------------------------------------
const types = { '.html': 'text/html', '.js': 'text/javascript', '.json': 'application/json', '.png': 'image/png', '.webp': 'image/webp', '.css': 'text/css', '.woff2': 'font/woff2', '.woff': 'font/woff' };
const server = http.createServer((req, res) => {
    const url = decodeURIComponent(new URL(req.url, 'http://x').pathname);
    const candidates = url.startsWith('/__bundle/')
        ? [path.join(tmp, url.slice('/__bundle/'.length))]
        : [path.join(root, 'public', url), path.join(root, url)];
    const file = candidates.find((f) => (f.startsWith(root) || f.startsWith(tmp)) && fs.existsSync(f) && fs.statSync(f).isFile());

    if (!file) {
        res.writeHead(404).end();

        return;
    }

    res.writeHead(200, { 'Content-Type': types[path.extname(file)] ?? 'application/octet-stream', 'Cache-Control': 'no-store' });
    fs.createReadStream(file).pipe(res);
});
await new Promise((r) => server.listen(0, '127.0.0.1', r));
const base = `http://127.0.0.1:${server.address().port}`;

// --- browser over CDP --------------------------------------------------------------
const browser = BROWSERS.find((b) => fs.existsSync(b));

if (!browser) {
    throw new Error(`No Chromium browser found (set FL_BROWSER). Tried:\n  ${BROWSERS.join('\n  ')}`);
}

console.log(`Browser: ${browser} · ${locale}${process.env.FL_FAST ? ' · FAST' : ''}`);
const port = 9650 + Math.floor(Math.random() * 120);
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'fl-tags3d-profile-'));
const proc = spawn(browser, [
    '--headless=new', '--hide-scrollbars', '--use-angle=swiftshader', '--enable-unsafe-swiftshader', '--ignore-gpu-blocklist',
    `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, 'about:blank',
], { stdio: 'ignore' });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let wsUrl;

for (let i = 0; i < 80 && !wsUrl; i++) {
    await sleep(250);

    try {
        wsUrl = (await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()).find((t) => t.type === 'page')?.webSocketDebuggerUrl;
    } catch {}
}

const ws = new WebSocket(wsUrl);
await new Promise((r) => ws.addEventListener('open', r));
let id = 0;
const pending = new Map();
ws.addEventListener('message', (e) => {
    const msg = JSON.parse(e.data);

    if (msg.method === 'Runtime.consoleAPICalled') {
        console.log('   [page]', msg.params.args.map((a) => a.value ?? a.description).join(' '));
    }

    if (msg.method === 'Runtime.exceptionThrown') {
        console.log('   [page error]', msg.params.exceptionDetails.exception?.description ?? msg.params.exceptionDetails.text);
    }

    if (msg.id && pending.has(msg.id)) {
        pending.get(msg.id)(msg);
        pending.delete(msg.id);
    }
});
const send = (method, params = {}) =>
    new Promise((resolve) => {
        const n = ++id;
        pending.set(n, resolve);
        ws.send(JSON.stringify({ id: n, method, params }));
    });

await send('Runtime.enable');
await send('Page.enable');
await send('Emulation.setDeviceMetricsOverride', { width: 800, height: 1000, deviceScaleFactor: 1, mobile: false });
fs.mkdirSync(outDir, { recursive: true });

try {
    for (const job of jobs) {
        const t0 = Date.now();
        const qs = new URLSearchParams({ design: job.design, view: job.view, w: String(job.size.width), h: String(job.size.height), phrase: job.phrase === false ? '0' : '1', locale });
        await send('Page.navigate', { url: `${base}/tools/renders/tags3d/stage.html?${qs}` });
        let data = null;

        for (let i = 0; i < 900 && !data; i++) {
            await sleep(400);
            const r = await send('Runtime.evaluate', { expression: 'window.__result ?? null', returnByValue: true });
            data = r.result?.result?.value ?? null;
        }

        if (!data || !data.startsWith('data:image/png')) {
            throw new Error(`${job.name} did not render (${String(data).slice(0, 400)})`);
        }

        const png = path.join(tmp, `${job.name}.png`);
        fs.writeFileSync(png, Buffer.from(data.split(',')[1], 'base64'));

        if (pngDir) {
            fs.mkdirSync(pngDir, { recursive: true });
            fs.copyFileSync(png, path.join(pngDir, `${job.name}.png`));
        }

        for (const w of SIZES) {
            execFileSync('php', [path.join(root, 'tools/renders/towebp.php'), png, path.join(outDir, `${job.name}-${w}.webp`), String(w), '86'], { stdio: 'inherit' });
        }

        console.log(`✓ ${job.name} (${((Date.now() - t0) / 1000).toFixed(1)}s)`);
    }
} finally {
    ws.close();
    proc.kill();
    server.close();
}
