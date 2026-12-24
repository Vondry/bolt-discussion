import { readFile } from 'node:fs/promises';
import { JSDOM } from 'jsdom';

import { DiscussionWidget } from '../../assets/discussion-widget.mjs';

/** A comment as the API returns it. */
export const comment = (id, extra = {}) => ({
    id,
    parentId: null,
    author: `Author ${id}`,
    authenticated: false,
    body: `Comment ${id}`,
    status: 'published',
    createdAt: '2026-06-23T10:00:00+00:00',
    reactions: [],
    ...extra,
});

/** Lets pending promises finish; the mocked timers do not touch setImmediate. */
export const settle = async () => {
    for (let i = 0; i < 5; i += 1) await new Promise((resolve) => { setImmediate(resolve); });
};

/**
 * Starts a widget in a new document.
 *
 * @param {object} options
 * @param {object} [options.page] the first page, as the server prints it
 * @param {Record<string, string>} [options.data] data-* attributes of the mount
 * @param {string} [options.html] the whole mount, instead of `page` and `data`
 * @param {(request: {method: string, url: URL, body: any, headers: Headers}) => any} [options.server]
 *        answers a request with a body, or with {status, body}; an exception is a network error
 */
export function start(t, { page = {}, data = {}, html = null, server = () => ({}) } = {}) {
    const attributes = {
        reference: 'demo',
        'list-url': '/discussion/api/demo',
        'reaction-url-template': '/discussion/api/comment/__ID__/reaction',
        'delete-url-template': '/discussion/api/comment/__ID__',
        'csrf-token': 'token',
        'csrf-token-url': '/discussion/api/csrf/token',
        'poll-interval': '0',
        'reactions-enabled': '1',
        reactions: '["👍","🎉"]',
        'replies-enabled': '1',
        'require-name': '1',
        'max-length': '2000',
        'can-moderate': '0',
        locale: 'en',
        i18n: '{}',
        ...data,
    };
    const initial = { comments: [], lastId: 0, cursor: '100.0', hasMore: false, nextBefore: null, ...page };
    initial.lastId = Math.max(initial.lastId, 0, ...initial.comments.map((c) => c.id));

    const dom = new JSDOM('<!doctype html><body></body>', { url: 'http://localhost/page' });
    const { window } = dom;
    const { document } = window;
    if (html) {
        document.body.innerHTML = html;
    } else {
        const mount = document.createElement('div');
        mount.className = 'bolt-discussion';
        Object.entries(attributes).forEach(([name, value]) => mount.setAttribute(`data-${name}`, value));
        const script = document.createElement('script');
        script.type = 'application/json';
        script.setAttribute('data-bd-initial', '');
        script.textContent = JSON.stringify(initial);
        mount.append(script);
        document.body.append(mount);
    }

    let hidden = false;
    Object.defineProperty(document, 'hidden', { get: () => hidden });
    window.confirm = () => true;

    const requests = [];
    const fetch = async (url, init = {}) => {
        const request = {
            method: init.method || 'GET',
            url: new URL(url, 'http://localhost'),
            body: init.body ? JSON.parse(init.body) : null,
            headers: new Headers(init.headers),
        };
        requests.push(request);
        const answer = await server(request);
        const { status, body } = typeof answer?.status === 'number' ? answer : { status: 200, body: answer };
        return { ok: status < 400, status, json: async () => body };
    };

    const previous = { window: globalThis.window, document: globalThis.document, fetch: globalThis.fetch };
    Object.assign(globalThis, { window, document, fetch });
    t.after(() => {
        Object.assign(globalThis, previous);
        window.close();
    });

    const root = document.querySelector('.bolt-discussion');
    const widget = new DiscussionWidget(root);

    return {
        widget,
        root,
        document,
        window,
        requests,
        polls: () => requests.filter((r) => r.method === 'GET' && (r.url.searchParams.has('changes') || r.url.searchParams.has('since'))),
        find: (selector) => root.querySelector(selector),
        all: (selector) => [...root.querySelectorAll(selector)],
        /** The ids of the comments on the page, in their order. */
        shown: () => [...root.querySelectorAll('article')].map((article) => Number(article.dataset.id)),
        article: (id) => root.querySelector(`article[data-id="${id}"]`),
        setHidden(value) {
            hidden = value;
            document.dispatchEvent(new window.Event('visibilitychange'));
        },
        async write(form, { name = 'Me', body = 'Mine' } = {}) {
            const nameInput = form.querySelector('.bolt-discussion__input');
            if (nameInput) nameInput.value = name;
            form.querySelector('.bolt-discussion__textarea').value = body;
            form.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
            await settle();
        },
        press(key, target = document) {
            target.dispatchEvent(new window.KeyboardEvent('keydown', { key, bubbles: true }));
        },
    };
}

export const serverMarkup = () => readFile(new URL('./fixtures/server-markup.html', import.meta.url), 'utf8');
