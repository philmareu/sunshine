// Tests for Sunshine's browser as a service (server.mjs) and the guard in render.mjs it leans on. Run them with
// `node --test` in this folder, after `npm ci && npx playwright install chromium`: the last one starts Chromium.
// No test reaches the web.

import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { after, before, beforeEach, test } from 'node:test';
import { browserServer } from './server.mjs';

const TOKEN = 'a-token-only-sunshine-holds-0123456789';
const PAGE = '{"status":200,"url":"https://venue.example/events","html":"<p>Fall concert</p>"}';
const VENUE = { url: 'https://venue.example/events', user_agent: 'Sunshine (reads the event pages a family watches)', seconds: 45 };

/** What the server was asked to show, and what the stand-in for render.mjs answers with. */
let shown = [];
let showing = async () => ({ shown: true, output: PAGE });

const servers = [];

/** A server on a free port, and its address. */
async function listening(options) {
    const server = browserServer({ token: TOKEN, ...options });

    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    servers.push(server);

    return `http://127.0.0.1:${server.address().port}`;
}

/** Asks a server to show a page, as Sunshine does. */
const ask = (address, body, token = TOKEN) => fetch(address, {
    method: 'POST',
    headers: { 'content-type': 'application/json', ...(token === null ? {} : { authorization: `Bearer ${token}` }) },
    body: typeof body === 'string' ? body : JSON.stringify(body),
});

let address;

before(async () => {
    address = await listening({ show: (...asked) => (shown.push(asked.slice(0, 3)), showing()) });
});

beforeEach(() => {
    shown = [];
    showing = async () => ({ shown: true, output: PAGE });
});

after(() => servers.forEach((server) => (server.closeAllConnections(), server.close())));

test('answers with the page as render.mjs printed it', async () => {
    const response = await ask(address, VENUE);

    assert.equal(response.status, 200);
    assert.equal(await response.text(), PAGE);
    assert.deepEqual(shown, [[VENUE.url, VENUE.user_agent, 45]]);
});

test('shows nothing without the token', async () => {
    for (const token of [null, '', 'a-guess', `${TOKEN}0`]) {
        const response = await ask(address, VENUE, token);

        assert.equal(response.status, 401, `with ${token}`);
    }

    assert.deepEqual(shown, []);
});

test('refuses a request Sunshine wouldn\'t make', async () => {
    const refused = [
        { ...VENUE, url: 'file:///etc/passwd' },
        { ...VENUE, url: 'chrome://version' },
        { ...VENUE, url: 'venue.example/events' },
        { ...VENUE, user_agent: 'Sunshine\r\nX-Forwarded-For: 10.0.0.5' },
        { ...VENUE, seconds: 3600 },
        { ...VENUE, seconds: '45' },
        { user_agent: VENUE.user_agent, seconds: 45 },
        'not json',
        JSON.stringify({ ...VENUE, padding: 'x'.repeat(10_000) }),
    ];

    for (const body of refused) {
        const response = await ask(address, body);

        assert.equal(response.status, 400, JSON.stringify(body).slice(0, 80));
    }

    assert.deepEqual(shown, []);
});

test('answers 502 with what went wrong when the page couldn\'t be shown', async () => {
    showing = async () => ({ shown: false, output: '{"error":"page.goto: Timeout 40000ms exceeded."}' });

    const response = await ask(address, VENUE);

    assert.equal(response.status, 502);
    assert.deepEqual(await response.json(), { error: 'page.goto: Timeout 40000ms exceeded.' });
});

test('answers 502 when the browser was stopped before it printed anything', async () => {
    showing = async () => ({ shown: false, output: '' });

    const response = await ask(address, VENUE);

    assert.equal(response.status, 502);
    assert.match((await response.json()).error, /stopped without an answer/);
});

test('shows one page at a time', async () => {
    let finish;
    showing = () => new Promise((resolve) => { finish = () => resolve({ shown: true, output: PAGE }); });

    const first = ask(address, VENUE);

    while (shown.length === 0) {
        await new Promise((resolve) => setTimeout(resolve, 10));
    }

    assert.equal((await ask(address, VENUE)).status, 503);

    finish();

    assert.equal((await first).status, 200);

    showing = async () => ({ shown: true, output: PAGE });

    assert.equal((await ask(address, VENUE)).status, 200);
});

test('says it is up without the token, and has nothing anywhere else', async () => {
    assert.equal((await fetch(`${address}/up`)).status, 200);
    assert.equal((await fetch(address)).status, 404);
    assert.equal((await ask(`${address}/show`, VENUE)).status, 404);
});

test('render.mjs shows no file from its own machine', async () => {
    const { code, output } = await new Promise((resolve) => {
        execFile(process.execPath, ['render.mjs', 'file:///etc/hostname', 'Sunshine', '10'], { cwd: import.meta.dirname }, (error, stdout) => resolve({ code: error?.code ?? 0, output: stdout }));
    });

    assert.equal(code, 1);
    assert.deepEqual(JSON.parse(output), { error: 'file:///etc/hostname isn\'t an http or https address.' });
});

test('shows a page in Chromium, which a private address turns away', { timeout: 60_000 }, async () => {
    // The real render.mjs, so Chromium starts. Its proxy answers 403 for a private address without connecting to
    // it, so the page is "shown" and nothing leaves this machine.
    const response = await ask(await listening({}), { ...VENUE, url: 'http://10.0.0.1/', seconds: 30 });

    assert.equal(response.status, 200);
    assert.partialDeepStrictEqual(await response.json(), { status: 403, url: 'http://10.0.0.1/' });
});
