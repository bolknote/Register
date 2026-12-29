import assert from 'node:assert/strict';
import {formData, holdRequests} from './save-tests.mjs';

async function checkTools(editor, editing) {
    // Measure the settled toolbar, including after the pointer enters the card.
    await editor.locator('.post-inplace-tools').evaluate(async tools => {
        await Promise.all(tools.getAnimations().map(animation => animation.finished));
    });
    const heading = await editor.locator('h1').boundingBox();
    const button = await editor.locator(editing ? '.post-edit-save' : '.post-edit-start').boundingBox();
    assert.ok(button.x + button.width <= heading.x, 'Tag controls must stay in the gutter');
    if (editing) {
        // Hover scales the button around its centre without moving its layout box.
        const height = await editor.locator('.post-edit-save').evaluate(element => element.offsetHeight);
        assert.ok(Math.abs(button.y + (button.height - height) / 2 - heading.y) < 1, 'Save must start at the top of the title');
        const cancel = await editor.locator('.post-edit-cancel').boundingBox();
        assert.ok(cancel.y > button.y && Math.abs(button.x + button.width / 2 - cancel.x - cancel.width / 2) < 1);
    } else {
        assert.ok(Math.abs(button.y + button.height / 2 - heading.y - heading.height / 2) < 1,
            'Centre the pencil on the heading, independently of the description');
    }
}

export async function runTagEditorRegressions(browser, origin) {
    for (const width of [1280, 761, 390]) {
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
                if (width <= 760) await editor.locator('.post-tools-menu-toggle').click();
                else await checkTools(editor, false);
                await editor.locator('.post-edit-start').click();
                await editor.locator('.tag-title[contenteditable=true]').waitFor();
                if (width > 760) await checkTools(editor, true);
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
            if (width > 760) {
                await title.evaluate(element => { element.textContent = 'A long title that spans multiple lines '.repeat(3); });
                await body.evaluate(element => { element.textContent = 'Existing description'; });
            }
            await start();
            const name = 'Серия «Маяк» — C++ & C#';
            await title.fill(name);
            await body.fill('Description');
            await body.selectText();
            await page.keyboard.press('Control+b');
            if (width < 760) await editor.locator('.post-edit-save').click();
            else await page.keyboard.press('Control+s');
            const route = await saves.next();
            const data = await formData(route);
            assert.equal(data.get('title'), name);
            assert.equal(data.has('url'), false);
            assert.equal(data.has('slug'), false);
            assert.match(data.get('body'), /<(b|strong)>Description<\/\1>/iu);
            assert.equal(data.get('inplace_token'), 'tag-token');
            assert.equal(data.has('tags'), false);
            assert.equal(data.has('published_at'), false);
            await route.fulfill({status: 422, json: {success: false, message: 'Already taken'}});
            await editor.locator('.post-inplace-edit-error').waitFor();
            if (width > 760) await checkTools(editor, true);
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
