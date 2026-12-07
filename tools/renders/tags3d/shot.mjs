/**
 * QA screenshot of ONE element (headless Edge/Chrome over CDP):
 *   node tools/renders/tags3d/shot.mjs <url> <width> <out.png> <css selector> [index]
 */
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const [url, width, out, selector, index = '0'] = process.argv.slice(2);
const browser = process.env.FL_BROWSER ?? 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
const port = 9400 + Math.floor(Math.random() * 400);
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'fl-shot-'));
const proc = spawn(browser, ['--headless=new', '--hide-scrollbars', '--use-angle=swiftshader', '--enable-unsafe-swiftshader', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, 'about:blank'], { stdio: 'ignore' });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let wsUrl;

for (let i = 0; i < 60 && !wsUrl; i++) {
    await sleep(200);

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

    if (msg.method === 'Runtime.exceptionThrown') {
        console.log('[page error]', msg.params.exceptionDetails.exception?.description ?? msg.params.exceptionDetails.text);
    }

    if (msg.id && pending.has(msg.id)) {
        pending.get(msg.id)(msg);
        pending.delete(msg.id);
    }
});
const send = (method, params = {}) => new Promise((resolve) => {
    const n = ++id;
    pending.set(n, resolve);
    ws.send(JSON.stringify({ id: n, method, params }));
});
const w = Number(width);
await send('Runtime.enable');
await send('Emulation.setDeviceMetricsOverride', { width: w, height: 1000, deviceScaleFactor: 2, mobile: w < 768 });
await send('Page.enable');
await send('Page.navigate', { url });
await sleep(2500);
let r;

for (let attempt = 0; attempt < 4; attempt++) {
    r = await send('Runtime.evaluate', {
    expression: `(async()=>{let el;for(let i=0;i<120&&!el;i++){el=[...document.querySelectorAll(${JSON.stringify(selector)})][${Number(index)}];if(!el)await new Promise(r=>setTimeout(r,250));}if(!el)return null;el.scrollIntoView({block:'center'});await new Promise(r=>setTimeout(r,2500));const b=el.getBoundingClientRect();return JSON.stringify({x:b.x+scrollX,y:b.y+scrollY,w:b.width,h:b.height});})()`,
    awaitPromise: true,
    returnByValue: true,
    });

    if (!r.error) {
        break;
    }

    await sleep(2000);
}

const box = r.result?.result?.value ? JSON.parse(r.result.result.value) : null;

if (!box) {
    console.log('selector not found', JSON.stringify(r).slice(0, 500));
} else {
    const shot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true, clip: { x: box.x, y: box.y, width: box.w, height: box.h, scale: 1 } });
    fs.writeFileSync(out, Buffer.from(shot.result.data, 'base64'));
    console.log(`${out} ${Math.round(box.w)}x${Math.round(box.h)}`);
}

ws.close();
proc.kill();
