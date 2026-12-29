import assert from 'node:assert/strict';
import {formData, holdRequests} from './save-tests.mjs';

export async function runTagEditorRegressions(browser, origin) {
    for (const width of [1280, 390]) {
        const page = await browser.newPage({viewport: {width, height: 900}, reducedMotion: 'reduce', colorScheme: width === 390 ? 'dark' : 'light'});
        page.setDefaultTimeout(5000);
        const errors = [];
        page.on('pageerror', error => errors.push(String(error)));
        const saves = holdRequests(page, '**/_inplace/tag/12');
        await saves.installed;
        try {
            await page.goto(origin + '/tag-layout.html');
            const editor = page.locator('.tag-editor');
            const title = editor.locator('.tag-title');
            const body = editor.locator('.post.body');
            const start = async () => {
                await title.hover();
                if (width < 760) await editor.locator('.post-tools-menu-toggle').click();
                await editor.locator('.post-edit-start').click();
                await editor.locator('.tag-title[contenteditable=true]').waitFor();
            };
            assert.equal(await body.isVisible(), false);
            await start();
            assert.equal(await editor.locator('[data-editor-field-surface]').count(), 2);
            assert.equal(await body.getAttribute('aria-label'), 'Описание тега');
            assert.equal(await editor.locator('.post-edit-draft, .post-delete-start').count(), 0);
            await title.fill('Unsaved');
            await page.keyboard.press('Enter');
            await page.keyboard.type('Discard me');
            assert.equal(await body.textContent(), 'Discard me');
            await page.keyboard.press('Escape');
            await page.locator('[data-discard-changes-action="discard"]').click();
            assert.equal(await title.textContent(), 'Test topic');
            assert.equal(await body.isVisible(), false);
            await start();
            await title.fill('New topic');
            await body.fill('Description');
            await body.selectText();
            await page.keyboard.press('Control+b');
            if (width < 760) await editor.locator('.post-edit-save').click();
            else await page.keyboard.press('Control+s');
            const route = await saves.next();
            const data = await formData(route);
            assert.equal(data.get('title'), 'New topic');
            assert.match(data.get('body'), /<(b|strong)>Description<\/\1>/iu);
            assert.equal(data.get('inplace_token'), 'tag-token');
            assert.equal(data.has('tags'), false);
            assert.equal(data.has('published_at'), false);
            await route.fulfill({status: 422, json: {success: false, message: 'Already taken'}});
            await editor.locator('.post-inplace-edit-error').waitFor();
            assert.equal(await body.textContent(), 'Description');
            await title.fill('Available');
            await editor.locator('.post-edit-save').click();
            const retry = await saves.next();
            assert.equal((await formData(retry)).get('title'), 'Available');
            await Promise.all([page.waitForEvent('load'), retry.fulfill({json: {success: true, action: 'tag'}})]);
            assert.equal(await page.locator('.tag-post-list [data-post-id]').count(), 1);
            assert.deepEqual(errors, []);
        } catch (error) {
            if (errors.length) console.error(errors);
            throw error;
        } finally {
            await page.close();
        }
    }
    console.log(browser.browserType().name() + ': inline tag editing, cancellation, formatting and save passed');
}
