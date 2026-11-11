// Local Chrome DevTools only; no browser package or application service is required.
import { pathToFileURL } from 'node:url';
import { writeFile } from 'node:fs/promises';
const [port, fixture, width, screenshot] = process.argv.slice(2);
const pages = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
const target = pages.find(page => page.type === 'page');
if (!target) throw Error('Chrome did not expose a page');
const socket = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((resolve, reject) => { socket.addEventListener('open', resolve, { once: true }); socket.addEventListener('error', reject, { once: true }); });
let id = 0;
const pending = new Map();
socket.addEventListener('message', ({ data }) => {
    const message = JSON.parse(data);
    const request = pending.get(message.id);
    if (request) {
        pending.delete(message.id);
        message.error ? request.reject(Error(JSON.stringify(message.error))) : request.resolve(message.result);
    }
});
const send = (method, params = {}) => new Promise((resolve, reject) => {
    const requestId = ++id;
    pending.set(requestId, { resolve, reject });
    socket.send(JSON.stringify({ id: requestId, method, params }));
});
try {
    await send('Page.enable');
    await send('Emulation.setDeviceMetricsOverride', { width: Number(width), height: 900, deviceScaleFactor: 1, mobile: Number(width) < 600 });
    const loaded = new Promise(resolve => {
        const handler = ({ data }) => {
            if (JSON.parse(data).method === 'Page.loadEventFired') { socket.removeEventListener('message', handler); resolve(); }
        };
        socket.addEventListener('message', handler);
    });
    await send('Page.navigate', { url: pathToFileURL(fixture).href });
    await loaded;
    const result = await send('Runtime.evaluate', {
        expression: `new Promise((resolve, reject) => {
            const deadline = Date.now() + 5000;
            const check = () => {
                const result = document.getElementById('revenue-browser-result');
                if (result?.textContent) return resolve(JSON.parse(result.textContent));
                if (Date.now() > deadline) return reject(Error('Browser probe timed out'));
                setTimeout(check, 20);
            };
            check();
        })`,
        awaitPromise: true, returnByValue: true,
    });
    if (result.exceptionDetails) throw Error(JSON.stringify(result.exceptionDetails));
    if (screenshot && result.result.value.ok) {
        const { cssContentSize } = await send('Page.getLayoutMetrics');
        const captured = await send('Page.captureScreenshot', {
            format: 'png', captureBeyondViewport: true,
            clip: { x: 0, y: 0, width: Number(width), height: cssContentSize.height, scale: 1 },
        });
        await writeFile(screenshot, Buffer.from(captured.data, 'base64'));
    }
    process.stdout.write(JSON.stringify(result.result.value));
} finally {
    socket.close();
}
