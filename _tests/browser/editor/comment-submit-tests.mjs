import assert from 'node:assert/strict';
import {pathToFileURL} from 'node:url';
import {chromium, firefox, webkit} from 'playwright';
import {createFixtureServer} from './server.mjs';

const draftKey = 'register_comment_draft:/all/auth-example';
const fixtureUrl = (origin, prefix = '') => origin + '/public-auth.html?' + new URLSearchParams({providers: 'all', prefix});

async function withPage(browser, run) {
    const page = await browser.newPage({reducedMotion: 'reduce'});
    page.setDefaultTimeout(10000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    try {
        // These navigation fixtures return instantaneous mocked documents.
        await page.route('**/site.css', async route => {
            const response = await route.fetch();
            await route.fulfill({response, body: (await response.text()) + '\n@view-transition { navigation: none; }'});
        });
        await run(page);
        assert.deepEqual(errors, []);
    } finally { await page.close(); }
}

const richFixtureHtml = html => html
    .replace('id="content" data-register-page', 'id="register-page" data-register-page')
    .replace('<script src="/_assets/register/public-auth.js"',
        '<script src="/comment-flow.js" defer></script><script src="/comment-editor.js" defer></script><script src="/_assets/register/public-auth.js"')
    .replace('<label>Draft', '<div class="comment-actions"><button type="button" class="comment-reply" data-reply-comment="12" data-reply-number="7" data-reply-name="Recipient">Reply</button></div><label>Draft');

async function openRichFixture(page, origin) {
    const url = fixtureUrl(origin);
    await page.route('**/public-auth.html?*', async route => {
        const response = await route.fetch();
        await route.fulfill({response, body: richFixtureHtml(await response.text())});
    });
    await page.goto(url);
    return richFixtureHtml(await (await page.request.get(url)).text());
}

async function routeArticle(page, path, fragment) {
    const assets = await page.locator('link[rel~="stylesheet"][href], script[src]')
        .evaluateAll(nodes => nodes.map(node => node.href || node.src));
    await page.route(url => url.pathname === path, route => route.fulfill({
        contentType: 'application/vnd.register.page+json',
        json: {version: 1, title: 'Article', lang: 'ru', bodyClass: '', head: '', assets, fragment},
    }));
}

async function compactReplyRegressions(browser, origin) {
    await withPage(browser, async page => {
        const html = await (await page.request.get(fixtureUrl(origin) + '&user=Reader')).text();
        const comment = (id, number, name, extra = '') => `
            <article id="${number}" class="comment-item has-userpic depth-0" data-comment-id="${id}">
                <div class="comment-body"><p>Parent comment</p></div>
                <div class="comment-actions">
                    <form class="comment-reply-form" method="post">
                        <button class="comment-reply" type="submit" data-reply-comment="${id}"
                            data-reply-number="${number}" data-reply-name="${name}">Reply</button>
                    </form>${extra}
                </div>
            </article>`;
        // The editor may initialise after the draft has already been restored.
        const body = html.replace('</head>', '<link rel="stylesheet" href="/comment-editor.css">'
            + '<script src="/comment-flow.js" defer></script><script src="/comment-editor.js" defer></script></head>')
            .replace('<label>Draft', '<div class="comment-thread">' + comment(12, 7, 'Recipient')
                + comment(13, 8, 'Long'.repeat(12), '<a class="comment-source" href="#8">Source</a>') + '</div><label>Draft');
        await page.route(url => url.pathname === '/all/auth-example', route => route.fulfill({contentType: 'text/html', body}));
        await page.goto(origin + '/all/auth-example');
        const first = page.locator('[data-reply-comment="12"]');
        const second = page.locator('[data-reply-comment="13"]');
        const editor = page.locator('#comment-text-editor');
        const send = page.locator('.comment-submit');
        const help = page.locator('.comment-formatting-toggle');
        const ordinary = async () => {
            assert.equal(await page.locator('#comment-form-title').isVisible(), true);
            assert.equal(await page.locator('#comment-text-label').evaluate(label => label.offsetWidth > 1), true);
            assert.equal(await page.locator('.comment-formatting summary').isVisible(), true);
            assert.equal(await help.isVisible(), false);
            assert.equal(await send.inputValue(), 'Отправить комментарий');
            assert.equal(await editor.getAttribute('data-placeholder'), 'Напишите комментарий…');
            assert.equal(await page.locator('.comment-parent-id').inputValue(), '');
        };
        await ordinary();
        await first.click();
        assert.equal(await page.locator('[data-comment-id="12"] > #add-comment[data-replying]').count(), 1);
        assert.equal(await first.isVisible(), false);
        assert.equal(await second.isVisible(), true);
        assert.equal(await page.locator('#comment-form-title').isVisible(), false);
        assert.equal(await page.locator('#comment-text-label').evaluate(label => label.offsetWidth), 1);
        assert.equal(await page.locator('.comment-reply-target').getAttribute('href'), '#comment-12');
        assert.equal(await page.locator('.comment-reply-target').textContent(), 'Recipient');
        assert.equal(await page.locator('.comment-reply-cancel').textContent(), 'Отменить ответ');
        assert.equal(await editor.evaluate(el => document.activeElement === el), true);
        assert.equal(await editor.getAttribute('aria-labelledby'), 'comment-reply-title');
        assert.equal(await editor.getAttribute('data-placeholder'), 'Напишите ответ…');
        assert.equal(await send.inputValue(), 'Ответить');
        // The parent's margin transition moves both controls together, even with reduced motion.
        // Read both positions in one frame so the transition cannot run between measurements.
        const [context, identity] = await page.locator('#add-comment[data-replying]').evaluate(block =>
            ['.comment-reply-context', '.comment-public-auth'].map(selector => {
                const {y, height} = block.querySelector(selector).getBoundingClientRect();
                return {y, height};
            }));
        assert.ok(context.height > 0 && identity.height > 0, 'Both reply controls are visible');
        assert.ok(Math.abs(context.y - identity.y) < 6, 'The reply and identity share a line on desktop');
        await editor.fill('A reply draft');
        await help.click();
        assert.equal(await page.locator('.comment-syntax kbd').first().isVisible(), true);
        assert.equal(await help.getAttribute('aria-expanded'), 'true');
        await page.keyboard.press('Escape');
        assert.equal(await page.locator('.comment-formatting').isVisible(), false);
        await second.click();
        assert.equal(await first.isVisible(), true);
        assert.equal(await second.isVisible(), false);
        assert.equal(await page.locator('.comment-source').isVisible(), true);
        for (const width of [393, 320]) {
            await page.setViewportSize({width, height: 700});
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
            const toolbar = await page.locator('.comment-editor-toolbar').boundingBox();
            assert.ok(toolbar.height < 60, 'All reply tools fit in a single row');
        }
        await page.reload();
        assert.equal(await page.locator('[data-comment-id="13"] > #add-comment[data-replying]').count(), 1);
        assert.equal(await page.locator('.comment-reply-target').getAttribute('href'), '#comment-13');
        assert.equal(await help.isVisible(), true);
        await page.locator('.comment-reply-cancel').click();
        assert.equal(await editor.textContent(), 'A reply draft');
        assert.equal(await page.locator('.comment-thread #add-comment').count(), 0);
        await ordinary();
        await page.reload();
        await ordinary();
        assert.equal(await editor.textContent(), 'A reply draft');

        await first.click();
        await page.route('**/moderate', route => route.fulfill({json: {success: true, action: 'delete', undo_token: 'fixture'}}));
        await page.evaluate(() => {
            document.head.insertAdjacentHTML('beforeend', '<meta name="register-live-updates" content="">');
            const parent = document.querySelector('[data-comment-id="12"]');
            parent.insertAdjacentHTML('afterbegin', '<form method="post" class="comment-moderation-action" action="/moderate">'
                + '<button type="submit">Delete</button></form>');
            window.RegisterCommentUndo = {remember() {}};
            window.commentFlowTest.initCommentModeration(parent);
        });
        await page.locator('.comment-moderation-action button').click();
        await page.locator('article.is-deleted').waitFor({state: 'attached'});
        await ordinary();
        assert.equal(await editor.textContent(), 'A reply draft', 'Removing a parent must not delete the reply editor');
        assert.equal(await page.evaluate(key => JSON.parse(localStorage.getItem(key)).parent, draftKey), '');
    });
}

async function automaticLinkRegressions(browser, origin) {
    await withPage(browser, async page => {
        await openRichFixture(page, origin);
        const editor = page.locator('#comment-form .comment-editor-surface');
        const source = page.locator('#comment-form .comment-editor-source');
        const links = editor.locator('a');
        const hrefs = () => links.evaluateAll(nodes => nodes.map(node => node.getAttribute('href')));
        const paste = (text, html = '') => editor.evaluate((surface, {text, html}) => {
            const data = new DataTransfer();
            data.setData('text/plain', text);
            if (html) data.setData('text/html', html);
            const event = new Event('paste', {bubbles: true, cancelable: true});
            Object.defineProperty(event, 'clipboardData', {value: data});
            surface.dispatchEvent(event);
            if (!event.defaultPrevented) throw new Error('Editor missed the paste event');
        }, {text, html});
        const address = 'https://example.test/article?a=1&b=2#part';
        await editor.evaluate(surface => {
            surface.focus();
            getSelection().collapse(surface, 0);
        });
        await paste(address);
        assert.deepEqual(await hrefs(), [address], 'Plain clipboard URLs become clickable immediately');
        assert.equal(await links.textContent(), address);
        assert.equal(await links.getAttribute('rel'), 'nofollow ugc');
        await page.evaluate(() => document.execCommand('undo'));
        assert.equal(await editor.textContent(), '', 'The entire paste is a single undoable edit');
        await page.evaluate(() => document.execCommand('redo'));
        assert.deepEqual(await hrefs(), [address]);
        await page.keyboard.type(' more');
        assert.equal(await links.textContent(), address, 'Typing after paste must stay outside the link');
        assert.deepEqual(await hrefs(), [address]);
        assert.equal((await editor.textContent()).replaceAll('\u00a0', ' '), address + ' more');
        const draft = await source.inputValue();
        await page.reload();
        assert.deepEqual(await hrefs(), [address]);
        assert.equal(await source.inputValue(), draft);
        await links.evaluate(link => {
            link.closest('[contenteditable]').focus();
            getSelection().collapse(link.firstChild, link.textContent.indexOf('article'));
        });
        await page.keyboard.type('new-');
        assert.deepEqual(await hrefs(), [address.replace('article', 'new-article')], 'Fixing the address also changes its destination');
        assert.equal(await links.textContent(), (await hrefs())[0]);
        await page.evaluate(() => document.execCommand('undo'));
        assert.deepEqual(await hrefs(), await links.allTextContents(), 'Undo keeps the address and destination in sync');
        await page.evaluate(() => document.execCommand('redo'));
        assert.deepEqual(await hrefs(), [address.replace('article', 'new-article')]);
        await links.evaluate(link => getSelection().collapse(link.firstChild, link.firstChild.length));
        await page.keyboard.type(' ending');
        assert.deepEqual(await links.allTextContents(), [address.replace('article', 'new-article')]);
        assert.equal((await editor.textContent()).replaceAll('\u00a0', ' '), address.replace('article', 'new-article') + ' ending more');

        await editor.fill('');
        await page.keyboard.type('Read https://example.test/one ');
        const typed = await source.inputValue();
        await page.evaluate(() => document.execCommand('undo'));
        await page.evaluate(() => document.execCommand('redo'));
        assert.equal(await source.inputValue(), typed, 'Redo must not duplicate a typed address or preceding text');
        assert.equal((await editor.textContent()).replaceAll('\u00a0', ' '), 'Read https://example.test/one ');

        await editor.fill('');
        await page.keyboard.type('See (http://example.test/wiki/Topic_(part)). ');
        await page.keyboard.type('https://example.test/second');
        await page.keyboard.press('Enter');
        await page.keyboard.type('Next');
        assert.deepEqual(await hrefs(), ['http://example.test/wiki/Topic_(part)', 'https://example.test/second']);
        assert.deepEqual(await links.allTextContents(), await hrefs());
        assert.equal((await editor.innerText()).replace(/\s+/gu, ' '), 'See (http://example.test/wiki/Topic_(part)). https://example.test/second Next');
        for (const key of ['Enter', 'Shift+Enter']) {
            await editor.fill('');
            await paste(address);
            await links.evaluate(link => getSelection().collapse(link.firstChild, link.firstChild.length));
            await page.keyboard.press(key);
            await page.keyboard.type('Next');
            assert.deepEqual(await hrefs(), [address], key + ' after paste must end the link');
            assert.deepEqual(await links.allTextContents(), [address]);
            // WebKit can use a paragraph for Shift+Enter, which innerText
            // separates with two newlines. Both words must be on their own line.
            const text = (await editor.innerText()).trim();
            if (key === 'Enter') assert.equal(text, address + '\nNext');
            else assert.deepEqual(text.split(/\n{1,2}/u), [address, 'Next']);
        }
        await editor.fill('Read ' + address);
        assert.match(await source.inputValue(), /<a href="https:\/\/example.test\/article\?a=1&amp;b=2#part" rel="nofollow ugc">/u,
            'A URL at the end of the comment needs no trailing space to be submitted');

        await editor.fill('');
        await paste('', '<strong>«https://пример.рф/путь»</strong> <a href="/reference">https://example.test/label</a>'
            + ' <code>https://example.test/code</code> <pre>https://example.test/pre</pre> $$\\href{https://example.test/math}{x}$$');
        assert.deepEqual(await hrefs(), ['https://пример.рф/путь', '/reference']);
        assert.equal(await editor.locator('strong a').textContent(), 'https://пример.рф/путь');
        assert.ok((await source.inputValue()).includes('$$\\href{https://example.test/math}{x}$$'));
        for (const selector of ['code', 'pre', 'a[href="/reference"]']) {
            await editor.locator(selector).evaluate(node => getSelection().collapse(node.firstChild, 3));
            await paste(address, '<a href="https://example.test/other">https://example.test/other</a>');
            assert.deepEqual(await hrefs(), ['https://пример.рф/путь', '/reference'], 'No links inside ' + selector);
        }
        await editor.fill('');
        await paste('https:// https://example.test\\@other.test https://example.test@other.test https://[wrong] abcHTTPS://example.test <b>unchanged</b>');
        assert.deepEqual(await hrefs(), []);
        assert.ok((await editor.textContent()).includes('<b>unchanged</b>'));

        await editor.fill('');
        await paste('', '<blockquote><strong>See</strong></blockquote>');
        await editor.locator('strong').evaluate(node => getSelection().collapse(node.firstChild, 3));
        await page.keyboard.type(' https://example.test/quote ');
        assert.equal(await editor.locator('blockquote strong a').textContent(), 'https://example.test/quote');
        assert.equal((await editor.textContent()).replaceAll('\u00a0', ' '), 'See https://example.test/quote ');
    });
}

async function richDraftRegressions(browser, origin) {
    await withPage(browser, async page => {
        await openRichFixture(page, origin);
        const form = page.locator('#comment-form');
        const editor = form.locator('.comment-editor-surface');
        const linkButton = form.locator('[data-comment-command="link"]');
        const linkInput = form.locator('[data-comment-link-input]');
        const apply = form.locator('[data-comment-link-apply]');
        const assertStored = async () => {
            const html = await form.locator('.comment-editor-source').inputValue();
            for (const kind of ['localStorage', 'sessionStorage']) {
                assert.equal(await page.evaluate(({kind, key}) => JSON.parse(window[kind].getItem(key)).text,
                    {kind, key: draftKey}), html, 'Toolbar edits must save without another keystroke');
            }
            await page.reload();
            assert.equal(await form.locator('.comment-editor-source').inputValue(), html, 'Reload retains the complete edited HTML');
        };
        await editor.fill('Draft with a link.');
        await linkButton.click();
        await linkInput.fill('https://example.test/first');
        await apply.click();
        assert.equal(await editor.locator('a').getAttribute('href'), 'https://example.test/first');
        await assertStored();
        await editor.locator('a').click();
        await linkButton.click();
        assert.equal(await linkInput.inputValue(), 'https://example.test/first');
        await linkInput.fill('https://example.test/changed?keep=1&other=2');
        await apply.click();
        assert.equal(await editor.locator('a').getAttribute('href'), 'https://example.test/changed?keep=1&other=2');
        await assertStored();
        await editor.locator('a').click();
        await linkButton.click();
        await form.locator('[data-comment-link-remove]').click();
        assert.equal(await editor.locator('a').count(), 0);
        await assertStored();
        assert.equal(await editor.locator('a').count(), 0, 'An explicit unlink must survive restoring the draft');
        for (const key of ['Backspace', 'Delete']) {
            await editor.fill('$$x+1$$');
            await editor.locator('.comment-editor-formula').waitFor();
            await editor.evaluate((surface, key) => {
                const formula = surface.querySelector('.comment-editor-formula');
                const range = document.createRange();
                if (key === 'Backspace') range.setStartAfter(formula);
                else range.setStartBefore(formula);
                range.collapse(true);
                surface.focus();
                getSelection().removeAllRanges();
                getSelection().addRange(range);
            }, key);
            await page.keyboard.press(key);
            assert.equal(await form.locator('.comment-editor-source').inputValue(), key === 'Backspace' ? '$$x+1$' : '$x+1$$');
            await assertStored();
        }
    });

    await withPage(browser, async page => {
        await openRichFixture(page, origin);
        const editor = page.locator('#comment-form .comment-editor-surface');
        await editor.fill('A reply kept through navigation.');
        await page.getByRole('button', {name: 'Reply', exact: true}).click();
        await page.locator('#subscribed').check();
        await page.locator('.comment-submit').click();
        const dialog = page.locator('#public-auth-dialog');
        await dialog.locator('[data-public-auth-mode-open="email"]').first().click();
        await dialog.locator('[name="comment_name"]').fill('Reply author');
        await dialog.locator('[name="comment_email"]').fill('author@example.test');
        await page.keyboard.press('Escape');
        const fields = () => page.locator('#comment-form').evaluate(form => ({
            text: form.querySelector('.comment-editor-source').value,
            name: form.querySelector('#comment-name').value, email: form.querySelector('#comment-email').value,
            parent: form.querySelector('.comment-parent-id').value, number: form.querySelector('.comment-reply-number').value,
            replyName: form.querySelector('.comment-reply-name').value, subscribed: form.querySelector('#subscribed').checked,
        }));
        const expected = await fields();
        assert.equal(expected.subscribed, true);
        assert.equal(expected.parent, '12');
        await routeArticle(page, '/another-article', '<main id="register-page" data-register-page><p>Other article</p></main>');
        for (let trip = 0; trip < 2; trip++) {
            await page.evaluate(() => RegisterNavigation.navigate('/another-article'));
            await page.goBack();
            await page.waitForFunction(() => document.documentElement.dataset.registerNavigation === 'history');
            await editor.waitFor({state: 'visible'});
            assert.deepEqual(await fields(), expected, 'History-cache restoration retains subscription, identity, text and addressee');
        }
        await page.locator('.comment-reply-cancel').click();
        assert.equal(await page.locator('#auth-draft').evaluate(node =>
            !!(node.compareDocumentPosition(document.querySelector('#add-comment')) & Node.DOCUMENT_POSITION_FOLLOWING)), true);
        assert.equal((await fields()).text, expected.text);
    });

    await withPage(browser, async page => {
        const html = await openRichFixture(page, origin);
        const editor = page.locator('#comment-form .comment-editor-surface');
        await editor.fill('Old short draft.');
        await page.evaluate(() => {
            for (const size of [65536, 1024]) {
                let index = 0;
                try { for (;;) localStorage.setItem(`quota-${size}-${index++}`, 'x'.repeat(size)); }
                catch (error) { if (error.name !== 'QuotaExceededError') throw error; }
            }
        });
        const latest = 'Latest valid comment. '.repeat(200).trimEnd();
        await editor.fill(latest);
        assert.equal(await page.evaluate(key => JSON.parse(sessionStorage.getItem(key)).text, draftKey), latest);
        assert.equal(await page.evaluate(() => localStorage.getItem('comment_text_1')), 'Old short draft.');
        await routeArticle(page, '/another-article', '<main id="register-page" data-register-page><p>Other article</p></main>');
        await routeArticle(page, '/fresh-return', html.match(/<main\b[\s\S]*?<\/main>/u)[0]);
        await page.evaluate(() => RegisterNavigation.navigate('/another-article'));
        await page.evaluate(() => RegisterNavigation.navigate('/fresh-return'));
        assert.equal(await page.evaluate(() => document.documentElement.dataset.registerNavigation), 'partial');
        assert.equal(await page.locator('#comment-text').inputValue(), latest, 'Restore the newest snapshot before the legacy form-storage listener runs');
        assert.equal(await page.evaluate(key => JSON.parse(sessionStorage.getItem(key)).text, draftKey), latest,
            'Navigation must not replace the fresh snapshot with stale legacy text');
    });
}

async function concurrentSubmissionRegression(browser, origin) {
    const context = await browser.newContext();
    try {
        const url = origin + '/all/auth-example';
        const html = richFixtureHtml(await (await context.request.get(fixtureUrl(origin) + '&user=Reader')).text());
        await context.route(url, route => route.fulfill({contentType: 'text/html', body: html}));
        const [first, second] = await Promise.all([context.newPage(), context.newPage()]);
        await Promise.all([first.goto(url), second.goto(url)]);
        const surface = '#comment-form .comment-editor-surface';
        await first.locator(surface).fill('Ready to send');
        await second.locator('.comment-reply').click();
        await second.locator(surface).fill('Independent unsent reply');
        await first.reload();
        assert.equal(await first.locator(surface).textContent(), 'Ready to send');
        assert.equal(await first.locator('.comment-parent-id').inputValue(), '');
        assert.equal(await second.evaluate(key => JSON.parse(localStorage.getItem(key)).text, draftKey),
            'Independent unsent reply', 'Restoring the first tab must not overwrite the second draft');
        // The second tab reloads before a receipt confirms the first comment.
        let fields;
        await first.route('**/all/auth-example', async route => {
            fields = new URLSearchParams(route.request().postData());
            await route.fulfill({contentType: 'text/html', body: 'Awaiting confirmation'});
        });
        await first.locator('.comment-submit').click();
        await first.getByText('Awaiting confirmation').waitFor();
        assert.equal(fields.get('text'), 'Ready to send');
        assert.ok(fields.get('comment_version'));
        assert.equal(await first.evaluate(key => JSON.parse(sessionStorage.getItem(key)).version, draftKey),
            fields.get('comment_version'), 'The sender retains the version for its receipt');
        assert.equal(await second.evaluate(key => JSON.parse(localStorage.getItem(key)).text, draftKey),
            'Independent unsent reply', 'The pending submission preserves the competing draft');
        await second.reload();
        assert.equal(await second.locator(surface).textContent(), 'Independent unsent reply');
        assert.equal(await second.locator('.comment-parent-id').inputValue(), '12');
    } finally { await context.close(); }
}

async function storageRegressions(browser, origin) {
    for (const full of ['sessionStorage', 'localStorage']) {
        await withPage(browser, async page => {
            // Exercise both the new snapshots and the existing form-storage listener.
            // Its beforeunload warning is expected when localStorage is full.
            page.on('dialog', dialog => dialog.accept());
            await page.route('**/public-auth.html?*', async route => {
                const response = await route.fetch();
                await route.fulfill({response, body: (await response.text()).replace(
                    '<script src="/_assets/register/public-auth.js"',
                    '<script src="/comment-flow.js" defer></script><script src="/_assets/register/public-auth.js"',
                )});
            });
            await page.goto(fixtureUrl(origin));
            await page.locator('#comment-text').fill('Old short draft.');
            await page.evaluate(kind => {
                // Fill the real browser quota, rather than replacing its storage API.
                for (const size of [65536, 1024]) {
                    let index = 0;
                    try { for (;;) window[kind].setItem(`quota-${size}-${index++}`, 'x'.repeat(size)); }
                    catch (error) { if (error.name !== 'QuotaExceededError') throw error; }
                }
            }, full);
            const latest = 'Latest valid comment. '.repeat(200);
            await page.locator('#comment-text').fill(latest);
            const copies = await page.evaluate(key => Object.fromEntries(['localStorage', 'sessionStorage']
                .map(kind => [kind, JSON.parse(window[kind].getItem(key)).text])), draftKey);
            assert.equal(copies[full], 'Old short draft.', 'The failed write really leaves an older snapshot');
            assert.equal(copies[full === 'sessionStorage' ? 'localStorage' : 'sessionStorage'], latest);
            for (let reload = 0; reload < 2; reload++) {
                await page.reload();
                assert.equal(await page.locator('#comment-text').inputValue(), latest, `${full}: reload must retain the newest complete draft`);
            }
        });
    }
    await withPage(browser, async page => {
        await page.addInitScript(() => { Date.now = () => 1000; });
        await page.goto(fixtureUrl(origin));
        await page.evaluate(key => localStorage.setItem(key, JSON.stringify({
            id: '1', text: 'Legacy draft.', name: 'Original name', email: 'reader@example.test',
            parent: '12', number: '7', replyName: 'Reply recipient', subscribed: true,
        })), draftKey);
        for (let reload = 0; reload < 2; reload++) {
            await page.reload();
            assert.equal(await page.locator('#comment-text').inputValue(), 'Legacy draft.');
            assert.equal(await page.locator('#comment-name').inputValue(), 'Original name');
            assert.equal(await page.locator('#comment-email').inputValue(), 'reader@example.test');
            assert.equal(await page.locator('.comment-parent-id').inputValue(), '12');
            assert.equal(await page.locator('#subscribed').isChecked(), true);
        }
        await page.evaluate(key => {
            const data = JSON.parse(sessionStorage.getItem(key));
            sessionStorage.setItem(key, JSON.stringify({...data, savedAt: 2000000}));
        }, draftKey);
        await page.locator('#comment-text').fill('An edit after the clock moved backwards.');
        await page.locator('#comment-text').fill('A second edit in the same millisecond.');
        assert.ok(await page.evaluate(key => JSON.parse(localStorage.getItem(key)).savedAt > 2000001, draftKey));
        await page.reload();
        assert.equal(await page.locator('#comment-text').inputValue(), 'A second edit in the same millisecond.');
    });
}

async function queryRouteRegressions(browser, origin) {
    for (const prefix of ['/index.php?', '/?']) {
        await withPage(browser, async page => {
            const url = fixtureUrl(origin, prefix);
            const traffic = [];
            page.on('request', request => { if (request.isNavigationRequest() || request.method() === 'POST') traffic.push(request.method() + ' ' + request.url()); });
            await page.goto(url);
            await page.locator('#auth-open').click();
            const dialog = page.locator('#public-auth-dialog');
            for (const form of await dialog.locator('.public-auth-provider-form').all()) {
                const action = new URL(await form.getAttribute('action'), origin);
                assert.ok((action.pathname + action.search).startsWith(prefix + '/auth/oauth/'), 'Opening the dialog preserves the provider route');
                assert.equal(action.searchParams.has('return'), false, 'The provider action does not carry a return query');
                assert.equal(await form.locator('[name="return_path"]').inputValue(), prefix + '/all/auth-example&view=full#comment-draft');
            }
            for (const link of await dialog.locator('[data-public-auth-mode-open]').all()) {
                assert.ok((await link.getAttribute('href')).startsWith(prefix + '/auth&'), 'Method links retain their raw routing segment');
            }
            let providerPost;
            await page.route(requestUrl => requestUrl.pathname + requestUrl.search === prefix + '/auth/oauth/yandex', async route => {
                providerPost = {method: route.request().method(), body: route.request().postData()};
                await route.fulfill({contentType: 'text/html', body: 'Provider accepted'});
            });
            await dialog.locator('.public-auth-provider-yandex').click();
            await page.waitForFunction(() => document.body.textContent === 'Provider accepted');
            assert.equal(providerPost.method, 'POST');
            const providerFields = new URLSearchParams(providerPost.body);
            assert.equal(providerFields.get('auth_token'), 'auth-fixture-token');
            assert.equal(providerFields.get('return_path'), prefix + '/all/auth-example&view=full#comment-draft');

            await page.goto(url);
            await page.locator('#comment-text').fill('A comment after signing in on a query-based site.');
            await page.locator('.comment-submit').click();
            const target = await dialog.locator('[name="return_path"]').first().inputValue();
            assert.ok(target.startsWith(prefix + '/all/auth-example&comment_send='));
            assert.ok(target.endsWith('#add-comment'));

            const html = await (await page.request.get(url)).text();
            const routePath = requestUrl => requestUrl.pathname + requestUrl.search;
            let commentPost;
            await page.route(requestUrl => routePath(requestUrl).startsWith(prefix + '/auth/password')
                || routePath(requestUrl).startsWith(prefix + '/all/auth-example'), async route => {
                const request = route.request();
                if (request.method() === 'GET') {
                    const authenticated = html.replace(/<div class="comment-identity"[^>]*>[\s\S]*?<\/div>/u,
                        '<div class="comment-authenticated-identity" hidden></div>');
                    await route.fulfill({contentType: 'text/html', body: authenticated});
                } else if (routePath(new URL(request.url())).startsWith(prefix + '/auth/password')) {
                    await route.fulfill({json: {success: true, redirect: target}});
                } else {
                    commentPost = new URLSearchParams(request.postData());
                    await route.fulfill({contentType: 'text/html', body: 'Comment sent'});
                }
            });
            await dialog.getByRole('link', {name: 'Логин и пароль', exact: true}).click();
            await page.waitForFunction(() => document.activeElement?.name === 'login');
            await dialog.locator('[name="login"]').fill('member');
            await dialog.locator('[name="pass"]').fill('fixture-password');
            await dialog.locator('.public-auth-password-form button[type="submit"]').click();
            await page.waitForFunction(() => document.body.textContent === 'Comment sent').catch(async error => {
                throw new Error(JSON.stringify({prefix, traffic, state: await page.evaluate(() => ({
                    url: location.href, intent: sessionStorage.getItem('register_comment_send'),
                    source: document.querySelector('#comment-text')?.value,
                    authenticated: !!document.querySelector('.comment-authenticated-identity'),
                    status: document.querySelector('.public-auth-status')?.textContent,
                    authAction: document.querySelector('.public-auth-password-form')?.action,
                    login: document.querySelector('[name="login"]')?.value,
                    passLength: document.querySelector('[name="pass"]')?.value.length,
                    mode: document.querySelector('.public-auth-body')?.dataset.publicAuthMode,
                    flow: document.querySelector('.public-auth-body')?.dataset.commentFlow,
                    native: document.querySelector('#comment-form')?.dataset.commentNativeSubmit,
                }))}), {cause: error});
            });
            assert.equal(commentPost.get('text'), 'A comment after signing in on a query-based site.');
            assert.equal(new URL(page.url()).pathname + new URL(page.url()).search, prefix + '/all/auth-example');

            await page.goto(origin + prefix + '/all/auth-example&keep=%2Bvalue&comment_send=unmatched#add-comment');
            await page.waitForFunction(() => !new URL(location.href).searchParams.has('comment_send'));
            assert.equal(new URL(page.url()).pathname + new URL(page.url()).search, prefix + '/all/auth-example&keep=%2Bvalue',
                'Consuming an unmatched marker preserves both the route and unrelated query spelling');
        });
    }
}

async function dialogFallbackRegressions(browser, origin) {
    for (const failure of ['no-api', 'no-constructor', 'missing-dialog', 'removed-later', 'throws']) {
        await withPage(browser, async page => {
            if (failure === 'no-api') await page.addInitScript(() => { HTMLDialogElement.prototype.showModal = undefined; });
            if (failure === 'no-constructor') await page.addInitScript(() => { window.HTMLDialogElement = undefined; });
            if (failure === 'throws') await page.addInitScript(() => { HTMLDialogElement.prototype.showModal = () => { throw new Error('Unavailable'); }; });
            if (failure === 'missing-dialog') await page.route('**/public-auth.html?*', async route => {
                const response = await route.fetch();
                await route.fulfill({response, body: (await response.text()).replace(/<dialog\b[\s\S]*?<\/dialog>/u, '')});
            });
            await page.goto(fixtureUrl(origin));
            await page.locator('#comment-text').fill('A native comment with the complete identity.');
            if (failure === 'removed-later') await page.locator('#public-auth-dialog').evaluate(dialog => dialog.remove());
            if (failure === 'removed-later' || failure === 'throws') {
                await page.locator('.comment-submit').click();
            }
            assert.equal(await page.locator('#comment-name').isVisible(), true, failure + ': name remains available');
            assert.equal(await page.locator('#comment-email').isEnabled(), true);
            await page.locator('#comment-name').fill('Guest');
            await page.locator('#comment-email').fill('guest@example.test');
            let posted;
            await page.route('**/all/auth-example', async route => {
                posted = new URLSearchParams(route.request().postData());
                await route.fulfill({contentType: 'text/html', body: 'Native comment accepted'});
            });
            await page.locator('.comment-submit').click();
            await page.waitForFunction(() => document.body.textContent === 'Native comment accepted');
            assert.equal(posted.get('text'), 'A native comment with the complete identity.');
            assert.equal(posted.get('name'), 'Guest');
            assert.equal(posted.get('email'), 'guest@example.test');
        });
    }
}

async function deferredFormRegressions(browser, origin) {
    await withPage(browser, async page => {
        const html = await (await page.request.get(fixtureUrl(origin))).text();
        const cached = richFixtureHtml(await (await page.request.get(fixtureUrl(origin) + '&deferred=1')).text());
        await page.route('**/public-auth.html?*', route => route.fulfill({contentType: 'text/html', body: cached}));
        let release;
        const paused = new Promise(resolve => { release = resolve; });
        await page.route('**/all/auth-example?comment_form=1', async route => {
            await paused;
            await route.fulfill({contentType: 'text/html', headers: {'X-Register-Comment-Form': '1'}, body: html});
        });
        await page.goto(fixtureUrl(origin) + '&deferred=1');
        try { await page.locator('.comment-reply').click(); } finally { release(); }
        await page.locator('.comment-actions + #add-comment[data-replying]').waitFor();
        assert.equal(await page.locator('.comment-parent-id').inputValue(), '12', 'An early click survives private form loading');
    });

    for (const prefix of ['', '/?', '/index.php?']) {
        await withPage(browser, async page => {
            const html = await (await page.request.get(fixtureUrl(origin, prefix))).text();
            const formHtml = html.match(/<section class="comment-form-block"[\s\S]*?<\/section>/u)?.[0];
            assert.ok(formHtml);
            await page.route('**/public-auth.html?*', async route => {
                const response = await route.fetch();
                const body = (await response.text())
                    .replace('</head>', '<script src="/comment-flow.js" defer></script></head>')
                    .replace('<label>Draft', '<button type="button" class="comment-reply" data-reply-comment="12" data-reply-number="7" data-reply-name="Recipient">Reply</button><label>Draft');
                await route.fulfill({response, body});
            });
            let requests = 0;
            await page.route(url => url.searchParams.get('comment_form') === '1', async route => {
                requests++;
                assert.equal(route.request().headers()['x-register-comment-form'], '1');
                await route.fulfill({contentType: 'text/html', headers: {'X-Register-Comment-Form': '1'}, body: formHtml});
            });
            await page.goto(fixtureUrl(origin, prefix) + '&deferred=1');
            await page.locator('#comment-form[data-comment-submit-ready]').waitFor();
            assert.equal(requests, 1, 'One private form request for each public snapshot');
            await page.locator('#comment-text').fill('A draft written into the separately loaded form.');
            await page.locator('.comment-reply').click();
            assert.equal(await page.locator('.comment-parent-id').inputValue(), '12', 'Existing reply buttons bind to the new form');
            assert.equal(await page.evaluate(key => JSON.parse(localStorage.getItem(key)).text,
                'register_comment_draft:' + prefix + '/all/auth-example'), 'A draft written into the separately loaded form.');
            await page.evaluate(() => {
                document.dispatchEvent(new CustomEvent('register:fragment-updated'));
                document.dispatchEvent(new CustomEvent('register:fragment-updated'));
            });
            assert.equal(requests, 1);
        });
    }

    await withPage(browser, async page => {
        const html = await (await page.request.get(fixtureUrl(origin))).text();
        const formHtml = html.match(/<section class="comment-form-block"[\s\S]*?<\/section>/u)[0];
        let requests = 0;
        await page.route('**/all/auth-example?comment_form=1', route => {
            requests++;
            return route.fulfill(requests === 1 ? {status: 503, body: 'Unavailable'}
                : {contentType: 'text/html', headers: {'X-Register-Comment-Form': '1'}, body: formHtml});
        });
        await page.goto(fixtureUrl(origin) + '&deferred=1');
        await page.locator('[data-comment-form-state="failed"]').waitFor();
        await page.evaluate(() => {
            for (let i = 0; i < 5; i++) document.dispatchEvent(new CustomEvent('register:fragment-updated'));
        });
        await page.waitForTimeout(150);
        assert.equal(requests, 1, 'A failed form load cannot create another fetch loop');
        await page.locator('[data-comment-form-load]').click();
        await page.locator('#comment-form[data-comment-submit-ready]').waitFor();
        assert.equal(requests, 2, 'The visible link can retry a failed load');
    });

    await withPage(browser, async page => {
        let release;
        const pending = new Promise(resolve => { release = resolve; });
        const html = await (await page.request.get(fixtureUrl(origin))).text();
        const formHtml = html.match(/<section class="comment-form-block"[\s\S]*?<\/section>/u)[0];
        await page.route('**/all/auth-example?comment_form=1', async route => {
            await pending;
            await route.fulfill({contentType: 'text/html', headers: {'X-Register-Comment-Form': '1'}, body: formHtml});
        });
        await page.goto(fixtureUrl(origin) + '&deferred=1');
        await page.locator('[data-comment-form-state="loading"]').waitFor();
        await page.locator('[data-comment-form-deferred]').evaluate(node => node.remove());
        release();
        await page.waitForTimeout(150);
        assert.equal(await page.locator('#comment-form').count(), 0, 'An old form cannot replace a newly navigated page');
    });

    await withPage(browser, async page => {
        const html = await (await page.request.get(fixtureUrl(origin))).text();
        const formHtml = html.match(/<section class="comment-form-block"[\s\S]*?<\/section>/u)[0];
        let requests = 0;
        await page.route('**/all/auth-example?comment_form=1', route => {
            requests++;
            return route.fulfill(requests === 1 ? {status: 503, body: 'Unavailable'}
                : {contentType: 'text/html', headers: {'X-Register-Comment-Form': '1'}, body: formHtml});
        });
        await page.goto(fixtureUrl(origin) + '&deferred=1');
        await page.locator('[data-comment-form-state="failed"]').waitFor();
        await page.evaluate(() => {
            // Partial-navigation history restores a DOM snapshot, including old state attributes.
            const old = document.querySelector('[data-comment-form-deferred]');
            const restored = old.cloneNode(true);
            restored.dataset.commentFormState = 'loading';
            restored.setAttribute('aria-busy', 'true');
            old.replaceWith(restored);
            document.dispatchEvent(new CustomEvent('register:fragment-updated', {detail: {root: document.body}}));
        });
        await page.locator('#comment-form[data-comment-submit-ready]').waitFor();
        assert.equal(requests, 2, 'A restored history snapshot can load a fresh private form');
    });

    const native = await browser.newPage({javaScriptEnabled: false});
    try {
        await native.route('**/site.css', async route => {
            const response = await route.fetch();
            await route.fulfill({response, body: (await response.text()) + '\n@view-transition { navigation: none; }'});
        });
        const html = await (await native.request.get(fixtureUrl(origin))).text();
        await native.route('**/all/auth-example?comment_form=1', route => route.fulfill({contentType: 'text/html', body: html}));
        await native.goto(fixtureUrl(origin) + '&deferred=1');
        assert.equal(await native.locator('#comment-form').count(), 0);
        await native.locator('[data-comment-form-load]').click();
        await native.locator('#comment-text').fill('A native comment.');
        await native.locator('#comment-name').fill('Guest');
        await native.locator('#comment-email').fill('guest@example.test');
        let posted;
        await native.route('**/all/auth-example', async route => {
            posted = new URLSearchParams(route.request().postData());
            await route.fulfill({contentType: 'text/html', body: 'Native comment accepted'});
        });
        await Promise.all([native.waitForURL('**/all/auth-example'), native.locator('.comment-submit').press('Enter')]);
        assert.equal(posted.get('text'), 'A native comment.');
    } finally { await native.close(); }
}

export async function runCommentSubmissionRegressions(browser, origin) {
    await compactReplyRegressions(browser, origin);
    await automaticLinkRegressions(browser, origin);
    await deferredFormRegressions(browser, origin);
    await richDraftRegressions(browser, origin);
    await concurrentSubmissionRegression(browser, origin);
    await storageRegressions(browser, origin);
    await queryRouteRegressions(browser, origin);
    await dialogFallbackRegressions(browser, origin);
    console.log(`${browser.browserType().name()}: link edits, history and partial navigation retain complete drafts; quota recovery, query routes, auto-send and native dialog fallbacks work`);
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    const server = createFixtureServer();
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    try {
        for (const engine of [chromium, firefox, webkit].filter(engine => !process.env.EDITOR_TEST_BROWSER
            || engine.name() === process.env.EDITOR_TEST_BROWSER)) {
            const browser = await engine.launch();
            try { await runCommentSubmissionRegressions(browser, `http://127.0.0.1:${server.address().port}`); }
            finally { await browser.close(); }
        }
    } finally { await new Promise(resolve => server.close(resolve)); }
}
