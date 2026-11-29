import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { once } from 'node:events';

// 使用真实 Blade 输出和隔离浏览器；所有请求都由 CDP 拦截，不提交实际安装。
const executable = process.env.PTADMIN_TEST_BROWSER;
assert(executable, 'Set PTADMIN_TEST_BROWSER to a Chromium or Chrome executable.');
const html = execFileSync(process.env.PHP_BINARY || 'php', [
    fileURLToPath(new URL('../Fixtures/Install/browser-page.php', import.meta.url)),
], { encoding: 'utf8' });
const profile = mkdtempSync(join(tmpdir(), 'ptadmin-browser-profile-'));
const browser = spawn(executable, [
    '--headless=new', '--no-first-run', '--no-default-browser-check',
    '--disable-background-networking', '--remote-debugging-pipe', `--user-data-dir=${profile}`,
], { stdio: ['ignore', 'ignore', 'pipe', 'pipe', 'pipe'] });
let sequence = 0;
let buffer = '';
let session;
let stderr = '';
const pending = new Map();
const exceptions = [];
const posts = [];
const message = 'Database error: <img src="data:," onerror="window.installErrorExecuted=1"> & <svg onload="window.installErrorExecuted=1"></svg>';
const hostileType = '<img src="data:," onerror="window.installErrorExecuted=1">';
const hostileStream = [
    { type: hostileType, message },
    { type: 'error', message },
].map(event => JSON.stringify(event) + '\n\n').join('');
let scenario = {status: 200, type: 'application/x-ndjson', body: hostileStream};
browser.stderr.on('data', chunk => { stderr += chunk; });

function send(method, params = {}, sessionId = session) {
    if (browser.exitCode !== null || browser.signalCode !== null || browser.stdio[3].destroyed || browser.stdio[3].writableEnded) {
        return Promise.reject(new Error('Browser connection is closed.'));
    }
    const id = ++sequence;
    return new Promise((resolve, reject) => {
        pending.set(id, { resolve, reject });
        browser.stdio[3].write(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }) + '\0');
    });
}

browser.stdio[3].on('error', error => {
    for (const promise of pending.values()) {
        promise.reject(error);
    }
    pending.clear();
});

browser.stdio[4].on('data', chunk => {
    buffer += chunk;
    let position;
    while ((position = buffer.indexOf('\0')) >= 0) {
        const event = JSON.parse(buffer.slice(0, position));
        buffer = buffer.slice(position + 1);
        if (event.id) {
            const promise = pending.get(event.id);
            pending.delete(event.id);
            event.error ? promise.reject(event.error) : promise.resolve(event.result);
        } else if (event.method === 'Runtime.exceptionThrown') {
            exceptions.push(event.params);
        } else if (event.method === 'Fetch.requestPaused') {
            const request = event.params.request;
            const isStream = request.url.endsWith('/install/stream');
            if (isStream) {
                posts.push(request);
            }
            send('Fetch.fulfillRequest', {
                requestId: event.params.requestId,
                responseCode: isStream ? scenario.status : 200,
                responsePhrase: 'Test response',
                responseHeaders: [{ name: 'Content-Type', value: isStream ? scenario.type : 'text/html; charset=utf-8' }],
                body: Buffer.from(isStream ? scenario.body : html).toString('base64'),
            }).catch(error => exceptions.push(error));
        }
    }
});

async function evaluate(expression) {
    const result = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
    assert(!result.exceptionDetails, JSON.stringify(result.exceptionDetails));
    return result.result.value;
}

async function waitUntil(expression) {
    for (let attempt = 0; attempt < 100; attempt++) {
        if (await evaluate(expression)) {
            return;
        }
        await new Promise(resolve => setTimeout(resolve, 30));
    }
    assert.fail(`Browser condition timed out: ${expression}\n${JSON.stringify({scenario: scenario.name, posts: posts.length, exceptions, page: await evaluate('({url: location.href, console: document.querySelector("#install-console")?.textContent, actions: document.querySelector("#install-dialog-actions")?.style.display, disabled: document.querySelector("#submit")?.disabled})')})}`);
}

const timeout = setTimeout(() => {
    console.error('Installation browser verification timed out.', stderr);
    browser.kill();
}, 55000);
browser.on('exit', () => {
    for (const promise of pending.values()) {
        promise.reject(new Error('Browser exited before completing the command.'));
    }
    pending.clear();
});
try {
    const target = await send('Target.createTarget', { url: 'about:blank' }, null);
    session = (await send('Target.attachToTarget', { targetId: target.targetId, flatten: true }, null)).sessionId;
    await send('Runtime.enable');
    await send('Page.enable');
    await send('Fetch.enable', { patterns: [{ urlPattern: '*' }] });
    const progress = JSON.stringify({type: 'process', message: '正在执行数据库迁移'}) + '\r\n\r\n';
    const success = JSON.stringify({type: 'success', message: '服务端完成', data: {admin_url: '/admin/'}});
    const errorPage = '<!doctype html>\n\n<style>\n\n.theme-dark { color: red }\n\nhtml{font-size:14px}\n\n</style><script>window.installErrorExecuted=1</script>';
    const cases = [
        {name: '安全显示服务端错误', body: hostileStream, expected: 'Database error:', rows: 3},
        {name: '网关超时', status: 504, type: 'text/html', body: errorPage, expected: '超时'},
        {name: 'PHP 上游失败', status: 502, type: 'text/html', body: errorPage, expected: 'PHP 响应'},
        {name: '错误 MIME', type: 'text/html', body: errorPage, expected: '非预期内容'},
        {name: '中途追加 HTML 错误页', body: progress + errorPage, expected: '非预期内容', stage: true},
        {name: '正常 EOF 缺少完成事件', body: progress, expected: '没有收到完成结果', stage: true},
        {name: 'HTTP 500', status: 500, type: 'text/html', body: errorPage, expected: 'HTTP 500'},
        {name: 'HTTP 419', status: 419, type: 'text/html', body: errorPage, expected: 'HTTP 419'},
        {name: '空响应', body: '', expected: '没有收到完成结果'},
        {name: '截断 JSON', body: progress + '{"type":', expected: '非预期内容', stage: true},
        {name: '流式断连', body: progress, expected: '连接中断', stage: true, simulated: 'disconnect'},
        {name: '分块中文与 CRLF', body: progress + success, expected: '安装完成', success: true, simulated: 'chunks'},
        {name: '超长非协议响应', body: 'x'.repeat(262145), expected: '非预期内容'},
        {name: '无效事件', body: 'null\n', expected: '非预期内容'},
        {name: '完成后不被尾部 HTML 改判', body: progress + success + '\n\n' + errorPage, expected: '安装完成', success: true},
        {name: '无末尾换行的成功事件', body: success, expected: '安装完成', success: true},
    ];
    for (const transport of ['fetch', 'xhr']) {
        for (const test of cases) {
            scenario = {status: 200, type: 'application/x-ndjson', ...test};
            const beforePosts = posts.length;
            const pageUrl = 'https://install.example.test/__ptadmin__/install/account?case=' + encodeURIComponent(transport + test.name);
            await send('Page.navigate', { url: pageUrl });
            await waitUntil(`location.href === ${JSON.stringify(pageUrl)} && document.readyState === 'complete' && document.querySelector('[name=app_url]')?.value === 'https://install.example.test'`);
            assert.equal(await evaluate('document.querySelector("[name=app_url]").value'), 'https://install.example.test');
            if (transport === 'xhr') {
                await evaluate('window.fetch = undefined');
            }
            if (test.simulated) {
                await evaluate(`(() => {
                    const body = ${JSON.stringify(test.body)};
                    const disconnected = ${test.simulated === 'disconnect'};
                    if (${transport === 'fetch'}) {
                        const bytes = new TextEncoder().encode(body);
                        let offset = 0;
                        window.fetch = async () => new Response(new ReadableStream({
                            pull(controller) {
                                if (offset < bytes.length) {
                                    controller.enqueue(bytes.slice(offset, offset + 7));
                                    offset += 7;
                                } else if (disconnected) {
                                    controller.error(new TypeError('network interrupted'));
                                } else {
                                    controller.close();
                                }
                            }
                        }), {headers: {'Content-Type': 'application/x-ndjson; charset=utf-8'}});
                    } else {
                        window.XMLHttpRequest = class {
                            status = 200;
                            responseURL = 'https://install.example.test/__ptadmin__/install/stream';
                            responseText = '';
                            open() {}
                            setRequestHeader() {}
                            getResponseHeader(name) { return name === 'Content-Type' ? 'application/x-ndjson' : null; }
                            abort() { this.onabort?.(); }
                            send() {
                                this.responseText = body;
                                if (disconnected) {
                                    this.onprogress();
                                    this.onerror();
                                } else {
                                    // 模拟浏览器未触发 progress，全部正文仅在 load 可用。
                                    this.onload();
                                }
                            }
                        };
                    }
                })()`);
            }
            await evaluate(`(() => {
                const values = { username: 'founder-1', password: 'abc123', password_confirmation: 'abc123', db_username: 'dbuser' };
                for (const [name, value] of Object.entries(values)) {
                    const field = document.querySelector('[name=' + name + ']');
                    field.value = value;
                    field.dispatchEvent(new Event('input'));
                }
                document.querySelector('#submit').click();
            })()`);
            await waitUntil('document.querySelector("#install-dialog-actions").style.display === "flex"');
            await evaluate('new Promise(resolve => setTimeout(resolve, 30))');
            assert.equal(posts.length, beforePosts + (test.simulated ? 0 : 1), transport + ': ' + test.name);
            const rows = await evaluate('Array.from(document.querySelectorAll(".install-console-item"), row => row.textContent)');
            assert(rows.some(row => row.includes(test.expected)), JSON.stringify({transport, test, rows}));
            assert.equal(rows.filter(row => row.startsWith('error')).length, test.success ? 0 : 1);
            assert(!rows.some(row => row.includes('SyntaxError') || row.includes('.theme-dark')));
            if (test.stage) {
                assert(rows.at(-1).includes('最后收到的阶段：正在执行数据库迁移'));
            }
            if (test.rows) {
                assert.equal(rows.length, test.rows);
                assert(rows.some(row => row.includes(hostileType) && row.includes(message)));
            }
            assert.equal(await evaluate('window.installErrorExecuted === 1'), false);
            assert.equal(await evaluate('document.querySelectorAll("#install-console img, #install-console svg, #install-console script").length'), 0);
            assert.deepEqual(exceptions, []);
            console.log('PASS:', transport, test.name);
        }
    }

} finally {
    clearTimeout(timeout);
    await send('Browser.close', {}, null).catch(() => {});
    if (browser.exitCode === null && browser.signalCode === null) {
        const stopped = once(browser, 'exit');
        browser.kill();
        await stopped;
    }
    rmSync(profile, { recursive: true, force: true });
}
