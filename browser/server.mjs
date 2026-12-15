// Sunshine's browser as a service, for a Sunshine whose own server has no room for Chromium: app/Ai/PageBrowser.php
// asks it for a page when BROWSER_URL is set, where it would otherwise run render.mjs itself. It runs at Fly.io
// (Dockerfile, fly.toml), stopped until Sunshine asks.
//
//     POST /   Authorization: Bearer <BROWSER_TOKEN>
//     {"url": "https://venue.example/events", "user_agent": "Sunshine (...)", "seconds": 45}
//
// It answers with what render.mjs prints: {"status": 200, "url": "...", "html": "..."}, or {"error": "..."} with 502
// when the page couldn't be shown. Each page is shown by render.mjs in a process of its own, so what guards a page
// shown on Sunshine's own server guards it here: public addresses only, and only the page asked for.
//
// Anyone can reach this address, so nothing is shown without the token, which only Sunshine holds. One page is shown
// at a time, as Sunshine asks for them, since Chromium takes most of a small machine.

import { execFile } from 'node:child_process';
import { createHash, timingSafeEqual } from 'node:crypto';
import { createServer } from 'node:http';

const MAX_SECONDS = 60;
const MAX_REQUEST = 8 * 1024;
// What render.mjs prints is a page's HTML as JSON: 10 MB of it at most, which can be a few times that in bytes.
const MAX_OUTPUT = 64 * 1024 * 1024;

const digest = (text) => createHash('sha256').update(text).digest();

/** What's wrong with what was asked for, if anything. */
function problemWith(asked) {
    if (typeof asked?.url !== 'string' || asked.url.length > 2000 || !URL.canParse(asked.url) || !['http:', 'https:'].includes(new URL(asked.url).protocol)) {
        return 'url has to be an http or https address.';
    }

    // It is sent to the page's site as part of the User-Agent header.
    if (typeof asked.user_agent !== 'string' || !/^[\x20-\x7e]{1,200}$/.test(asked.user_agent)) {
        return 'user_agent has to be 1 to 200 plain characters.';
    }

    if (!Number.isInteger(asked.seconds) || asked.seconds < 5 || asked.seconds > MAX_SECONDS) {
        return `seconds has to be a whole number from 5 to ${MAX_SECONDS}.`;
    }

    return null;
}

/** The request's body as text, refusing one longer than a request to show a page could be. */
async function bodyOf(request) {
    let text = '';

    request.setEncoding('utf8');

    for await (const chunk of request) {
        text += chunk;

        if (text.length > MAX_REQUEST) {
            throw new Error('too long');
        }
    }

    return text;
}

/**
 * Shows a page with render.mjs and gives what it printed, with whether it showed the page. The process is stopped when
 * it takes longer than render.mjs gives itself, or when whoever asked has gone.
 */
function show(url, userAgent, seconds, signal) {
    return new Promise((resolve) => {
        execFile(
            process.execPath,
            ['render.mjs', url, userAgent, String(seconds)],
            { cwd: import.meta.dirname, timeout: (seconds + 10) * 1000, maxBuffer: MAX_OUTPUT, signal },
            (error, output) => resolve({ shown: !error, output }),
        );
    });
}

/** The server, which shows pages with `show` for whoever sends `token`. */
export function browserServer({ token, show: showPage = show }) {
    const expected = digest(token);
    let busy = false;

    return createServer(async (request, response) => {
        const answer = (status, body) => response
            .writeHead(status, { 'content-type': 'application/json' })
            .end(typeof body === 'string' ? body : JSON.stringify(body));

        if (request.method === 'GET' && request.url === '/up') {
            return answer(200, { up: true });
        }

        if (request.method !== 'POST' || request.url !== '/') {
            return answer(404, { error: 'There is nothing here.' });
        }

        const sent = /^Bearer (.+)$/.exec(request.headers.authorization ?? '')?.[1] ?? '';

        if (!timingSafeEqual(digest(sent), expected)) {
            return answer(401, { error: 'The token is missing or wrong.' });
        }

        let asked;

        try {
            asked = JSON.parse(await bodyOf(request));
        } catch {
            return answer(400, { error: 'The request has to be JSON, and a short one.' });
        }

        const problem = problemWith(asked);

        if (problem) {
            return answer(400, { error: problem });
        }

        if (busy) {
            return answer(503, { error: 'Sunshine\'s browser is busy with another page.' });
        }

        busy = true;

        const started = Date.now();
        const gone = new AbortController();

        response.on('close', () => gone.abort());

        try {
            const { shown, output } = await showPage(asked.url, asked.user_agent, asked.seconds, gone.signal);

            console.log(JSON.stringify({ host: new URL(asked.url).host, shown, bytes: output.length, ms: Date.now() - started }));

            if (!response.destroyed) {
                answer(shown ? 200 : 502, output || { error: 'Sunshine\'s browser stopped without an answer.' });
            }
        } finally {
            busy = false;
        }
    });
}

if (import.meta.main) {
    const token = process.env.BROWSER_TOKEN ?? '';

    // Without a token anyone could have pages shown, so there is no starting without one, or with a guessable one.
    if (token.length < 32) {
        console.error('BROWSER_TOKEN has to be set, to 32 characters or more.');
        process.exit(1);
    }

    const port = Number(process.env.PORT ?? 8080);

    browserServer({ token }).listen(port, () => console.log(`Sunshine's browser is listening on port ${port}.`));

    for (const signal of ['SIGINT', 'SIGTERM']) {
        process.on(signal, () => process.exit(0));
    }
}
