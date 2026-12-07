/**
 * Hard-goods studio renders (Portarretrato inteligente, Tarjeta de ánimo NFC)
 * made with three.js, rasterized offline by headless Microsoft Edge (WebGL via
 * SwiftShader) and encoded to WebP with PHP GD (tools/renders/towebp.php).
 *
 *   node tools/renders/hardgoods3d/render.mjs                        # everything
 *   node tools/renders/hardgoods3d/render.mjs portarretrato          # one product
 *   node tools/renders/hardgoods3d/render.mjs tarjeta-animo:scene    # one angle
 *   FL_FAST=1 node tools/renders/hardgoods3d/render.mjs ...          # half size preview
 *   ... --out-png <dir>                                              # also keep PNG previews
 *
 * Output: {out}/{product}-{angle}-{w}.webp for w in 480/800/1200. It only
 * ever writes these names — existing images elsewhere are never touched.
 * Browser: Edge by default; set FL_BROWSER to another Chromium binary.
 */
import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';

const here = path.dirname(new URL(import.meta.url).pathname.replace(/^\/(\w:)/, '$1'));
const root = path.resolve(here, '../../..');
const SIZES = [480, 800, 1200];
const RENDER = process.env.FL_FAST ? { width: 1200, height: 1500 } : { width: 2400, height: 3000 };

const PRODUCTS = {
    portarretrato: { out: 'public/images/products/portarretrato/v2', angles: ['hero', 'front', 'side', 'detail', 'scene'] },
    'tarjeta-animo': { out: 'public/images/products/tarjeta-animo', angles: ['hero', 'back', 'pair', 'detail', 'scene'] },
};

const args = process.argv.slice(2);
const pngDirArg = args.indexOf('--out-png');
const pngDir = pngDirArg >= 0 ? args.splice(pngDirArg, 2)[1] : null;
const jobs = (args.length ? args : Object.keys(PRODUCTS)).flatMap((a) => {
    const [product, angle] = a.split(':');

    if (!PRODUCTS[product]) {
        throw new Error(`Unknown product ${product}`);
    }

    return (angle ? [angle] : PRODUCTS[product].angles).map((ang) => ({ product, angle: ang }));
});

// --- static server -----------------------------------------------------------
const types = { '.html': 'text/html', '.js': 'text/javascript', '.mjs': 'text/javascript', '.png': 'image/png', '.webp': 'image/webp', '.jpeg': 'image/jpeg', '.jpg': 'image/jpeg', '.json': 'application/json' };
const server = http.createServer((req, res) => {
    const file = path.join(root, decodeURIComponent(new URL(req.url, 'http://x').pathname));

    if (!file.startsWith(root) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) {
        res.writeHead(404).end();

        return;
    }

    res.writeHead(200, { 'Content-Type': types[path.extname(file)] ?? 'application/octet-stream', 'Cache-Control': 'no-store' });
    fs.createReadStream(file).pipe(res);
});
await new Promise((r) => server.listen(0, '127.0.0.1', r));
const base = `http://127.0.0.1:${server.address().port}`;

// --- browser over CDP --------------------------------------------------------
const browser = process.env.FL_BROWSER ?? 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
const port = 9300 + Math.floor(Math.random() * 400);
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'fl-hg-'));
const proc = spawn(browser, [
    '--headless=new', '--hide-scrollbars', '--use-angle=swiftshader', '--enable-unsafe-swiftshader', '--ignore-gpu-blocklist',
    '--no-first-run', '--no-default-browser-check', '--disable-extensions',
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

if (!wsUrl) {
    proc.kill();
    server.close();
    throw new Error(`Could not reach ${browser} over CDP`);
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
await send('Emulation.setDeviceMetricsOverride', { width: 600, height: 750, deviceScaleFactor: 1, mobile: false });

const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'fl-hg-png-'));

try {
    for (const { product, angle } of jobs) {
        const t0 = Date.now();
        await send('Page.navigate', { url: `${base}/tools/renders/hardgoods3d/stage.html?product=${product}&angle=${angle}&w=${RENDER.width}&h=${RENDER.height}${process.env.FL_QS ? `&${process.env.FL_QS}` : ''}` });
        let data = null;

        for (let i = 0; i < 900 && !data; i++) {
            await sleep(500);
            const r = await send('Runtime.evaluate', { expression: 'window.__result ?? null', returnByValue: true });
            data = r.result?.result?.value ?? null;
        }

        if (!data || !data.startsWith('data:image/png')) {
            throw new Error(`${product}:${angle} did not render (${String(data).slice(0, 400)})`);
        }

        const png = path.join(tmp, `${product}-${angle}.png`);
        fs.writeFileSync(png, Buffer.from(data.split(',')[1], 'base64'));

        if (pngDir) {
            fs.mkdirSync(pngDir, { recursive: true });
            execFileSync('php', ['-r', '$s=imagecreatefrompng($argv[1]);$d=imagescale($s,960,1200,IMG_BICUBIC);imagepng($d,$argv[2]);', png, path.join(pngDir, `${product}-${angle}.png`)]);
        }

        if (!process.env.FL_NO_WEBP) {
            const out = path.join(root, PRODUCTS[product].out);
            fs.mkdirSync(out, { recursive: true });

            for (const w of SIZES) {
                execFileSync('php', [path.join(root, 'tools/renders/towebp.php'), png, path.join(out, `${product}-${angle}-${w}.webp`), String(w), '86'], { stdio: 'inherit' });
            }
        }

        console.log(`✓ ${product}:${angle} (${((Date.now() - t0) / 1000).toFixed(1)}s)`);
    }
} finally {
    ws.close();
    proc.kill();
    server.close();
}
