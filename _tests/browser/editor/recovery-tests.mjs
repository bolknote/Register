import assert from 'node:assert/strict';
import {formData} from './save-tests.mjs';

async function checkFeedMutation(browser, origin, action) {
    const page = await browser.newPage({timezoneId: 'UTC'});
    const expected = action === 'delete' ? ['8', '7'] : ['8', '9'];
    const errors = [];
    page.on('pageerror', error => errors.push(String(error)));
    try {
        let submission;
        await page.route('**/_inplace/tags', route => route.fulfill({json: {tags: []}}));
        await page.route('**/_inplace/post/9', async route => {
            submission = await formData(route);
            const result = {success: true, action, message: 'Saved', live_cursor: 11};
            if (action === 'edit') {
                const time = Number(submission.get('published_at'));
                Object.assign(result, {
                    title: submission.get('title'), revision: 2, tags: [], scheduled: false, draft: false,
                    body_html: '<div class="post body" data-post-inplace-body>' + submission.get('body') + '</div>',
                    published_at: time, datetime: new Date(time * 1000).toISOString(), time: 'February',
                });
            }
            await route.fulfill({json: result});
        });
        const tools = '<nav class="post-inplace-tools"><button class="post-edit-start">Edit</button></nav>';
        const card = id => '<article class="post-card" data-post-id="' + id + '">' + id + tools + '</article>';
        const patch = '<div class="live-post-feed" data-live-region="posts:0">' + expected.map(card).join('') + '</div>';
        await page.route('**/_live*', route => {
            const cursor = Number(new URL(route.request().url()).searchParams.get('cursor'));
            return route.fulfill({json: submission && cursor === 10
                ? {cursor: 11, patches: {'posts:0': patch}, causes: {'posts:0': [11]}, more: false}
                : {cursor, patches: {}, causes: {}, more: false}});
        });
        await page.goto(origin + '/recovery.html');
        await page.evaluate(second => {
            const meta = document.createElement('meta');
            meta.name = 'register-live-updates';
            Object.assign(meta.dataset, {cursor: '10', endpoint: '/_live', regions: '["posts:0"]'});
            document.head.append(meta);
            const feed = document.querySelector('.live-post-feed');
            feed.dataset.liveRegion = 'posts:0';
            feed.insertAdjacentHTML('beforeend', second);
            const post = feed.querySelector('article');
            post.querySelector('.post-inplace-tools').insertAdjacentHTML('beforeend',
                '<button class="post-delete-start" type="button">Delete</button>');
            post.insertAdjacentHTML('beforeend', '<dialog class="post-delete-confirmation" hidden><p>Delete?</p>'
                + '<form class="post-inplace-delete-form" action="/_inplace/post/9" method="post">'
                + '<input type="hidden" name="inplace_action" value="delete">'
                + '<button type="button" class="post-delete-cancel">Cancel</button>'
                + '<button type="submit" class="post-delete-confirm">Confirm</button></form></dialog>');
        }, card('8'));
        await page.addScriptTag({url: origin + '/live-updates.js'});
        await page.evaluate(() => window.RegisterLiveUpdates.reconfigure(60000));
        if (action === 'delete') {
            await page.locator('.post-delete-start').click();
            await page.locator('.post-delete-confirm').click();
        } else {
            await page.locator('[data-post-id="9"] .post-edit-start').click();
            await page.locator('.is-editing .post-inplace-datetime').fill('2026-02-01T12:00');
            await page.getByRole('button', {name: 'Save', exact: true}).click();
        }
        await page.waitForFunction(ids => Array.from(document.querySelectorAll('.live-post-feed [data-post-id]'),
            el => el.dataset.postId).join(',') === ids.join(','), expected, {timeout: 5000});
        assert.equal(submission.get('inplace_action'), action);
        assert.equal(submission.has('tags'), false, 'Changing the date must not overwrite renamed tags');
        assert.equal(await page.evaluate(() => document.activeElement.closest('[data-post-id]')?.dataset.postId),
            action === 'delete' ? '8' : '9', 'The live patch should restore focus without a manual blur');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
}

export async function runRecoveryRegressions(browser, origin) {
    await checkFeedMutation(browser, origin, 'edit');
    await checkFeedMutation(browser, origin, 'delete');
    const context = await browser.newContext({timezoneId: 'Europe/Moscow'});
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(String(error)));
    const copies = () => page.evaluate(() => window.RegisterPostRecovery.createStore(localStorage, '/_inplace/tags', 1).list());
    const open = async (query = '') => {
        await page.goto(origin + '/recovery.html' + query);
        await page.waitForFunction(() => window.editorTest && window.RegisterPostRecovery);
    };
    const edited = () => page.locator('.post-card.is-editing');
    const waitForCopy = async () => {
        await page.waitForFunction(() => window.RegisterPostRecovery.createStore(localStorage, '/_inplace/tags', 1).list().length > 0);
    };
    const closeEditor = async () => {
        await edited().getByRole('button', {name: 'Cancel', exact: true}).click();
        await page.getByRole('dialog', {name: 'Discard unsaved changes'})
            .getByRole('button', {name: 'Discard changes'}).click();
    };
    const reset = async () => {
        await page.evaluate(() => {
            document.querySelectorAll('.post-card.is-editing').forEach(card => {
                const state = window.editorTest.editorStates.get(card);
                if (state) {
                    state.recovery?.stop(true);
                    window.editorTest.stopEditing(state);
                }
            });
            localStorage.clear();
        });
        await open();
    };
    try {
        await page.route('**/_inplace/tags', route => route.fulfill({json: {tags: []}}));
        await open();
        for (const [source, rendered, shortcut] of [
            ['Тест и пример', 'Тест и\u00a0пример', false],
            ['A "quoted" title...', 'A «quoted» title…', true],
        ]) {
            await page.evaluate(({source, rendered}) => {
                const card = document.querySelector('.post-card');
                const field = card.querySelector('[name="title"]');
                field.value = field.defaultValue = source;
                card.querySelector('[data-post-inplace-title]').textContent = rendered;
            }, {source, rendered});
            let saves = 0;
            await page.route('**/_inplace/post/9', route => {
                saves++;
                return route.fulfill({status: 503, json: {success: false, message: 'Unexpected save'}});
            });
            await page.getByRole('button', {name: 'Edit', exact: true}).click();
            if (shortcut) await edited().locator('[data-post-inplace-title]').press('Control+s');
            else await edited().getByRole('button', {name: 'Save', exact: true}).click();
            await page.waitForFunction(() => !document.querySelector('.post-card.is-editing'));
            await page.waitForTimeout(350);
            assert.equal(saves, 0, 'An unchanged published post needs no save request');
            assert.deepEqual(await copies(), [], 'Restoring the source title must not create an unsaved local copy');
            assert.equal(await page.locator('.post-recovery-notice').count(), 0);
            assert.equal(await page.locator('[data-post-inplace-title]').textContent(), rendered);
            await page.unroute('**/_inplace/post/9');
            await page.reload();
            assert.equal(await page.locator('.post-recovery-notice').count(), 0, 'The false offer must not return after reload');
        }
        const other = await context.newPage();
        try {
            await other.goto(origin + '/recovery.html');
            await other.getByRole('button', {name: 'Edit', exact: true}).click();
            await other.locator('.is-editing [data-post-inplace-body]').fill('Real unsaved text in another tab.');
            await other.waitForFunction(() => RegisterPostRecovery.createStore(localStorage, '/_inplace/tags', 1).list().length === 1);
            const preserved = await copies();
            await page.evaluate(() => {
                document.querySelector('[data-post-inplace-title]').textContent = 'Server title\u00a01';
            });
            await page.getByRole('button', {name: 'Edit', exact: true}).click();
            await edited().getByRole('button', {name: 'Save', exact: true}).click();
            await page.waitForFunction(() => !document.querySelector('.post-card.is-editing'));
            await page.waitForTimeout(350);
            assert.deepEqual(await copies(), preserved, 'Closing an unchanged editor preserves another tab\'s real local copy');
            assert.equal(await page.locator('.post-recovery-notice').count(), 1);
        } finally { await other.close(); }
        await reset();
        console.log('recovery: unchanged saves of typographic titles create no local copy or reload notice and preserve real text from another tab');

        await page.getByRole('button', {name: 'Edit', exact: true}).click();
        await edited().locator('[data-post-inplace-title]').fill('Unfinished title');
        await edited().locator('[data-post-inplace-body]').fill('Text before connection loss');
        await context.setOffline(true);
        await edited().locator('[data-post-inplace-body]').press('End');
        await edited().locator('[data-post-inplace-body]').press('Enter');
        await edited().locator('[data-post-inplace-body]').pressSequentially('Written offline');
        const quotedTag = 'Вопрос «Что дальше?»';
        await edited().locator('.post-tags-text-input').fill(quotedTag);
        await page.waitForFunction(name => window.RegisterPostRecovery.createStore(localStorage, '/_inplace/tags', 1)
            .list()[0]?.snapshot.tags === 'old, ' + name, quotedTag);
        await context.setOffline(false);
        await page.reload();
        assert.equal(await page.locator('[data-post-inplace-body]').textContent(), 'Server body 1');
        await page.getByRole('button', {name: 'Restore text'}).click();
        assert.equal(await edited().locator('[data-post-inplace-title]').textContent(), 'Unfinished title');
        assert.match(await edited().locator('[data-post-inplace-body]').textContent(), /Written offline/u);
        assert.deepEqual(await edited().locator('.post-tag-chip-label').allTextContents(), ['old', quotedTag]);
        assert.equal(await edited().locator('.post-tags-text-input').inputValue(), '');
        assert.ok(!(JSON.stringify(await copies())).includes('private-fixture-token'));
        assert.match(await edited().locator('.post-inplace-status').textContent(), /Text restored/u);
        assert.equal(await edited().locator('.post-inplace-status.is-editor-toast').count(), 0);
        await page.waitForFunction(() => document.querySelector('.post-card.is-editing > .post-inplace-status')?.hidden === true);
        await closeEditor();
        assert.equal(await page.locator('[data-post-inplace-body]').textContent(), 'Server body 1');
        assert.equal(await page.locator('[data-post-inplace-title]').textContent(), 'Server title 1');
        assert.equal(await page.locator('.post-inplace-status').textContent(), '');
        assert.equal(await page.locator('.post-inplace-status').isVisible(), false);
        assert.equal(await page.locator('.post-inplace-status.is-editor-toast').count(), 0);
        console.log('recovery: existing text, quoted tags and offline typing survive reload');

        await reset();
        await page.getByRole('button', {name: 'Edit', exact: true}).click();
        const unfinished = 'я'.repeat(192);
        await edited().locator('.post-tags-text-input').fill(unfinished);
        await waitForCopy();
        await page.reload();
        await page.getByRole('button', {name: 'Restore text'}).click();
        assert.equal(await edited().locator('.post-tags-text-input').inputValue(), 'old, ' + unfinished);
        assert.equal(await edited().locator('.post-tag-chip-label').count(), 0);
        console.log('recovery: unfinished overlong tags remain available for correction');

        await reset();
        await page.getByRole('button', {name: 'Edit', exact: true}).click();
        await edited().locator('[data-post-inplace-body]').evaluate(body => {
            const pre = document.createElement('pre');
            pre.textContent = '\n\ncode';
            body.replaceChildren(pre);
            body.dispatchEvent(new InputEvent('input', {bubbles: true}));
        });
        await waitForCopy();
        await page.reload();
        await page.getByRole('button', {name: 'Restore text'}).click();
        assert.equal(await edited().locator('pre').textContent(), '\n\ncode');
        console.log('recovery: blank lines at the start of a code block survive reload');

        await reset();
        await page.getByRole('button', {name: 'New post', exact: true}).click();
        await edited().locator('[data-post-inplace-body]').fill('New untitled text');
        await waitForCopy();
        await page.reload();
        assert.equal(await page.locator('[data-post-creating]').count(), 0);
        await page.getByRole('button', {name: 'Restore text'}).click();
        assert.equal(await edited().locator('[data-post-inplace-title]').textContent(), '');
        assert.equal(await edited().locator('[data-post-inplace-body]').textContent(), 'New untitled text');
        await closeEditor();
        assert.equal((await copies()).length, 0);
        console.log('recovery: untitled new post restores and deliberate cancellation removes its copy');

        await reset();
        let createdRequest = '';
        await page.evaluate(() => {
            window.createRefreshes = 0;
            window.acknowledgedCreate = 0;
            window.RegisterLiveUpdates = {
                acknowledge(cursor) {
                    window.acknowledgedCreate = cursor;
                    return true;
                },
            };
            document.addEventListener('register:live-refresh', () => {
                window.createRefreshes += 1;
            });
        });
        await page.route('**/_inplace/post/new', async route => {
            createdRequest = route.request().postData() || '';
            await route.fulfill({json: {
                success: true, action: 'create', id: 10, live_cursor: 51,
                url: '/newly-created', action_url: '/_inplace/post/10', token: 'created-token',
                title: 'Created with shortcut', revision: 1,
                body_html: '<div class="post body" data-post-inplace-body><p>Visible immediately</p></div>',
                published_at: 1788696000, datetime: '2026-09-06T12:00:00Z', time: '6 September',
                tags: [], scheduled: false, message: 'Created',
            }});
        });
        await page.getByRole('button', {name: 'New post', exact: true}).click();
        await page.keyboard.type('Created with shortcut');
        const createdBody = edited().locator('[data-post-inplace-body]');
        await createdBody.fill('Visible immediately');
        await createdBody.press('Meta+s');
        await page.waitForFunction(() => !document.querySelector('.post-card.is-editing'));
        const createdCard = page.locator('.post-card[data-post-id="10"]');
        assert.equal(await createdCard.locator('[data-post-inplace-title]').textContent(), 'Created with shortcut');
        assert.equal(await createdCard.locator('[data-post-inplace-body]').textContent(), 'Visible immediately');
        assert.match(createdRequest, /name="inplace_action"\r?\n\r?\ncreate/u);
        assert.deepEqual(await page.evaluate(() => ({
            acknowledgements: window.acknowledgedCreate,
            refreshes: window.createRefreshes,
        })), {acknowledgements: 0, refreshes: 1});
        await page.unroute('**/_inplace/post/new');
        console.log('editor: Cmd+S shows a created post immediately and refreshes the authoritative feed');

        await reset();
        const publishedAt = Math.floor(Date.parse('2026-09-23T16:15:00Z') / 1000);
        let changedDateRequest = '';
        await page.route('**/_inplace/post/9', async route => {
            changedDateRequest = route.request().postData() || '';
            await route.fulfill({json: {
                success: true, action: 'edit', title: 'Server title 1', revision: 2,
                body_html: '<div class="post body" data-post-inplace-body><p>Server body 1</p></div>',
                published_at: publishedAt, datetime: '2026-09-23T16:15:00Z',
                time: '23 сентября 2026 года, 16:15', tags: [], scheduled: true,
                schedule_message: 'Scheduled post preview', message: 'Saved',
            }});
        });
        await page.getByRole('button', {name: 'Edit', exact: true}).click();
        await edited().locator('.post-inplace-datetime').evaluate(input => {
            input.value = '2026-09-23T19:15:00';
            input.dispatchEvent(new Event('input', {bubbles: true}));
        });
        await edited().getByRole('button', {name: 'Save', exact: true}).click();
        await page.waitForFunction(() => !document.querySelector('.post-card.is-editing'));
        const savedTime = page.locator('.post-card[data-post-id="9"] > .post.time > time');
        assert.match(changedDateRequest, new RegExp(`name="published_at"\\r?\\n\\r?\\n${publishedAt}`, 'u'));
        assert.equal(await savedTime.getAttribute('datetime'), '2026-09-23T16:15:00Z');
        assert.equal(await savedTime.textContent(), '23 сентября 2026 года, 19:15');
        assert.equal(await savedTime.getAttribute('data-local-time-ready'), '1');
        await page.getByRole('button', {name: 'Edit', exact: true}).click();
        assert.equal(await edited().locator('.post-inplace-datetime').inputValue(), '2026-09-23T19:15');
        await edited().getByRole('button', {name: 'Cancel', exact: true}).click();
        await page.unroute('**/_inplace/post/9');
        console.log('editor: a changed publication date stays in the browser time zone immediately after save');

        await reset();
        await page.getByRole('button', {name: 'Edit', exact: true}).click();
        await edited().locator('[data-post-inplace-body]').fill('Local revision one');
        await waitForCopy();
        await open('?revision=2');
        assert.match(await page.locator('.post-recovery-notice').textContent(), /newer version/u);
        assert.equal(await page.locator('[data-post-inplace-body]').textContent(), 'Server body 2');
        await page.locator('[data-post-id="9"] [name="tags"]').evaluate(field => {
            field.value = field.defaultValue = 'Renamed';
        });
        await page.getByRole('button', {name: 'Restore text'}).click();
        assert.equal(await edited().locator('[name="revision"]').inputValue(), '2');
        assert.deepEqual(await edited().locator('.post-tag-chip-label').allTextContents(), ['Renamed']);
        let submitted;
        await page.route('**/_inplace/post/9', async route => {
            submitted = await formData(route);
            const body = route.request().postData() || '';
            assert.match(body, /name="revision"\r?\n\r?\n2/u);
            await route.fulfill({json: {
                success: true, action: 'edit', title: 'Server title 2', revision: 3,
                body_html: '<div class="post body" data-post-inplace-body><p>Local revision one</p></div>',
                published_at: 1788696000, datetime: '2026-09-06T12:00:00Z', time: '6 September',
                tags: [], scheduled: false, message: 'Saved',
            }});
        });
        await edited().getByRole('button', {name: 'Save', exact: true}).click();
        await page.waitForFunction(() => !document.querySelector('.post-card.is-editing'));
        assert.equal(submitted.has('tags'), false, 'A text-only draft must not restore stale tag names');
        assert.equal((await copies()).length, 0);
        assert.equal(await page.locator('.post-save-check').isVisible(), true);
        assert.equal(await page.locator('.post-inplace-status.is-editor-toast, .post-inplace-status.is-error').count(), 0);
        assert.equal(await page.locator('.post-inplace-edit-error').isVisible(), false);
        await page.unroute('**/_inplace/post/9');
        console.log('recovery: server changes require restoration choice, current revision is retained and save clears the copy');

        await reset();
        await page.getByRole('button', {name: 'Edit', exact: true}).click();
        await edited().locator('[data-post-inplace-title]').fill('Private account one title');
        await waitForCopy();
        await open('?account=2');
        assert.equal(await page.locator('.post-recovery-notice').count(), 0);
        assert.ok(!(await page.locator('body').textContent()).includes('Private account one title'));
        await open('?account=0');
        assert.equal(await page.locator('.post-recovery-notice').count(), 0);
        await open();
        assert.match(await page.locator('.post-recovery-notice').textContent(), /Private account one title/u);
        let nativeDialogs = 0;
        page.on('dialog', dialog => { nativeDialogs++; dialog.dismiss(); });
        await page.getByRole('button', {name: 'Delete local copy'}).click();
        const discardDialog = page.getByRole('dialog', {name: 'Delete local copy'});
        await discardDialog.getByRole('button', {name: 'Delete local copy'}).click();
        assert.equal((await copies()).length, 0);
        assert.equal(nativeDialogs, 0);
        console.log('recovery: account changes hide private drafts; explicit deletion removes them');

        await page.evaluate(() => {
            const store = window.RegisterPostRecovery.createStore(localStorage, '/_inplace/tags', 1);
            store.save({version: 1, id: 'malicious', target: '9', revision: 1, savedAt: Date.now(), snapshot: {
                title: 'Safe title', body: '<p>Safe <strong>formatted</strong> text</p><img src="x" onerror="window.recoveryXss=1"><a href="javascript:window.recoveryXss=1">link</a><svg onload="window.recoveryXss=1"></svg><iframe srcdoc="bad"></iframe><script>window.recoveryXss=1</script>',
                tags: '', date: '2026-09-06T12:00', slug: '', mediaIds: [],
            }});
        });
        await page.reload();
        await page.getByRole('button', {name: 'Restore text'}).click();
        assert.equal(await edited().locator('.body script, .body iframe, .body svg, .body [onerror]').count(), 0);
        assert.equal(await edited().locator('.body strong').textContent(), 'formatted');
        assert.equal(await page.evaluate(() => window.recoveryXss), undefined);
        console.log('recovery: locally forged HTML cannot execute code and ordinary formatting survives');

        await reset();
        await page.getByRole('button', {name: 'Edit', exact: true}).click();
        await edited().locator('[data-post-inplace-body]').evaluate(body => { body.textContent = 'x'.repeat(550000); });
        await page.waitForFunction(() => document.querySelector('.post-inplace-status.is-error:not([hidden])')?.textContent.includes('local copy'));
        assert.equal((await copies()).length, 0);
        await closeEditor();
        assert.equal(await page.locator('.post-inplace-status').textContent(), '');
        assert.equal(await page.locator('.post-inplace-status').isVisible(), false);
        console.log('recovery: oversized text reports local persistence failure visibly');

        await reset();
        let releases = 0;
        await page.route('**/_inplace/post/9', async route => {
            const request = route.request().postData() || '';
            if (request.includes('media_release')) releases++;
            await route.fulfill({json: {success: true, action: 'media', kind: 'audio', media_id: 501, url: '/recording.mp3', name: 'Recording'}});
        });
        await page.getByRole('button', {name: 'Edit', exact: true}).click();
        await page.evaluate(() => {
            const state = window.editorTest.editorStates.get(document.querySelector('.post-card.is-editing'));
            window.editorTest.insertMediaFiles(state, [new File(['audio'], 'recording.mp3', {type: 'audio/mpeg'})], null);
        });
        await page.waitForFunction(() => window.RegisterPostRecovery.createStore(localStorage, '/_inplace/tags', 1).list()[0]?.snapshot.mediaIds.includes(501));
        await page.reload();
        assert.equal(releases, 0, 'pagehide must not delete uploaded media referenced by the local copy');
        await page.getByRole('button', {name: 'Restore text'}).click();
        assert.equal(await edited().locator('audio').getAttribute('src'), '/recording.mp3');
        assert.deepEqual(await edited().evaluate(card => [...window.editorTest.editorStates.get(card).uploadedMediaIds]), [501]);
        await page.unroute('**/_inplace/post/9');
        console.log('recovery: completed uploads survive pagehide and rejoin the restored editor');

        await reset();
        await page.getByRole('button', {name: 'Edit', exact: true}).click();
        await edited().locator('[data-post-inplace-body]').fill('First tab text');
        await waitForCopy();
        const second = await context.newPage();
        await second.goto(origin + '/recovery.html');
        await second.getByRole('button', {name: 'Edit', exact: true}).click();
        await second.locator('.post-card.is-editing [data-post-inplace-body]').fill('Second tab text');
        await page.waitForFunction(() => window.RegisterPostRecovery.createStore(localStorage, '/_inplace/tags', 1).list().length === 2);
        assert.deepEqual((await copies()).map(record => record.snapshot.body.replace(/<[^>]+>/gu, '')).sort(), ['First tab text', 'Second tab text']);
        await second.close();
        console.log('recovery: simultaneous tabs retain independent copies');

        await reset();
        await page.route('**/_inplace/post/9', async route => {
            await route.fulfill({status: 422, json: {success: false, message: 'Expected shortcut probe'}});
        });
        await page.getByRole('button', {name: 'Edit', exact: true}).click();
        const tagInput = edited().locator('.post-tags-text-input');
        await tagInput.fill('shortcut-tag');
        const request = page.waitForRequest('**/_inplace/post/9', {timeout: 1000});
        const shortcutPrevented = await tagInput.evaluate(input => {
            const event = new KeyboardEvent('keydown', {
                key: 's', code: 'KeyS', metaKey: true, isComposing: true,
                bubbles: true, cancelable: true,
            });
            input.dispatchEvent(event);
            return event.defaultPrevented;
        });
        const shortcutRequest = (await request).postData() || '';
        assert.equal(shortcutPrevented, true);
        assert.match(shortcutRequest, /shortcut-tag/u);
        // Finish the save before replacing this document; otherwise WebKit
        // can report an aborted in-flight response as a page error.
        await page.getByText('Expected shortcut probe', {exact: true}).waitFor();
        await page.unroute('**/_inplace/post/9');
        console.log('editor: Cmd+S saves an unfinished tag even during text composition');

        await reset();
        assert.equal(await page.locator('.post-inplace-edit-form input[name="slug"]').getAttribute('type'), 'hidden');
        assert.equal(await page.getByText('Post address', {exact: true}).count(), 0);
        console.log('editor: the quick editor keeps the canonical slug without exposing a rare address field');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
}
