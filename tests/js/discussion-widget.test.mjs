import assert from 'node:assert/strict';
import test from 'node:test';

import { comment, serverMarkup, settle, start } from './widget-harness.mjs';

const POLLING = { 'poll-interval': '10000' };
const NOW = Date.parse('2026-06-23T12:00:00Z');

const mockTimers = (t) => t.mock.timers.enable({ apis: ['setTimeout', 'setInterval', 'Date'], now: NOW });

/** Moves the clock in small steps, so timers that are set after an answer run as well. */
const advance = async (t, ms, step = 1000) => {
    for (let passed = 0; passed < ms; passed += step) {
        t.mock.timers.tick(step);
        await settle();
    }
};

/** What a poll returns when nothing has changed. */
const quiet = (cursor = '101.0') => ({ comments: [], lastId: 0, cursor, removedCommentIds: [], reactionUpdates: [] });

/* ---------- drafts and focus ---------- */

test('a poll with a new comment keeps the reply that is being written', async (t) => {
    mockTimers(t);
    const w = start(t, {
        page: { comments: [comment(1)] },
        data: POLLING,
        server: () => ({ ...quiet(), comments: [comment(2)], lastId: 2 }),
    });
    w.article(1).querySelector('.bolt-discussion__action').click();
    const textarea = w.article(1).querySelector('textarea');
    textarea.value = 'A long reply';
    textarea.focus();
    textarea.setSelectionRange(2, 6);

    await advance(t, 10000);

    assert.deepEqual(w.shown(), [2, 1]);
    const after = w.article(1).querySelector('textarea');
    assert.equal(after?.value, 'A long reply');
    assert.equal(w.document.activeElement, after);
    assert.deepEqual([after.selectionStart, after.selectionEnd], [2, 6]);
});

test('a reaction keeps an open reply form and the keyboard focus', async (t) => {
    const w = start(t, {
        page: { comments: [comment(1, { reactions: [{ emoji: '👍', count: 1, mine: false }] })] },
        server: () => ({ commentId: 1, emoji: '👍', count: 2, mine: true }),
    });
    w.article(1).querySelector('.bolt-discussion__action').click();
    w.article(1).querySelector('textarea').value = 'Draft';
    const chip = w.article(1).querySelector('.bolt-discussion__reaction');
    chip.focus();
    chip.click();
    await settle();

    assert.equal(w.article(1).querySelector('textarea')?.value, 'Draft');
    const after = w.article(1).querySelector('.bolt-discussion__reaction');
    assert.equal(after.getAttribute('aria-pressed'), 'true');
    assert.equal(w.document.activeElement, after);
});

test('a poll does not close an open reaction picker', async (t) => {
    mockTimers(t);
    const w = start(t, {
        page: { comments: [comment(1)] },
        data: POLLING,
        server: () => ({ ...quiet(), comments: [comment(2)], lastId: 2 }),
    });
    w.article(1).querySelector('.bolt-discussion__react-add-btn').click();
    await advance(t, 10000);

    assert.deepEqual(w.shown(), [2, 1]);
    assert.ok(w.article(1).querySelector('.bolt-discussion__picker:not([hidden])'));
});

/* ---------- polling ---------- */

test('comments written just before your own appear with the next poll', async (t) => {
    mockTimers(t);
    // Someone else writes 2 before we send 3.
    const stored = [comment(1), comment(2)];
    const w = start(t, {
        page: { comments: [comment(1)] },
        data: POLLING,
        server: ({ method, url }) => {
            if (method === 'POST') {
                stored.push(comment(3));
                return { status: 201, body: { status: 'published', comment: comment(3) } };
            }
            // The real server finds changes by time; before 2.2 it was by id.
            const since = url.searchParams.has('changes') ? 1 : Number(url.searchParams.get('since'));
            return { ...quiet(), comments: stored.filter((c) => c.id > since), lastId: 3 };
        },
    });
    await w.write(w.find('form'));
    await advance(t, 10000);

    assert.deepEqual(w.shown(), [3, 2, 1]);
});

test('each poll continues where the last answer ended', async (t) => {
    mockTimers(t);
    let n = 0;
    const w = start(t, { page: { comments: [comment(1)], cursor: '100.0' }, data: POLLING, server: () => quiet(`20${n += 1}.7`) });
    await advance(t, 30000);

    assert.deepEqual(w.polls().map((r) => r.url.searchParams.get('changes')), ['100.0', '201.7', '202.7']);
});

test('a comment that waits for approval stays visible to its author and changes when approved', async (t) => {
    mockTimers(t);
    let approved = false;
    const w = start(t, {
        page: { comments: [comment(1)] },
        data: POLLING,
        server: ({ method, url }) => {
            if (method === 'POST') return { status: 201, body: { status: 'pending', comment: comment(2, { status: 'pending' }) } };
            const asked = (url.searchParams.get('sync_ids') || '').split(',').map(Number);
            return {
                ...quiet(),
                comments: approved ? [comment(2)] : [],
                // The server never shows a pending comment to a visitor.
                removedCommentIds: approved ? [] : asked.filter((id) => id === 2),
            };
        },
    });
    await w.write(w.find('form'));
    await advance(t, 20000);
    assert.deepEqual(w.shown(), [2, 1]);
    assert.ok(w.article(2).querySelector('.bolt-discussion__badge--pending'));

    approved = true;
    await advance(t, 10000);
    assert.deepEqual(w.shown(), [2, 1]);
    assert.equal(w.article(2).querySelector('.bolt-discussion__badge--pending'), null);
});

test('no polls in a hidden tab, and one as soon as it is visible again', async (t) => {
    mockTimers(t);
    const w = start(t, { data: POLLING, server: () => quiet() });
    w.setHidden(true);
    await advance(t, 60000);
    assert.equal(w.polls().length, 0);

    w.setHidden(false);
    await settle();
    assert.equal(w.polls().length, 1);
    await advance(t, 10000);
    assert.equal(w.polls().length, 2);
});

test('polls get rarer while the server fails and normal again after an answer', async (t) => {
    mockTimers(t);
    let failing = true;
    const times = [];
    start(t, {
        data: POLLING,
        server: () => {
            times.push((Date.now() - NOW) / 1000);
            return failing ? { status: 500, body: {} } : quiet();
        },
    });
    await advance(t, 150000);
    assert.deepEqual(times, [10, 30, 70, 150]);

    failing = false;
    await advance(t, 180000);
    assert.deepEqual(times.slice(4), [310, 320, 330]);
});

test('a slow answer is waited for', async (t) => {
    mockTimers(t);
    let release;
    const w = start(t, { data: POLLING, server: () => new Promise((resolve) => { release = () => resolve(quiet()); }) });
    await advance(t, 60000);
    assert.equal(w.polls().length, 1);

    release();
    await settle();
    await advance(t, 10000);
    assert.equal(w.polls().length, 2);
});

/* ---------- requests ---------- */

test('an anonymous visitor gets a CSRF token when it is needed', async (t) => {
    const w = start(t, {
        data: { 'csrf-token': '' },
        server: ({ method, url }) => (method === 'GET' && url.pathname.endsWith('/csrf/token')
            ? { token: 'fresh' }
            : { status: 201, body: { status: 'published', comment: comment(1) } }),
    });
    assert.equal(w.requests.length, 0);
    await w.write(w.find('form'));

    assert.deepEqual(w.requests.map((r) => `${r.method} ${r.url.pathname}`), ['GET /discussion/api/csrf/token', 'POST /discussion/api/demo']);
    assert.equal(w.requests[1].body._token, 'fresh');
    assert.deepEqual(w.shown(), [1]);
});

test('the signature in the list URL is sent with every request to the list', async (t) => {
    mockTimers(t);
    const w = start(t, {
        page: { comments: [comment(5)], hasMore: true, nextBefore: 5 },
        data: { ...POLLING, 'list-url': '/discussion/api/demo?sig=abc' },
        server: ({ method }) => (method === 'POST' ? { status: 201, body: { status: 'published', comment: comment(6) } } : quiet()),
    });
    w.find('.bolt-discussion__more').click();
    await settle();
    await w.write(w.find('form'));
    await advance(t, 10000);

    assert.equal(w.requests.length, 3);
    w.requests.forEach((r) => {
        assert.equal(r.url.pathname, '/discussion/api/demo');
        assert.equal(r.url.searchParams.get('sig'), 'abc');
    });
    assert.equal(w.requests[0].url.searchParams.get('before'), '5');
});

test('reactions carry the signature of the discussion', async (t) => {
    const react = async (template) => {
        const w = start(t, {
            page: { comments: [comment(7, { reactions: [{ emoji: '👍', count: 1, mine: false }] })] },
            data: { 'list-url': '/discussion/api/demo?sig=abc', 'reaction-url-template': template },
            server: () => ({ commentId: 7, emoji: '👍', count: 2, mine: true }),
        });
        w.article(7).querySelector('.bolt-discussion__reaction').click();
        await settle();
        const { url } = w.requests.at(-1);
        return url.pathname + url.search;
    };

    // A page from a cache, printed before the reaction URL had one.
    assert.equal(await react('/discussion/api/comment/__ID__/reaction'), '/discussion/api/comment/7/reaction?sig=abc');
    assert.equal(await react('/discussion/api/comment/__ID__/reaction?sig=def'), '/discussion/api/comment/7/reaction?sig=def');
});

test('a logged-in visitor is not asked for a name', async (t) => {
    const reply = (data) => {
        const w = start(t, { page: { comments: [comment(1)] }, data });
        w.article(1).querySelector('.bolt-discussion__action').click();
        return w.article(1).querySelector('form');
    };

    assert.notEqual(reply({}).querySelector('.bolt-discussion__input'), null);
    assert.equal(reply({ 'logged-in': '1' }).querySelector('.bolt-discussion__input'), null);
    assert.equal(reply({ 'can-moderate': '1' }).querySelector('.bolt-discussion__input'), null);
});

test('no visitor id is created in the browser, and an old one is removed', async (t) => {
    const w = start(t, { server: () => ({ status: 201, body: { status: 'published', comment: comment(1) } }) });
    assert.equal(w.window.localStorage.getItem('bolt-discussion:vid'), null);
    w.window.localStorage.setItem('bolt-discussion:vid', 'a'.repeat(32));
    new w.widget.constructor(w.root);
    assert.equal(w.window.localStorage.getItem('bolt-discussion:vid'), null);

    await w.write(w.find('form'));
    assert.equal(w.requests.at(-1).headers.get('X-BD-Visitor'), null);
});

test('requests name the language of the page', async (t) => {
    const w = start(t, { data: { locale: 'pt_BR' }, server: () => ({ status: 422, body: { error: 'Erro' } }) });
    await w.write(w.find('form'));

    assert.equal(w.requests[0].headers.get('X-BD-Locale'), 'pt_BR');
    assert.equal(w.find('.bolt-discussion__error').textContent, 'Erro');
});

/* ---------- replies ---------- */

test('more replies are loaded on request and new ones stay behind the gap', async (t) => {
    mockTimers(t);
    const reply = (id) => comment(id, { parentId: 1 });
    let polled = false;
    const w = start(t, {
        page: { comments: [comment(1, { replyCount: 5, moreRepliesAfter: 3 }), reply(2), reply(3)] },
        data: POLLING,
        server: ({ url }) => {
            if (url.searchParams.has('replies_of')) {
                assert.deepEqual([url.searchParams.get('replies_of'), url.searchParams.get('after')], ['1', '3']);
                return { comments: [reply(4), reply(5), reply(6)], moreRepliesAfter: null };
            }
            polled = true;
            return { ...quiet(), comments: [reply(9)] };
        },
    });
    const toggle = () => w.article(1).querySelector('.bolt-discussion__replies-toggle');
    assert.equal(toggle().textContent, '5 replies');
    toggle().click();

    await advance(t, 10000);
    assert.ok(polled);
    const more = () => w.article(1).querySelector('.bolt-discussion__more-replies');
    assert.deepEqual(w.shown(), [1, 2, 3, 9]);
    assert.equal(more().previousElementSibling.dataset.id, '3', 'The button is where the replies are missing.');

    more().click();
    await settle();
    assert.deepEqual(w.shown(), [1, 2, 3, 4, 5, 6, 9]);
    assert.equal(more(), null);
});

test('a closed discussion has no forms', (t) => {
    const w = start(t, { page: { comments: [comment(1)] }, data: { closed: '1' } });

    assert.deepEqual(w.shown(), [1]);
    assert.equal(w.find('form'), null);
    assert.equal(w.find('.bolt-discussion__action'), null);
});

/* ---------- server and browser agree ---------- */

test('taking over the page of the server changes nothing but the time', async (t) => {
    mockTimers(t);
    const w = start(t, { html: await serverMarkup() });
    const text = (node) => node?.textContent.replace(/\s+/g, ' ').trim();
    const look = () => w.all('article').map((article) => ({
        id: article.dataset.id,
        avatar: text(article.querySelector('.bolt-discussion__avatar')),
        hue: article.querySelector('.bolt-discussion__avatar').style.getPropertyValue('--bd-avatar-hue').trim(),
        time: text(article.querySelector('.bolt-discussion__time')),
        title: article.querySelector('.bolt-discussion__time').title,
        reactions: [...article.querySelectorAll('.bolt-discussion__reaction')].map((chip) => chip.textContent.replace(/\s+/g, '')),
        replies: text(article.querySelector('.bolt-discussion__replies-label')),
    }));
    const server = look();
    w.widget.render();

    assert.deepEqual(look(), server);
    assert.equal(server.length, 2);
    assert.equal(server[0].time, new Intl.RelativeTimeFormat('cs', { numeric: 'auto' }).format(-2, 'hour'));
    assert.equal(server[0].avatar, '🦊F');
});

test('relative times are kept up to date', async (t) => {
    mockTimers(t);
    const w = start(t, { page: { comments: [comment(1, { createdAt: '2026-06-23T11:58:00+00:00' })] } });
    const time = () => w.find('time').textContent;
    assert.equal(time(), '2 minutes ago');
    await advance(t, 60000);
    assert.equal(time(), '3 minutes ago');
});

test('locales of Bolt with an underscore work', async (t) => {
    mockTimers(t);
    const w = start(t, {
        page: { comments: [comment(1), comment(2, { parentId: 1 })] },
        data: { locale: 'pt_BR', i18n: JSON.stringify({ replyCount: { one: '%count% resposta', other: '%count% respostas' } }) },
    });

    assert.equal(w.find('time').textContent, 'há 2 horas');
    assert.equal(w.find('.bolt-discussion__replies-label').textContent, '1 resposta');
});

/* ---------- accessibility ---------- */

for (const markup of ['server', 'script']) {
    test(`fields have names and messages are announced (markup of the ${markup})`, async (t) => {
        const w = start(t, markup === 'server' ? { html: await serverMarkup() } : { page: { comments: [comment(1)] } });
        w.find('.bolt-discussion__action').click();

        assert.equal(w.all('form').length, 2);
        w.all('.bolt-discussion__input, .bolt-discussion__textarea').forEach((field) => {
            assert.ok(field.getAttribute('aria-label'), field.outerHTML);
        });
        w.all('.bolt-discussion__error').forEach((error) => assert.equal(error.getAttribute('role'), 'alert'));
        assert.ok(w.find('[role="status"]'), 'A region for other messages exists before the first message.');
    });

    test(`the reaction picker can be used with the keyboard (markup of the ${markup})`, async (t) => {
        const w = start(t, markup === 'server' ? { html: await serverMarkup() } : { page: { comments: [comment(1)] } });
        const button = w.find('.bolt-discussion__react-add-btn');
        assert.equal(button.getAttribute('aria-haspopup'), 'true');
        assert.equal(button.getAttribute('aria-expanded'), 'false');

        button.focus();
        button.click();
        assert.equal(button.getAttribute('aria-expanded'), 'true');
        assert.equal(w.all('.bolt-discussion__picker:not([hidden]) button').length, 2);

        w.all('.bolt-discussion__picker:not([hidden]) button')[1].focus();
        w.press('Escape');
        assert.equal(w.find('.bolt-discussion__picker:not([hidden])'), null);
        assert.equal(button.getAttribute('aria-expanded'), 'false');
        assert.equal(w.document.activeElement, button);
    });
}

test('new comments and the moderation notice are announced', async (t) => {
    mockTimers(t);
    const w = start(t, {
        data: { ...POLLING, i18n: JSON.stringify({ newComments: 'New comments: %count%' }) },
        server: ({ method }) => (method === 'POST'
            ? { status: 201, body: { status: 'pending', comment: comment(3, { status: 'pending' }) } }
            : { ...quiet(), comments: [comment(1), comment(2)] }),
    });
    const announced = () => w.all('[role="status"]').map((region) => region.textContent).join('|');
    await advance(t, 10000);
    assert.match(announced(), /New comments: 2/);
    await advance(t, 10000);
    assert.doesNotMatch(announced(), /New comments: [^2]/, 'The same comments are not new again.');

    await w.write(w.find('form'));
    assert.match(announced(), /awaiting moderation/);
});
