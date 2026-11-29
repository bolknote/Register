import assert from 'node:assert/strict';

// Increasing the CSS viewport reproduces zooming out: the reading column
// remains capped while the outside margins grow. Use the real stylesheet.
export async function assertToolsStayAttached(page) {
    const desktopGaps = [];
    for (const width of [1280, 1920, 2560, 3840, 1024, 881, 880, 768, 760, 390, 320]) {
        await page.setViewportSize({width, height: 900});
        const geometry = await page.evaluate(() => {
            const header = document.querySelector('.site-header-copy').getBoundingClientRect();
            const create = document.querySelector('.site-header-tools .post-create-start').getBoundingClientRect();
            const card = document.querySelector('.post-card.is-manageable');
            const content = card.getBoundingClientRect();
            const edit = card.querySelector('.post-edit-start').getBoundingClientRect();
            const remove = card.querySelector('.post-delete-start').getBoundingClientRect();
            const rect = bounds => ({left: bounds.left, right: bounds.right, center: (bounds.left + bounds.right) / 2});
            return {header: rect(header), create: rect(create), content: rect(content), edit: rect(edit), remove: rect(remove),
                headerGap: header.left - create.right, postGap: content.left - edit.right,
                postCenterGap: content.left - (edit.left + edit.right) / 2,
                overflow: document.documentElement.scrollWidth > innerWidth};
        });
        assert.equal(geometry.overflow, false, `No horizontal overflow at ${width}px: ${JSON.stringify(geometry)}`);
        for (const name of ['create', 'edit', 'remove']) {
            assert.ok(geometry[name].left >= 0 && geometry[name].right <= width,
                `${name} stays on screen at ${width}px: ${JSON.stringify(geometry)}`);
        }
        if (width > 760) {
            assert.ok(geometry.headerGap >= 0 && geometry.headerGap <= 24,
                `Create stays next to the heading at ${width}px: ${JSON.stringify(geometry)}`);
            assert.ok(geometry.postGap >= 0 && geometry.postGap <= 24,
                `Edit stays next to the post at ${width}px: ${JSON.stringify(geometry)}`);
            // Hover/focus scales a button around its center; its left edge is
            // intentionally allowed to move without detaching from the rail.
            assert.ok(Math.abs(geometry.create.center - geometry.edit.center) < 1,
                `Header and post tools share the same narrow rail at ${width}px: ${JSON.stringify(geometry)}`);
            assert.ok(Math.abs(geometry.edit.center - geometry.remove.center) < 1,
                `Edit and delete stay in the same rail at ${width}px: ${JSON.stringify(geometry)}`);
            if (width >= 1280) desktopGaps.push(geometry.postCenterGap);
        }
    }
    assert.ok(Math.max(...desktopGaps) - Math.min(...desktopGaps) < 1,
        `The gap must not grow as the viewport grows: ${desktopGaps}`);
}

export async function runToolLayoutRegressions(browser, origin) {
    const context = await browser.newContext({javaScriptEnabled: false, colorScheme: 'dark', reducedMotion: 'reduce'});
    const page = await context.newPage();
    try {
        await page.route('**/tool-layout.html', route => route.fulfill({contentType: 'text/html', body: `<!doctype html>
            <html lang="en"><meta name="viewport" content="width=device-width, initial-scale=1">
            <link rel="stylesheet" href="/site.css">
            <header id="header"><div class="site-header-shell">
                <div class="site-header-copy"><h1 class="site-title">Ordinary site</h1><p class="site-tagline">A normal description.</p></div>
                <nav class="site-header-tools"><button class="post-inplace-button post-create-start">+</button></nav>
            </div></header>
            <main id="container"><div id="content"><article class="post-card is-manageable">
                <h2 class="post head">An ordinary post</h2><div class="post time">Publication date</div>
                <nav class="post-inplace-tools"><button class="post-inplace-button post-edit-start">Edit</button>
                    <button class="post-inplace-button post-delete-start">Delete</button></nav>
                <div class="post body"><p>Ordinary content independent of any site.</p></div>
            </article></div></main></html>`}));
        await page.goto(origin + '/tool-layout.html');
        await assertToolsStayAttached(page);
        await page.setViewportSize({width: 1280, height: 900});
        await page.locator('.post-edit-start').hover();
        assert.equal(await page.locator('.post-edit-start').evaluate(button => button.matches(':hover')), true);
        await assertToolsStayAttached(page);
        await page.setViewportSize({width: 1280, height: 900});
        await page.locator('.post.body').evaluate(body => {
            body.innerHTML = '<p>Ordinary article content.</p>'.repeat(60);
            scrollTo(0, 900);
        });
        const nativeTools = await page.locator('.post-inplace-tools').boundingBox();
        assert.ok(nativeTools.y >= 8 && nativeTools.y + nativeTools.height <= 892,
            'Reading tools remain visible through native CSS even with JavaScript disabled');
        console.log(`${browser.browserType().name()}: tools stay attached from 320px mobile to a 3840px zoomed-out viewport`);
    } finally { await context.close(); }
    await runToolScrollRegressions(browser, origin);
    await runMobileEditingActions(browser, origin);
}

export async function runMobileEditingActions(browser, origin) {
    const page = await browser.newPage({viewport: {width: 390, height: 800}, hasTouch: true,
        isMobile: browser.browserType().name() !== 'firefox', reducedMotion: 'reduce'});
    try {
        await page.goto(origin + '/readability-layout.html');
        const card = page.locator('.post-card.is-manageable').first();
        await card.locator('.post-tools-menu-toggle').click();
        await card.locator('.post-edit-start').click();
        const tools = card.locator('.post-inplace-tools');
        const menu = tools.locator('.post-edit-menu');
        const save = tools.locator('.post-edit-save');
        const checkCorners = async bottom => {
            const left = await menu.boundingBox();
            const right = await save.boundingBox();
            assert.ok(Math.abs(right.y + right.height - bottom) <= 5,
                `Save must follow the visible bottom at ${bottom}, got ${right.y + right.height}`);
            const viewportWidth = await page.evaluate(() => visualViewport.width);
            assert.ok(left.x <= 12 && Math.abs(viewportWidth - right.x - right.width) <= 12,
                `Actions stay in the corners of the ${viewportWidth}px visible area: ${left.x}, ${right.x + right.width}`);
            assert.ok(Math.abs(left.y - right.y) <= 1);
            for (const box of [left, right]) assert.ok(box.width >= 44 && box.height >= 44);
            for (const face of ['.post-edit-menu-face', '.post-edit-save-label']) {
                assert.equal((await tools.locator(face).boundingBox()).height, 26);
            }
        };
        await checkCorners(800);
        await card.locator('#responsive-prose').evaluate(p => scrollBy(0, p.getBoundingClientRect().top - 10));
        await checkCorners(800);
        // Mobile keyboards can shrink and pan just the visual viewport.
        await page.evaluate(() => {
            Object.defineProperties(visualViewport, {
                height: {configurable: true, value: 360},
                offsetTop: {configurable: true, value: 36},
            });
            visualViewport.dispatchEvent(new Event('resize'));
        });
        await page.evaluate(() => new Promise(requestAnimationFrame));
        await checkCorners(396);
        assert.equal(await page.evaluate(() => Boolean(document.elementFromPoint(195, 379)?.closest('[data-post-inplace-body]'))),
            true, 'The space between the two actions passes touches through to the article');
        await page.touchscreen.tap(195, 379);
        const body = card.locator('[data-post-inplace-body]');
        assert.equal(await body.evaluate(el => el === document.activeElement && el.contains(getSelection().focusNode)), true);
        await page.keyboard.insertText('Правка');
        assert.equal(await save.innerText(), 'Сохранить');
        assert.equal(await tools.locator('.post-edit-cancel').isVisible(), false);
        await menu.tap();
        const popup = page.locator('.post-editor-context-menu');
        const popupBox = await popup.boundingBox();
        assert.ok(popupBox.y >= 36 && popupBox.y + popupBox.height <= (await menu.boundingBox()).y + 1,
            'The open menu fits above its trigger and the keyboard');
        assert.equal(await popup.locator('[data-context-action="save-draft"]').isVisible(), false);
        await popup.locator('[data-context-action="discard-changes"]').tap();
        await page.locator('[data-discard-changes-action="continue"]').tap();
        assert.ok((await body.innerText()).includes('Правка'), 'Continuing after cancel retains the edit');
        const lastLineBottom = await body.evaluate(el => {
            const range = document.createRange();
            range.selectNodeContents(el);
            const last = () => Array.from(range.getClientRects()).filter(r => r.height).at(-1).bottom;
            scrollBy(0, last() - 338);
            return last();
        });
        assert.ok(lastLineBottom > 36 && lastLineBottom < (await menu.boundingBox()).y,
            'The final line can scroll clear of both controls');
        await page.evaluate(() => {
            delete visualViewport.height;
            delete visualViewport.offsetTop;
            visualViewport.dispatchEvent(new Event('resize'));
        });
        await checkCorners(800);
        await menu.tap();
        await page.locator('[data-context-action="discard-changes"]').tap();
        await page.locator('[data-discard-changes-action="discard"]').tap();
        await save.waitFor({state: 'hidden'});
        assert.equal(await tools.evaluate(el => getComputedStyle(el).position), 'sticky');
    } finally { await page.close(); }
}

export async function runToolScrollRegressions(browser, origin) {
    for (const width of [1280, 390]) {
        const context = await browser.newContext({viewport: {width, height: 700}, reducedMotion: 'reduce'});
        const page = await context.newPage();
        try {
            await page.route('**/recovery-fixture.css', route => route.fulfill({contentType: 'text/css', body:
                'body {margin:80px 80px 1600px} #content {width:100%} .post-inplace-tools {opacity:1}'
                + '@media(max-width:760px) {body {margin:80px 16px 1600px}}'}));
            await page.goto(origin + '/recovery.html');
            await page.locator('.post-card [data-post-inplace-body]').evaluate(body => {
                body.innerHTML = Array.from({length: 55}, (_, i) => `<p>Ordinary paragraph ${i + 1}: enough text to scroll a content-independent post.</p>`).join('');
                body.closest('.post-card').querySelector('[name="body"]').value = body.innerHTML;
            });
            const card = page.locator('.post-card').first();
            const tools = card.locator(':scope > .post-inplace-tools');
            const settle = () => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            for (const editing of [false, true]) {
                await page.evaluate(() => scrollTo(0, 0));
                if (editing) await card.getByRole('button', {name: 'Edit', exact: true}).click();
                await settle();
                const original = await card.locator('[data-post-inplace-body]').evaluate(body => ({text: body.textContent, width: body.getBoundingClientRect().width}));
                const initialTools = await tools.boundingBox();
                const geometry = () => card.evaluate(card => {
                    const bounds = card.getBoundingClientRect();
                    const tools = card.querySelector(':scope > .post-inplace-tools').getBoundingClientRect();
                    return {card: {top: bounds.top, bottom: bounds.bottom}, tools: {top: tools.top, bottom: tools.bottom, left: tools.left, width: tools.width}};
                });
                const check = async label => {
                    await settle();
                    const current = await geometry();
                    if (editing && width === 390) {
                        assert.ok(Math.abs(current.tools.bottom - 700) <= 1, 'Mobile actions stay at the visible bottom');
                    } else {
                        assert.ok(current.tools.top >= 8 && current.tools.bottom <= 700 - 8,
                            `${width}px/${editing}/${label}: tools stay visible: ${JSON.stringify(current)}`);
                        assert.ok(current.tools.bottom <= current.card.bottom + 1, 'The rail stays inside its own article');
                    }
                    assert.ok(Math.abs(current.tools.left - initialTools.x) < 1, 'Scrolling keeps the existing horizontal position');
                    assert.deepEqual(await card.locator('[data-post-inplace-body]').evaluate(body => ({text: body.textContent, width: body.getBoundingClientRect().width})), original,
                        'Floating tools never change the prose or its width');
                };
                await page.evaluate(() => scrollTo(0, 850));
                await check('middle');
                await page.evaluate(() => scrollTo(0, 1450));
                await check('further');
                await card.evaluate(card => scrollTo(0, card.getBoundingClientRect().bottom + scrollY - 320));
                await check('end');
                await card.evaluate(card => scrollTo(0, card.getBoundingClientRect().bottom + scrollY + 50));
                await settle();
                if (editing && width === 390) await check('past article');
                else assert.ok((await geometry()).tools.bottom < 0, 'Tools leave the viewport with their article');
                await page.evaluate(() => scrollTo(0, 850));
                await check('back');
            }
        } finally { await context.close(); }
    }
    console.log(`${browser.browserType().name()}: reading and desktop rails follow the article, mobile editing controls follow the viewport`);
}
