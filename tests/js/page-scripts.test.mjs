// The shared script of the Analytics page (templates/skeleton/_style.html.twig), run in Node, and
// rules every card has to follow. No dependencies: node --test tests/js/*.test.mjs
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

const root = new URL('../../templates/', import.meta.url).pathname;
const templates = readdirSync(root, { recursive: true }).filter((name) => name.endsWith('.twig'))
    .map((name) => ({ name, source: readFileSync(join(root, name), 'utf8') }));
const template = (name) => templates.find((one) => one.name === name).source;

/** The window with the shared functions; `api` is what the page puts on #ra-api. */
function shared(api = {}, extra = {}) {
    const window = {};
    const code = template('skeleton/_style.html.twig').match(/<script\b[^>]*>([\s\S]*?)<\/script>/)[1];
    const document = { getElementById: (id) => (id === 'ra-api' ? { dataset: { base: '', expired: '', since: '%date%', ...api } } : null), querySelector: () => null, ...extra };
    runInContext(code, createContext({ window, document, Promise, Error, Date }));
    return window;
}

const answer = (body, { ok = true, redirected = false, type = 'application/json' } = {}) => ({
    ok, redirected, headers: { get: () => type },
    json: async () => JSON.parse(body),
});

test('an answer is given to the card, and an error with its own message', async () => {
    const { raJson } = shared();
    assert.deepEqual(await raJson(answer('{"rows":[]}')), { rows: [] });
    await assert.rejects(raJson(answer('{"message":"Wrong dates."}', { ok: false })), { message: 'Wrong dates.' });
});

test('an expired session does not show an error of the JSON parser', async () => {
    const { raJson } = shared({ expired: 'Your session has expired. Reload the page.' });
    const login = answer('<!DOCTYPE html>', { redirected: true, type: 'text/html; charset=UTF-8' });
    await assert.rejects(raJson(login), { message: 'Your session has expired. Reload the page.' });

    // A fatal error of PHP: no JSON either. The card shows its own text.
    await assert.rejects(raJson(answer('<b>Fatal error</b>', { ok: false, type: 'text/html' })), { message: '' });
    await assert.rejects(raJson(answer('not json')), { message: '' });
});

test('every card reads answers with the shared function', () => {
    for (const { name, source } of templates) {
        const own = name === 'skeleton/_style.html.twig' ? 1 : 0;
        assert.equal((source.match(/response\.json\(\)/g) ?? []).length, own, name);
    }
});

test('links to pages work in a directory, and only to pages of the site', () => {
    const { raSiteUrl } = shared({ base: '/web' });
    assert.equal(raSiteUrl('/page/about'), '/web/page/about');
    assert.equal(raSiteUrl('/'), '/web/');
    for (const other of ['//evil.example', '/\\evil.example', 'javascript:alert(1)', '(other)', '']) {
        assert.equal(raSiteUrl(other), '', other);
    }
    assert.equal(shared().raSiteUrl('/page/about'), '/page/about');

    for (const { name, source } of templates) {
        for (const [assignment] of source.matchAll(/link\.href = [^;]+;/g)) {
            assert.match(assignment, /link\.href = url;/, name);
        }
    }
});

test('a card says from which day on it has details', () => {
    const notes = [];
    const card = {
        note: null,
        querySelector(selector) { return selector === '[data-ra-details-since]' ? this.note : { prepend: (node) => { this.note = node; notes.push(node); node.remove = () => { this.note = null; }; } }; },
    };
    const { raSince } = shared({ since: 'Details since %date%.' }, { createElement: () => ({ setAttribute() {} }) });

    raSince(card, { detailsFrom: null });
    assert.equal(card.note, null);
    raSince(card, { detailsFrom: '2024-10-01' });
    raSince(card, { detailsFrom: '2024-10-01' });
    assert.equal(notes.length, 1, 'one note, however often the card loads');
    assert.match(card.note.textContent, /^Details since .*2024.*\.$/);
    raSince(card, { detailsFrom: null });
    assert.equal(card.note, null);

    // The delete dialog has attributes of its own with a similar name.
    assert.doesNotMatch(template('page/_erase.html.twig'), /data-ra-details-since/);
    for (const name of ['_breakdown', '_pages', '_sources', '_gaps', '_hours', '_bots']) {
        assert.match(template(`page/${name}.html.twig`), /raSince\(/, name);
    }
});

test('the bars of the trend can be used with the keyboard', () => {
    const trend = template('page/_trend.html.twig');
    const drill = trend.slice(trend.indexOf('is-drill'));
    for (const attribute of ['tabindex', 'role', 'aria-label']) {
        assert.match(drill, new RegExp(`'${attribute}'`), attribute);
    }
    assert.match(trend, /'keydown'/);
    assert.match(trend, /'focus'/);
});

test('the lists of the sources card are buttons, not half-finished tabs', () => {
    const sources = template('page/_sources.html.twig');
    assert.doesNotMatch(sources, /role="tab/);
    assert.match(sources, /aria-pressed/);
});
