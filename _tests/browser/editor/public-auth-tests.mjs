import assert from 'node:assert/strict';
import {mkdir} from 'node:fs/promises';
import {join} from 'node:path';
import {pathToFileURL} from 'node:url';
import {chromium, firefox, webkit} from 'playwright';
import {createFixtureServer} from './server.mjs';

const returnPath = '/all/auth-example?view=full#comment-draft';
const draft = 'A comment drafted before signing in.';
const active = locator => locator.evaluate(element => element === document.activeElement);

async function assertLayout(dialog) {
    await dialog.evaluate(async element => {
        await new Promise(requestAnimationFrame);
        await Promise.all(element.getAnimations({subtree: true}).map(animation => animation.finished.catch(() => {})));
    });
    const layout = await dialog.evaluate(element => {
        const rect = node => node.getBoundingClientRect().toJSON();
        const methods = Array.from(element.querySelectorAll('.public-auth-method')).filter(node => node.getClientRects().length);
        const {offsetLeft, offsetTop, width, height} = window.visualViewport;
        return {
            dialog: rect(element), viewport: {left: offsetLeft, top: offsetTop, width, height},
            methods: methods.map(node => ({rect: rect(node), label: node.textContent.trim()})),
            close: rect(element.querySelector('[data-public-auth-close]')),
            rootFont: parseFloat(getComputedStyle(document.documentElement).fontSize),
            overflow: element.scrollWidth > element.clientWidth + 1,
        };
    });
    const leftGap = layout.dialog.left - layout.viewport.left;
    const rightGap = layout.viewport.left + layout.viewport.width - layout.dialog.right;
    assert.ok(leftGap >= 0 && rightGap >= 0 && Math.abs(leftGap - rightGap) <= 1,
        `The account window fits and is centered in the visible viewport (gaps ${leftGap}, ${rightGap})`);
    assert.ok(layout.dialog.top >= layout.viewport.top - 1 && layout.dialog.bottom <= layout.viewport.top + layout.viewport.height + 1,
        'The account window fits the visible height');
    assert.ok(layout.dialog.width <= 27 * layout.rootFont + 1, `The account window keeps the compact design width: ${JSON.stringify(layout)}`);
    assert.equal(layout.overflow, false, 'No horizontal scrolling inside the window');
    assert.ok(layout.close.width >= 44 && layout.close.height >= 44, 'Closing is reachable by touch');
    for (const [index, method] of layout.methods.entries()) {
        assert.ok(method.rect.height >= 44 && method.rect.width > 180, `${method.label}: a readable full-width row`);
        if (index) {
            const previous = layout.methods[index - 1].rect;
            assert.ok(method.rect.top >= previous.bottom + 3, 'Methods form one vertical list');
            assert.ok(Math.abs(method.rect.left - previous.left) < 1 && Math.abs(method.rect.width - previous.width) < 1,
                'All methods use the same left edge and width');
        }
    }
}

async function tapVisibleControl(page, control) {
    await control.scrollIntoViewIfNeeded();
    const {x, y} = await control.evaluate(element => {
        const rect = element.getBoundingClientRect();
        return {
            x: rect.left + rect.width / 2 - visualViewport.offsetLeft,
            y: rect.top + rect.height / 2 - visualViewport.offsetTop,
        };
    });
    await page.touchscreen.tap(x, y);
}

async function mobileViewportRegression(browser, origin) {
    const engine = browser.browserType().name();
    const page = await browser.newPage({viewport: {width: 393, height: 680}, hasTouch: true, isMobile: engine !== 'firefox'});
    try {
        await page.goto(`${origin}/public-auth.html?providers=all`);
        // An ordinary article with an unbreakable table cell can be wider than the phone.
        await page.locator('#content').evaluate(content => content.insertAdjacentHTML('afterbegin',
            '<article><table><caption>Results</caption><tr><td><nobr>' + '1234 '.repeat(14) + '</nobr></td></tr></table></article>'));
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth > visualViewport.width));
        await page.locator('#auth-open').tap();
        const dialog = page.getByRole('dialog');
        await assertLayout(dialog);
        if (engine === 'chromium') {
            const session = await page.context().newCDPSession(page);
            await session.send('Emulation.setPageScaleFactor', {pageScaleFactor: 1.25});
            await page.waitForFunction(() => visualViewport.scale > 1);
            await page.locator('article td').evaluate(cell => cell.scrollIntoView({block: 'nearest', inline: 'end', behavior: 'instant'}));
            await page.waitForFunction(() => visualViewport.offsetLeft > 0);
            await assertLayout(dialog);
        }
        await tapVisibleControl(page, dialog.getByRole('link', {name: 'Ссылка на почту', exact: true}));
        await assertLayout(dialog);
        await tapVisibleControl(page, dialog.getByRole('link', {name: 'Войти с паролем', exact: true}));
        await dialog.locator('[name="login"]').fill('reader');
        await page.setViewportSize({width: 320, height: 360});
        await assertLayout(dialog);
        await dialog.locator('[name="pass"]').fill('example');
        assert.equal(await dialog.locator('[name="login"]').inputValue(), 'reader');
        await tapVisibleControl(page, dialog.locator('[data-public-auth-close]'));
        await dialog.waitFor({state: 'hidden'});
    } finally { await page.close(); }
}

async function deferredFocusRegression(browser, origin) {
    const context = await browser.newContext();
    try {
        const page = await context.newPage();
        await page.goto(`${origin}/public-auth.html`);
        await page.evaluate(() => {
            window.authFocusFrames = [];
            window.requestAnimationFrame = callback => window.authFocusFrames.push(callback);
        });
        await page.locator('#comment-text').fill('A comment before choosing email.');
        await page.locator('.comment-submit').click();
        await page.locator('#public-auth-dialog').getByRole('link', {name: 'Ссылка на почту', exact: true}).click();
        const form = page.locator('[data-comment-email-form]');
        await form.locator('[name="comment_name"]').fill('Guest');
        await form.locator('[name="comment_email"]').focus();
        await page.evaluate(() => {
            for (const callback of window.authFocusFrames.splice(0)) callback(performance.now());
        });
        assert.equal(await active(form.locator('[name="comment_email"]')), true,
            'Deferred panel focus must respect a field the reader has already chosen');
        await form.locator('[name="comment_email"]').fill('guest@example.test');
        assert.equal(await form.locator('[name="comment_name"]').inputValue(), 'Guest');
        assert.equal(await form.locator('[name="comment_email"]').inputValue(), 'guest@example.test');
    } finally { await context.close(); }
}

async function compactCommentIdentityRegression(browser, origin) {
    const page = await browser.newPage({viewport: {width: 393, height: 680}, javaScriptEnabled: false, hasTouch: true});
    const user = 'Тестовый читатель';
    try {
        await page.goto(`${origin}/public-auth.html?user=${encodeURIComponent(user)}`);
        const identity = page.locator('.comment-public-auth');
        const logout = identity.getByRole('button', {name: 'Выйти', exact: true});
        for (const width of [320, 393, 1280]) {
            await page.setViewportSize({width, height: 680});
            const layout = await identity.evaluate(element => {
                const rect = node => node.getBoundingClientRect().toJSON();
                return {row: rect(element), copy: rect(element.querySelector('.comment-public-auth-copy')),
                    button: rect(element.querySelector('button'))};
            });
            assert.ok(layout.row.height <= Math.max(layout.copy.height, layout.button.height) + 1,
                `The signed-in identity and logout button fit on one compact line at ${width}px: ${JSON.stringify(layout)}`);
            assert.ok(layout.button.left >= layout.copy.right, 'The logout button follows the reader name');
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth), false);
        }
        assert.equal((await identity.locator('.comment-public-auth-copy').textContent()).trim(), `Вы: ${user}`);
        await page.setViewportSize({width: 320, height: 680});
        await identity.locator('strong').evaluate(element => { element.textContent = 'ОченьДлинноеИмяЧитателя'.repeat(5); });
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth), false,
            'Long names wrap within the available width');
        await logout.scrollIntoViewIfNeeded();
        const form = identity.locator('form');
        const csrf = await form.locator('[name="csrf_token"]').inputValue();
        assert.ok(csrf);
        await page.route('**/auth/logout', route => route.fulfill({contentType: 'text/html', body: 'Signed out'}));
        const request = page.waitForRequest(request => new URL(request.url()).pathname === '/auth/logout');
        await logout.press('Enter');
        const sent = await request;
        assert.equal(sent.method(), 'POST');
        const fields = new URLSearchParams(sent.postData());
        assert.equal(fields.get('csrf_token'), csrf);
        assert.equal(fields.get('return_path'), '/all/auth-example#add-comment');
    } finally { await page.close(); }
}

export async function runPublicAuthRegressions(browser, origin) {
    await compactCommentIdentityRegression(browser, origin);
    await mobileViewportRegression(browser, origin);
    await deferredFocusRegression(browser, origin);
    const commentContext = await browser.newContext({colorScheme: 'dark'});
    try {
        const page = await commentContext.newPage();
        await page.goto(`${origin}/public-auth.html`);
        const before = page.url();
        const authRequests = [];
        page.on('request', request => {
            if (new URL(request.url()).pathname === '/auth') authRequests.push(request.url());
        });
        await page.locator('#comment-text').fill('Unsaved comment before sign-in');
        assert.equal(await page.locator('.comment-public-auth').count(), 0);
        assert.equal(await page.locator('#comment-name').isVisible(), false);
        assert.equal(await page.locator('#comment-email').isVisible(), false);
        await page.locator('.comment-submit').click();
        await page.locator('#public-auth-dialog').waitFor({state: 'visible'});
        if (process.env.AUTH_TEST_SCREENSHOTS) {
            await mkdir(process.env.AUTH_TEST_SCREENSHOTS, {recursive: true});
            await page.locator('#public-auth-dialog').screenshot({path: join(process.env.AUTH_TEST_SCREENSHOTS, `comment-methods-${browser.browserType().name()}.png`)});
        }
        await page.waitForTimeout(150);
        assert.equal(page.url(), before, 'Comment sign-in opens the window without leaving the article');
        assert.deepEqual(authRequests, [], 'Partial navigation never fetches the standalone sign-in page');
        assert.equal(await page.locator('#comment-text').inputValue(), 'Unsaved comment before sign-in');
        const destination = new URL(await page.locator('#public-auth-dialog input[name="return_path"]').first().inputValue(), origin);
        assert.equal(destination.pathname, '/all/auth-example');
        assert.equal(destination.hash, '#add-comment');
        assert.ok(destination.searchParams.get('comment_send'));
        await page.keyboard.press('Escape');
        await page.reload();
        assert.equal(await page.locator('#comment-text').inputValue(), 'Unsaved comment before sign-in', 'A closed window and reload retain the draft');
        await page.context().addCookies([
            {name: 'comment_form_sent', value: 'another-article', url: origin},
            {name: 'comment_path_sent', value: encodeURIComponent('/another-article'), url: origin},
        ]);
        await page.reload();
        assert.equal(await page.locator('#comment-text').inputValue(), 'Unsaved comment before sign-in', 'Sending a comment on another article cannot erase this draft');
        await page.locator('.comment-submit').click();
        await page.locator('#public-auth-dialog').getByRole('link', {name: 'Ссылка на почту', exact: true}).click();
        const emailForm = page.locator('[data-comment-email-form]');
        assert.equal(await emailForm.isVisible(), true);
        await emailForm.locator('[name="comment_name"]').fill('Guest');
        await emailForm.locator('[name="comment_email"]').fill('guest@example.test');
        await page.keyboard.press('Escape');
        await page.locator('.comment-submit').click();
        await page.locator('#public-auth-dialog').getByRole('link', {name: 'Ссылка на почту', exact: true}).click();
        assert.equal(await emailForm.locator('[name="comment_name"]').inputValue(), 'Guest');
        assert.equal(await emailForm.locator('[name="comment_email"]').inputValue(), 'guest@example.test');
        if (process.env.AUTH_TEST_SCREENSHOTS) {
            await page.locator('#public-auth-dialog').screenshot({path: join(process.env.AUTH_TEST_SCREENSHOTS, `comment-email-${browser.browserType().name()}.png`)});
        }
        await page.route('**/all/auth-example', route => route.fulfill({contentType: 'text/html', body: 'Saved comment fixture'}));
        const sent = page.waitForRequest(request => request.method() === 'POST');
        const sentNavigation = page.waitForURL(url => url.pathname === '/all/auth-example', {waitUntil: 'domcontentloaded'});
        await emailForm.getByRole('button', {name: 'Получить ссылку', exact: true}).click();
        const payload = new URLSearchParams((await sent).postData());
        await sentNavigation;
        assert.equal(payload.get('text'), 'Unsaved comment before sign-in');
        assert.equal(payload.get('name'), 'Guest');
        assert.equal(payload.get('email'), 'guest@example.test');
        await page.goto(`${origin}/public-auth.html?providers=all`);
        assert.equal(await page.locator('#comment-text').inputValue(), 'Unsaved comment before sign-in');
        await page.locator('.comment-submit').click();
        await page.route(url => url.pathname === '/auth/oauth/vk', route => route.fulfill({contentType: 'text/html', body: 'Provider fixture'}));
        const providerRequest = page.waitForRequest(request => new URL(request.url()).pathname === '/auth/oauth/vk');
        const providerNavigation = page.waitForURL(url => url.pathname === '/auth/oauth/vk', {waitUntil: 'domcontentloaded'});
        await page.locator('#public-auth-dialog').getByRole('button', {name: 'VK ID', exact: true}).click();
        const providerPost = await providerRequest;
        const providerUrl = new URL(providerPost.url());
        await providerNavigation;
        assert.equal(providerPost.method(), 'POST');
        assert.equal(providerUrl.search, '', 'Return paths do not create extra provider URLs');
        const providerFields = new URLSearchParams(providerPost.postData());
        assert.equal(providerFields.get('auth_token'), 'auth-fixture-token');
        assert.ok(new URL(providerFields.get('return_path'), origin).searchParams.get('comment_send'));
        assert.equal(await page.evaluate(() => !!sessionStorage.getItem('register_comment_send')), true);
        await page.goto(`${origin}/public-auth.html?providers=all`);
        assert.equal(await page.locator('#comment-text').inputValue(), 'Unsaved comment before sign-in', 'An unsuccessful provider trip retains the comment');
        await page.locator('#auth-open').click();
        await page.locator('#public-auth-dialog').getByRole('link', {name: 'Ссылка на почту', exact: true}).click();
        assert.equal(await page.locator('.public-auth-email-form').isVisible(), true, 'Ordinary sign-in keeps its own purpose and form');
    } finally { await commentContext.close(); }

    const queryContext = await browser.newContext();
    try {
        const page = await queryContext.newPage();
        let article = 'first-article';
        await page.route('**/public-auth.html?article=*', async route => {
            const response = await route.fetch();
            await route.fulfill({response, body: (await response.text()).replace('action="/all/auth-example"', `action="/index.php?/${article}"`)});
        });
        await page.goto(`${origin}/public-auth.html?article=${article}`);
        await page.locator('#comment-text').fill('First article draft');
        article = 'second-article';
        await page.goto(`${origin}/public-auth.html?article=${article}`);
        assert.equal(await page.locator('#comment-text').inputValue(), '', 'Query-based article URLs keep distinct drafts');
        await page.locator('#comment-text').fill('Second article draft');
        article = 'first-article';
        await page.goto(`${origin}/public-auth.html?article=${article}`);
        assert.equal(await page.locator('#comment-text').inputValue(), 'First article draft');
    } finally { await queryContext.close(); }

    const blockedContext = await browser.newContext();
    try {
        await blockedContext.addInitScript(() => {
            for (const kind of ['localStorage', 'sessionStorage']) Object.defineProperty(window, kind, {get() { throw new Error('Unavailable'); }});
        });
        const page = await blockedContext.newPage();
        await page.goto(`${origin}/public-auth.html?providers=all`);
        await page.locator('#comment-text').fill('Live draft without storage');
        await page.locator('.comment-submit').click();
        let left = false;
        page.on('request', request => { if (new URL(request.url()).pathname === '/auth/oauth/vk') left = true; });
        await page.locator('#public-auth-dialog').getByRole('button', {name: 'VK ID', exact: true}).click();
        await page.locator('.public-auth-status.is-error').waitFor({state: 'visible'});
        assert.equal(left, false, 'A provider trip cannot discard a draft when both storage backends are unavailable');
        assert.equal(await page.locator('#comment-text').inputValue(), 'Live draft without storage');
    } finally { await blockedContext.close(); }
    const cases = [
        {width: 1280, colorScheme: 'dark', providers: 'yandex', email: '1'},
        {width: 320, colorScheme: 'light', providers: 'all', email: '1', hasTouch: true},
        {width: 390, colorScheme: 'dark', providers: 'yandex', email: '0', hasTouch: true},
        {width: 1280, colorScheme: 'light', providers: 'none', email: '1', reducedMotion: 'reduce'},
        {width: 320, colorScheme: 'dark', providers: 'none', email: '0'},
    ];
    for (const test of cases) {
        const context = await browser.newContext({viewport: {width: test.width, height: 820},
            colorScheme: test.colorScheme, hasTouch: test.hasTouch || false, reducedMotion: test.reducedMotion || 'no-preference'});
        const page = await context.newPage();
        page.setDefaultTimeout(10000);
        const errors = [];
        page.on('pageerror', error => errors.push(String(error)));
        const query = new URLSearchParams({providers: test.providers, email: test.email});
        try {
            await page.goto(`${origin}/public-auth.html?${query}`);
            const dialog = page.locator('#public-auth-dialog');
            const open = page.locator('#auth-open');
            const methods = dialog.locator('[data-public-auth-mode-panel="methods"]');
            const emailForm = dialog.locator('.public-auth-email-form');
            const passwordForm = dialog.locator('.public-auth-password-form');
            const back = dialog.getByRole('link', {name: 'К способам входа', exact: true});
            const passwordOnly = test.providers === 'none' && test.email === '0';
            await open.click();
            await dialog.waitFor({state: 'visible'});
            await assertLayout(dialog);
            if (process.env.AUTH_TEST_SCREENSHOTS) {
                await mkdir(process.env.AUTH_TEST_SCREENSHOTS, {recursive: true});
                await dialog.screenshot({path: join(process.env.AUTH_TEST_SCREENSHOTS, `methods-${browser.browserType().name()}-${test.width}-${test.providers}.png`)});
            }
            if (passwordOnly) {
                assert.equal(await methods.count(), 0, 'One available method opens directly');
                assert.equal(await passwordForm.isVisible(), true);
                assert.equal(await back.count(), 0);
            } else {
                assert.equal(await emailForm.isVisible(), false, 'Email opens after choosing its method');
                assert.equal(await passwordForm.isVisible(), false, 'Password opens after choosing its method');
                const expected = 1 + Number(test.email === '1') + (test.providers === 'all' ? 4 : test.providers === 'yandex' ? 1 : 0);
                assert.equal(await methods.locator('.public-auth-method').count(), expected, 'Only configured methods appear');
                if (test.email === '1') {
                    await dialog.getByRole('link', {name: 'Ссылка на почту', exact: true}).click();
                    const email = emailForm.getByRole('textbox', {name: 'Электронная почта', exact: true});
                    await page.waitForFunction(() => document.activeElement?.name === 'email');
                    for (const address of ['', 'invalid-address']) {
                        await email.fill(address);
                        await dialog.getByRole('link', {name: 'Войти с паролем', exact: true}).click();
                        assert.equal(await passwordForm.isVisible(), true,
                            'One click switches methods even when the focused email is empty or invalid');
                        await dialog.getByRole('link', {name: 'Получить ссылку вместо пароля', exact: true}).click();
                        assert.equal(await email.inputValue(), address);
                    }
                    await email.fill('');
                    assert.equal(await emailForm.getByRole('button', {name: 'Получить ссылку', exact: true}).isEnabled(), true,
                        'The main action remains legible and allows validation of an empty address');
                    await emailForm.getByRole('button', {name: 'Получить ссылку', exact: true}).click();
                    assert.equal(await emailForm.locator('[data-public-auth-email-error]').isVisible(), true);
                    await email.fill('reader@example.test');
                    await back.click();
                    await page.waitForFunction(() => document.activeElement?.dataset.publicAuthModeOpen === 'email');
                    assert.equal(await methods.isVisible(), true);
                    await dialog.getByRole('link', {name: 'Ссылка на почту', exact: true}).press('Enter');
                    assert.equal(await email.inputValue(), 'reader@example.test', 'Returning to email retains the address');
                    await dialog.getByRole('link', {name: 'Войти с паролем', exact: true}).click();
                    assert.equal(await passwordForm.isVisible(), true, 'The secondary link opens the password form');
                    await dialog.getByRole('link', {name: 'Получить ссылку вместо пароля', exact: true}).click();
                    assert.equal(await email.inputValue(), 'reader@example.test', 'Switching forms retains the email address');
                    await back.click();
                }
                await dialog.getByRole('link', {name: 'Логин и пароль', exact: true}).click();
            }

            const closePosition = await dialog.locator('[data-public-auth-close]').boundingBox();
            const login = passwordForm.getByRole('textbox', {name: 'Логин', exact: true});
            await page.waitForFunction(() => document.activeElement?.name === 'login');
            await login.fill('test-user');
            await passwordForm.locator('[name="pass"]').fill('test-password');
            const remember = passwordForm.locator('[name="remember_me"]');
            assert.equal(await remember.isChecked(), true, 'The existing session choice is retained');
            await dialog.getByRole('button', {name: 'Показать пароль', exact: true}).click();
            assert.equal(await passwordForm.locator('[name="pass"]').getAttribute('type'), 'text');
            await dialog.getByRole('button', {name: 'Скрыть пароль', exact: true}).click();
            assert.equal(await passwordForm.locator('[name="pass"]').getAttribute('type'), 'password');
            if (!passwordOnly) {
                await back.click();
                const closedPosition = await dialog.locator('[data-public-auth-close]').boundingBox();
                assert.ok(Math.abs(closePosition.x - closedPosition.x) <= 0.5 && Math.abs(closePosition.y - closedPosition.y) <= 0.5,
                    'The close control does not jump between screens');
                await dialog.getByRole('link', {name: 'Логин и пароль', exact: true}).click();
                assert.equal(await login.inputValue(), 'test-user');
                assert.equal(await passwordForm.locator('[name="pass"]').inputValue(), 'test-password');
            }

            let submitted;
            await page.route('**/auth/password', async route => {
                submitted = route.request().postData();
                await route.fulfill({status: 401, contentType: 'application/json', body: JSON.stringify({success: false, message: 'Тестовая ошибка входа'})});
            });
            await passwordForm.locator('[name="pass"]').press('Enter');
            await dialog.locator('.public-auth-status.is-error').waitFor({state: 'visible'});
            assert.equal(await login.inputValue(), 'test-user', 'A failed login preserves input');
            for (const value of ['test-user', 'test-password', 'auth-fixture-token', returnPath]) assert.ok(submitted.includes(value),
                'The request retains credentials, CSRF token and the return destination');
            assert.equal(await active(login), true);
            await page.keyboard.press('Escape');
            await dialog.waitFor({state: 'hidden'});
            await page.waitForFunction(() => document.querySelector('#public-auth-dialog [name="pass"]').value === '');
            assert.equal(await active(open), true, 'Escape restores focus to the opener');
            assert.equal(await page.locator('#auth-draft').inputValue(), draft, 'Account navigation never changes the comment draft');

            await open.click();
            if (!passwordOnly && test.email === '1') {
                await dialog.getByRole('link', {name: 'Ссылка на почту', exact: true}).click();
                assert.equal(await emailForm.locator('[name="email"]').inputValue(), 'reader@example.test');
                let sent;
                await page.route('**/auth/email', async route => {
                    sent = route.request().postData();
                    await route.fulfill({status: 503, contentType: 'application/json', body: JSON.stringify({success: false, message: 'Тестовая ошибка отправки'})});
                });
                await emailForm.locator('[name="email"]').press('Enter');
                await dialog.locator('.public-auth-status.is-error').waitFor({state: 'visible'});
                assert.equal(await emailForm.locator('[name="email"]').inputValue(), 'reader@example.test');
                for (const value of ['reader@example.test', 'auth-fixture-token', returnPath]) assert.ok(sent.includes(value));
                assert.equal(await emailForm.getByRole('button', {name: 'Получить ссылку', exact: true}).isEnabled(), true);
            }
            if (process.env.AUTH_TEST_SCREENSHOTS) {
                await mkdir(process.env.AUTH_TEST_SCREENSHOTS, {recursive: true});
                await dialog.screenshot({path: join(process.env.AUTH_TEST_SCREENSHOTS, `${browser.browserType().name()}-${test.width}-${test.colorScheme}-${test.providers}.png`)});
            }
            assert.deepEqual(errors, []);
        } finally { await context.close(); }
    }

    const context = await browser.newContext();
    try {
        const page = await context.newPage();
        for (const [provider, label] of [['yandex', 'Яндекс'], ['vk', 'VK ID'], ['mail_ru', 'Mail.ru'], ['ok_ru', 'Одноклассники']]) {
            await page.goto(`${origin}/public-auth.html?providers=all`);
            await page.locator('#auth-open').click();
            await page.route(url => url.pathname === `/auth/oauth/${provider}`, route => route.fulfill({contentType: 'text/html', body: '<p>Local authorization endpoint</p>'}), {times: 1});
            const request = page.waitForRequest(request => new URL(request.url()).pathname === `/auth/oauth/${provider}`);
            await page.locator('#public-auth-dialog').getByRole('button', {name: label, exact: true}).click();
            const actual = await request;
            await page.waitForURL(`${origin}/auth/oauth/${provider}`);
            assert.equal(actual.method(), 'POST', 'A provider starts directly with the existing protected POST');
            assert.equal(new URL(actual.url()).search, '', 'The provider action is independent of the return path');
            const fields = new URLSearchParams(actual.postData());
            assert.equal(fields.get('return_path'), returnPath);
            assert.equal(fields.get('auth_token'), 'auth-fixture-token');
        }
    } finally { await context.close(); }

    const native = await browser.newContext({javaScriptEnabled: false});
    try {
        // Match guest-comment E2E: test native forms independently of the site's
        // cross-document snapshot animation, whose timing blocks automated clicks.
        await native.route('**/site.css', async route => {
            const response = await route.fetch();
            await route.fulfill({response, body: await response.text() + '\n@view-transition { navigation: none; }'});
        });
        const page = await native.newPage();
        await page.goto(`${origin}/auth?providers=all`);
        const panel = page.locator('.public-auth-panel');
        assert.ok((await panel.boundingBox()).width <= 433,
            'The standalone sign-in panel stays compact inside the normal content container');
        await panel.getByRole('link', {name: 'Логин и пароль', exact: true}).click();
        await page.waitForURL(url => url.searchParams.get('mode') === 'password');
        assert.equal(await panel.locator('.public-auth-password-form').isVisible(), true);
        await panel.getByRole('link', {name: 'К способам входа', exact: true}).click();
        await page.waitForURL(url => !url.searchParams.has('mode'));
        await panel.getByRole('link', {name: 'Ссылка на почту', exact: true}).click();
        await page.waitForURL(url => url.searchParams.get('mode') === 'email');
        assert.equal(await panel.locator('.public-auth-email-form').isVisible(), true);
        assert.equal(await panel.locator('.public-auth-email-form [name="return_path"]').inputValue(), returnPath);
        await panel.getByRole('link', {name: 'К способам входа', exact: true}).click();
        await page.waitForURL(url => !url.searchParams.has('mode'));
        await page.route(url => url.pathname === '/auth/oauth/vk', route => route.fulfill({contentType: 'text/html', body: 'Native provider accepted'}));
        const nativePost = page.waitForRequest(request => new URL(request.url()).pathname === '/auth/oauth/vk');
        await panel.getByRole('button', {name: 'VK ID', exact: true}).click();
        const submitted = await nativePost;
        assert.equal(submitted.method(), 'POST');
        assert.equal(new URL(submitted.url()).search, '');
        const nativeFields = new URLSearchParams(submitted.postData());
        assert.equal(nativeFields.get('return_path'), returnPath, 'A native provider form retains the return path without JavaScript');
        assert.equal(nativeFields.get('auth_token'), 'auth-fixture-token');
        await page.goto(`${origin}/auth?providers=none&email=0&mode=email`);
        assert.equal(await panel.locator('.public-auth-email-form').count(), 0);
        assert.equal(await panel.locator('.public-auth-password-form').isVisible(), true, 'A disabled method cannot be selected by URL');
    } finally { await native.close(); }
    console.log(`${browser.browserType().name()}: account method list, native forms, focus, retained input, errors, provider POST and no-JavaScript navigation`);
}

if (import.meta.url === pathToFileURL(process.argv[1] || '').href) {
    const server = createFixtureServer();
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    try {
        for (const engine of [chromium, firefox, webkit].filter(engine => !process.env.EDITOR_TEST_BROWSER || engine.name() === process.env.EDITOR_TEST_BROWSER)) {
            const browser = await engine.launch();
            try { await runPublicAuthRegressions(browser, `http://127.0.0.1:${server.address().port}`); }
            finally { await browser.close(); }
        }
    } finally { await new Promise(resolve => server.close(resolve)); }
}
