import assert from 'node:assert/strict';
import {chromium, firefox, webkit} from 'playwright';
import {spawn, execFileSync} from 'node:child_process';
import {mkdtemp, readFile, writeFile, unlink} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {resolve, dirname, relative} from 'node:path';
import {fileURLToPath} from 'node:url';
import {createServer} from 'node:net';

const directory = dirname(fileURLToPath(import.meta.url));
const sourceRoot = resolve(directory, '../../..');
const root = resolve(process.env.REGISTER_E2E_ROOT || sourceRoot);
const scratch = await mkdtemp(resolve(tmpdir(), 'register-guest-comment-e2e-'));
const id = scratch.split('-').at(-1);
const config = resolve(root, `config.e2e-${id}.php`);
const php = process.env.PHP_BIN || 'php';
const reservation = createServer();
await new Promise(done => reservation.listen(0, '127.0.0.1', done));
const port = reservation.address().port;
await new Promise(done => reservation.close(done));
const origin = `http://127.0.0.1:${port}`;
const article = origin + '/guest-comment-fixture';
const parentName = 'Р\u2de4 З\u2de3';
const mailLog = resolve(scratch, 'mail.jsonl');
const dbFile = resolve(scratch, 'site.sqlite');
const settings = resolve(scratch, 'settings.json');
const cached = process.env.REGISTER_E2E_CACHE === '1';
await writeFile(settings, JSON.stringify({scratch, id, config, origin, root, database: relative(root, dbFile), enable_cache: cached}));
const database = (sql, parameters = []) => JSON.parse(execFileSync(php, ['-r',
    '$db = new PDO("sqlite:" . $argv[1]); $s = $db->prepare($argv[2]); $s->execute(json_decode($argv[3], true)); echo json_encode($s->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);',
    dbFile, sql, JSON.stringify(parameters)], {encoding: 'utf8'}));
let server;
let serverLog = '';
let serverError;

async function prepareCommentForm(page, javaScriptEnabled) {
    if (javaScriptEnabled) {
        // The observer can replace the placeholder while Playwright waits
        // for its position to stabilize. Look up and scroll it in one task.
        await page.evaluate(() => document.querySelector('[data-comment-form-deferred]')?.scrollIntoView());
        await page.locator('#comment-form .comment-editor-surface').waitFor({state: 'visible'});
        return;
    }
    const link = page.locator('[data-comment-form-load]');
    if (await link.count()) await Promise.all([page.waitForNavigation(), link.click()]);
}

async function runReplyJourney(browser, javaScriptEnabled) {
    console.log(`Checking reply E2E ${browser.browserType().name()}-${javaScriptEnabled ? 'js' : 'no-js'}`);
    const context = await browser.newContext({javaScriptEnabled, reducedMotion: 'reduce'});
    // Exclude cross-document animation timing from the no-JS form checks,
    // just as in the guest submission journey below.
    await context.route('**/*', async route => {
        if (route.request().resourceType() !== 'stylesheet') return route.continue();
        const response = await route.fetch();
        await route.fulfill({response, body: await response.text() + '\n@view-transition { navigation: none; }'});
    });
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const parent = database('SELECT id FROM comments WHERE nick=?', [parentName])[0].id;
    const count = () => database('SELECT COUNT(*) AS count FROM comments')[0].count;
    const before = count();
    try {
        await page.goto(article);
        await prepareCommentForm(page, javaScriptEnabled);
        const reply = page.locator(`button.comment-reply[data-reply-comment="${parent}"]`);
        const item = page.locator(`article[data-comment-id="${parent}"]`);
        const name = item.locator(':scope > .comment-meta .comment-name');
        const date = item.locator(':scope > .comment-meta .comment-permalink');
        assert.equal(await name.textContent(), parentName);
        assert.equal(await item.locator(':scope > .comment-userpic').innerText(), parentName.replace(' ', ''));
        assert.equal(await reply.getAttribute('data-reply-name'), parentName);
        // Poll from Node so a disabled page's script queue cannot stall the font check.
        const fontLoaded = () => name.evaluate(el => {
            const family = getComputedStyle(el.firstElementChild || el).fontFamily;
            return family.includes('Noto Sans Cyrillic') && Array.from(document.fonts).some(font =>
                font.family.includes('Noto Sans Cyrillic') && font.status === 'loaded');
        });
        const deadline = Date.now() + 5000;
        while (!await fontLoaded()) {
            assert.ok(Date.now() < deadline, 'A font supporting combining Cyrillic letters is available');
            await new Promise(resolve => setTimeout(resolve, 50));
        }
        if (javaScriptEnabled) {
            // Simulate ink spilling outside a glyph's advance once per engine.
            const cleanDate = await date.screenshot();
            await name.evaluate(el => { el.style.textShadow = '3em 0 red'; });
            assert.ok(cleanDate.equals(await date.screenshot()), 'Nickname ink must not paint over the permalink');
            await name.evaluate(el => { el.style.removeProperty('text-shadow'); });
        }
        assert.equal(await page.locator('a.comment-reply').count(), 0);
        assert.equal(await reply.getAttribute('type'), 'submit');
        assert.equal(await reply.evaluate(button => getComputedStyle(button).minHeight), '0px', 'Reply is a compact text action');
        if (javaScriptEnabled) {
            await page.locator('#comment-form .comment-editor-surface').fill('Preserved reply draft');
            await reply.click();
            assert.equal(await page.locator('#comment-form .comment-editor-surface').textContent(), 'Preserved reply draft');
        } else {
            await Promise.all([page.waitForNavigation(), reply.click()]);
        }
        assert.equal(await page.locator('.comment-reply-target').textContent(), parentName);
        assert.equal(await page.locator('.comment-parent-id').inputValue(), String(parent));
        assert.equal(new URL(page.url()).search, '', 'Reply selection never creates query URLs');
        assert.equal(count(), before, 'Selecting a reply is read-only');
        const cancel = page.locator('.comment-reply-cancel');
        if (javaScriptEnabled) {
            await page.reload();
            await prepareCommentForm(page, javaScriptEnabled);
            assert.equal(await page.locator('.comment-parent-id').inputValue(), String(parent), 'Selecting a reply persists even without another keystroke');
            await cancel.click();
            await page.reload();
            await prepareCommentForm(page, javaScriptEnabled);
            assert.equal(await page.locator('#comment-form .comment-editor-surface').textContent(), 'Preserved reply draft');
        } else {
            await Promise.all([page.waitForNavigation(), cancel.click()]);
        }
        assert.equal(await page.locator('.comment-parent-id').inputValue(), '');
        const old = await context.request.get(article + '?reply_to=' + parent);
        assert.equal(old.status(), 404);
        assert.equal(await old.text(), '404 Not Found');
        assert.match(old.headers()['content-type'], /^text\/plain/);
        const head = await context.request.head(article + '?reply_name=Reader');
        assert.equal(head.status(), 404);
        assert.equal(await head.text(), '');
        console.log(`Reply E2E ${browser.browserType().name()}-${javaScriptEnabled ? 'js' : 'no-js'}: button, addressee, cancellation, no query URL and old URL 404`);
    } finally { await context.close(); }
}

async function confirmationUrl() {
    const messages = (await readFile(mailLog, 'utf8')).trim().split('\n').map(line => JSON.parse(line));
    const mime = messages.at(-1).replace(/=\r?\n/g, '').replace(/=([A-Fa-f0-9]{2})/g, (_, hex) => String.fromCharCode(parseInt(hex, 16)));
    const match = mime.match(/https?:\/\/[^\s<>]+\/auth\/email\/callback\?token=[A-Za-z0-9_-]+&draft=(?:[a-f0-9]{32}){1,2}/u);
    assert.ok(match, 'The real captured confirmation email contains a link and recovery reference');
    return match[0];
}

async function returnToArticle(page, javaScriptEnabled) {
    // Partial navigation starts an immediate comment refresh. Let that real
    // request finish before the test navigates away again in WebKit.
    const refresh = javaScriptEnabled && page.context().browser().browserType() === webkit
        ? page.waitForResponse(response => new URL(response.url()).pathname === '/_live')
        : null;
    const [response] = await Promise.all([
        refresh,
        page.waitForURL(article),
        page.getByRole('link', {name: 'Return to the article', exact: true}).click(),
    ]);
    if (response) {
        assert.equal(response.status(), 200);
        assert.equal(await response.finished(), null);
    }
}

async function runGuestJourney(browser, javaScriptEnabled) {
    // Each guest journey is independent; rapid loopback tests must not hit the shared IP limit.
    database('DELETE FROM spam_rate_events');
    const context = await browser.newContext({javaScriptEnabled, reducedMotion: 'reduce'});
    // Native cross-document transitions still run with JavaScript disabled and
    // can swallow the next automated click. This suite tests forms and recovery,
    // not animation timing; keep real styles and disable only that animation.
    await context.route('**/*', async route => {
        if (route.request().resourceType() !== 'stylesheet') return route.continue();
        const response = await route.fetch();
        await route.fulfill({response, body: await response.text() + '\n@view-transition { navigation: none; }'});
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(String(error)));
    page.setDefaultTimeout(15000);
    const label = `${browser.browserType().name()}-${javaScriptEnabled ? 'js' : 'no-js'}`;
    console.log(`Checking guest comment E2E ${label}`);
    const email = label + '@examplw.test';
    const correctedEmail = label + '@example.test';
    const text = 'First paragraph. ' + 'Long guest comment text must remain available. '.repeat(90) + 'Last paragraph.';
    const storedDraft = () => database('SELECT comment_text FROM auth_magic_links WHERE email=?', [email])[0].comment_text;
    try {
        await page.goto(article);
        await prepareCommentForm(page, javaScriptEnabled);
        if (!javaScriptEnabled) assert.equal(await page.locator('.comment-editor-surface').isVisible(), false);
        const form = page.locator('#comment-form');
        const editor = page.locator(javaScriptEnabled ? '#comment-form .comment-editor-surface' : '#comment-form .comment-editor-source');
        await editor.fill(text);
        let submit = form.locator('.comment-submit');
        if (javaScriptEnabled) {
            assert.equal(await page.locator('.comment-public-auth').count(), 0);
            assert.equal(await page.locator('#comment-name').isVisible(), false);
            await submit.click();
            await page.locator('#public-auth-dialog').waitFor({state: 'visible'});
            await page.keyboard.press('Escape');
            await page.reload();
            await prepareCommentForm(page, javaScriptEnabled);
            assert.equal((await editor.textContent() || await editor.inputValue()).replace(/\s+/g, ' ').trim(), text);
            await submit.click();
            await page.locator('#public-auth-dialog .public-auth-method[data-public-auth-mode-open="email"]').click();
            const identity = page.locator('[data-comment-email-form]');
            await identity.locator('[name="comment_name"]').fill('Guest ' + label);
            await identity.getByRole('button').click();
            assert.equal(await identity.isVisible(), true, 'An empty email keeps the saved comment and identity form');
            await identity.locator('[name="comment_email"]').fill(email);
            submit = identity.getByRole('button');
        } else {
            await page.locator('#comment-name').fill('Guest ' + label);
            // Native fallback preserves the draft on an omitted email as well.
            await Promise.all([page.waitForNavigation(), submit.click()]);
            assert.equal((await editor.textContent() || await editor.inputValue()).replace(/\s+/g, ' ').trim(), text);
            await page.locator('#comment-email').fill(email);
        }
        const storageKey = javaScriptEnabled ? 'comment_text_' + await form.locator('.comment-form-id').inputValue() : null;
        const invalidFields = await form.evaluate(form => Array.from(form.elements).filter(element => element.willValidate && !element.validity.valid)
            .map(element => ({name: element.name, type: element.type, message: element.validationMessage, length: element.value.length})));
        assert.deepEqual(invalidFields, [], 'Native form constraints allow the corrected guest submission');
        await Promise.all([page.waitForNavigation(), submit.click()]);
        const waitingUrl = page.url();
        const firstLink = await confirmationUrl();
        const originalHtml = storedDraft();
        assert.equal((await page.locator('.pending-comment-preview').textContent()).replace(/\s+/g, ' ').trim(), text);
        assert.equal(await page.locator('.pending-comment-email-form [name="email"]').inputValue(), email);
        if (javaScriptEnabled) {
            await page.screenshot({path: resolve(scratch, `waiting-${label}.png`)});
            await page.setViewportSize({width: 390, height: 844});
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'The pending comment and form fit on a phone');
            await page.screenshot({path: resolve(scratch, `waiting-mobile-${label}.png`)});
            await page.setViewportSize({width: 1280, height: 720});
        }
        await page.reload();
        assert.equal((await page.locator('.pending-comment-preview').textContent()).replace(/\s+/g, ' ').trim(), text);
        if (javaScriptEnabled) {
            await returnToArticle(page, javaScriptEnabled);
            assert.equal((await editor.textContent()).replace(/\s+/g, ' ').trim(), text,
                'Partial navigation restores the visible rich editor, not just its hidden textarea');
            await page.goto(waitingUrl);
        }

        // An old expired auth challenge must be cleaned up, but not its pending comment.
        database('UPDATE auth_magic_links SET expires_at=1 WHERE email=?', [email]);
        const expired = await page.goto(firstLink);
        assert.equal(expired.status(), 410);
        assert.equal((await page.locator('.pending-comment-preview').textContent()).replace(/\s+/g, ' ').trim(), text);
        await page.locator('.pending-comment-email-form [name="email"]').fill(correctedEmail);
        await Promise.all([page.waitForNavigation(), page.locator('.pending-comment-email-form button[type="submit"]').click()]);
        const correctedLink = await confirmationUrl();
        assert.notEqual(correctedLink, firstLink);
        assert.equal(await page.locator('.pending-comment-email-form [name="email"]').inputValue(), correctedEmail);
        assert.equal(database('SELECT comment_text FROM auth_magic_links WHERE email=?', [correctedEmail])[0].comment_text, originalHtml);
        const stranger = await browser.newContext({javaScriptEnabled: false});
        try {
            const otherPage = await stranger.newPage();
            assert.equal((await otherPage.goto(waitingUrl)).status(), 404);
            assert.equal(await otherPage.locator('.pending-comment-preview').count(), 0,
                'The recovery URL alone cannot expose the comment or email to another browser');
        } finally { await stranger.close(); }
        assert.equal((await page.goto(firstLink)).status(), 410, 'The old address cannot confirm the comment after correction');
        assert.equal(database('SELECT COUNT(*) AS count FROM comments WHERE email=?', [correctedEmail])[0].count, 0);
        assert.equal((await page.goto(correctedLink)).status(), 200);
        assert.equal(await page.locator('p[role="status"]').textContent(), 'Your comment is confirmed and awaiting moderation.');
        const comments = database('SELECT text, shown FROM comments WHERE email=?', [correctedEmail]);
        assert.equal(comments.length, 1);
        assert.equal(comments[0].text, originalHtml, 'Confirmation stores every character of the original sanitized HTML');
        assert.equal(comments[0].shown, 0, 'A new guest is still held for normal moderation');
        await returnToArticle(page, javaScriptEnabled);
        if (javaScriptEnabled) {
            await prepareCommentForm(page, true);
            await page.waitForFunction(key => localStorage.getItem(key) === null, storageKey);
            assert.equal(await page.evaluate(key => localStorage.getItem(key), storageKey), null,
                'Only confirmed submission clears the browser draft');
            assert.equal(await page.locator('#comment-form .comment-editor-surface').textContent(), '');
        }
        assert.equal((await page.goto(correctedLink)).status(), 200);
        assert.equal(await page.locator('p[role="status"]').textContent(), 'Your comment has already been confirmed.');
        const returningStranger = await browser.newContext({javaScriptEnabled: false});
        try {
            const otherPage = await returningStranger.newPage();
            assert.equal((await otherPage.goto(correctedLink)).status(), 200);
            assert.equal(await otherPage.locator('p[role="status"]').textContent(), 'Your comment has already been confirmed.');
            assert.equal(await otherPage.locator('.public-auth-user-menu').count(), 0, 'A used confirmation token does not sign in another browser');
            assert.equal((await otherPage.locator('body').textContent()).includes(correctedEmail), false);
            assert.equal((await otherPage.locator('body').textContent()).includes(text), false);
        } finally { await returningStranger.close(); }
        assert.equal(database('SELECT COUNT(*) AS count FROM comments WHERE email=?', [correctedEmail])[0].count, 1,
            'Reopening the same email cannot create a duplicate comment');
        assert.deepEqual(errors, []);
        console.log(`Guest comment E2E ${label}: long text, missing/typo email, reload, expiry, correction, browser ownership, exact confirmation and no duplicates`);
    } catch (error) {
        await page.screenshot({path: resolve(scratch, `failed-${label}.png`)});
        console.error(label, await page.locator('#comment-form').evaluateAll(forms => forms.map(form => ({
            invalid: Array.from(form.elements).filter(element => element.willValidate && !element.validity.valid)
                .map(element => ({name: element.name, type: element.type, message: element.validationMessage})),
            action: form.action, method: form.method,
        }))));
        console.error('Screenshot:', resolve(scratch, `failed-${label}.png`));
        throw error;
    } finally { await context.close(); }
}

async function confirmWhileWritingAnotherComment(browser) {
    database('DELETE FROM spam_rate_events');
    const context = await browser.newContext({reducedMotion: 'reduce'});
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const email = 'new-draft-' + browser.browserType().name() + '@example.test';
    const newText = 'Unsent reply after requesting a link';
    try {
        await page.goto(article);
        await prepareCommentForm(page, true);
        const editor = page.locator('#comment-form .comment-editor-surface');
        await editor.fill('First comment awaiting confirmation');
        await page.locator('.comment-submit').click();
        await page.locator('#public-auth-dialog .public-auth-method[data-public-auth-mode-open="email"]').click();
        const identity = page.locator('[data-comment-email-form]');
        await identity.locator('[name="comment_name"]').fill('Guest writer');
        await identity.locator('[name="comment_email"]').fill(email);
        await Promise.all([page.waitForNavigation(), identity.getByRole('button').click()]);
        const link = await confirmationUrl();
        await page.goto(article);
        await prepareCommentForm(page, true);
        await editor.fill(newText);
        await page.reload();
        await prepareCommentForm(page, true);
        assert.equal(await editor.textContent(), newText);
        assert.equal((await page.goto(link)).status(), 200);
        await page.goto(article);
        await prepareCommentForm(page, true);
        await page.reload();
        await prepareCommentForm(page, true);
        assert.equal(await editor.textContent(), newText, 'An older confirmation must keep the new comment');
        const posted = database('SELECT text FROM comments WHERE email=?', [email]);
        assert.equal(posted.length, 1);
        assert.ok(posted[0].text.includes('First comment'));
        const copies = await page.evaluate(key => [localStorage, sessionStorage].map(
            storage => JSON.parse(storage.getItem('register_comment_draft:' + key))?.text,
        ), new URL(article).pathname);
        assert.ok(copies.every(text => text?.includes(newText)), 'Both draft copies survive the earlier confirmation');
        console.log('Guest comment E2E ' + browser.browserType().name() + ': preserved a newer draft on the same page');
    } finally { await context.close(); }
}

async function runPasswordCommentJourney(browser, concurrent = false) {
    database('DELETE FROM spam_rate_events');
    const context = await browser.newContext({reducedMotion: 'reduce'});
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const text = (concurrent ? 'Confirmed reply ' : 'Comment after password sign-in ') + browser.browserType().name();
    const otherText = 'Unsent text in another tab ' + browser.browserType().name();
    const other = concurrent ? await context.newPage() : null;
    try {
        await page.goto(article);
        await prepareCommentForm(page, true);
        if (other) {
            await other.goto(article);
            await prepareCommentForm(other, true);
        }
        const reply = page.locator('.comment-reply-form button').first();
        const parent = await reply.getAttribute('value');
        await reply.click();
        await page.locator('#comment-form .comment-editor-surface').fill(text);
        await page.locator('.comment-submit').click();
        const dialog = page.locator('#public-auth-dialog');
        await dialog.getByRole('link', {name: 'Login and password', exact: true}).click();
        const password = dialog.locator('.public-auth-password-form');
        await password.locator('[name="login"]').fill('editor');
        await password.locator('[name="pass"]').fill('wrong-password');
        await password.getByRole('button', {name: 'Sign in', exact: true}).click();
        await dialog.locator('.public-auth-status.is-error').waitFor({state: 'visible'});
        assert.equal(await page.locator('#comment-form .comment-editor-surface').textContent(), text);
        await password.locator('[name="pass"]').fill('editor-password');
        if (other) {
            // Hold the login request or its return navigation, whichever
            // Playwright can intercept first with the site's service worker.
            await page.route(url => url.pathname === '/auth/password' || url.searchParams.has('comment_send'), async route => {
                await other.locator('#comment-form .comment-editor-surface').fill(otherText);
                await route.continue();
            }, {times: 1});
            await password.getByRole('button', {name: 'Sign in', exact: true}).click();
            await page.locator('[data-comment-submit-error]').waitFor({state: 'visible'});
            assert.equal(await page.locator('#comment-form .comment-editor-surface').textContent(), text);
            assert.equal(await page.locator('.comment-parent-id').inputValue(), parent);
            assert.equal(database('SELECT id FROM comments WHERE text LIKE ? OR text LIKE ?', ['%' + text + '%', '%' + otherText + '%']).length, 0);
            await Promise.all([
                page.waitForURL(url => url.pathname === new URL(article).pathname && /^#comment-\d+$/.test(url.hash)),
                page.locator('.comment-submit').click(),
            ]);
            await other.reload();
            await prepareCommentForm(other, true);
            assert.equal(await other.locator('#comment-form .comment-editor-surface').textContent(), otherText);
            const replies = database('SELECT parent_id FROM comments WHERE text LIKE ?', ['%' + text + '%']);
            assert.equal(replies.length, 1);
            assert.equal(String(replies[0].parent_id), parent);
            assert.equal(database('SELECT id FROM comments WHERE text LIKE ?', ['%' + otherText + '%']).length, 0);
            console.log('Password comment E2E ' + browser.browserType().name() + ': preserved two independent replies during sign-in');
            return;
        }
        const sent = page.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === new URL(article).pathname);
        await password.getByRole('button', {name: 'Sign in', exact: true}).click();
        const posted = await sent;
        assert.equal(posted.status(), 302);
        await page.waitForURL(new URL(posted.headers().location, article).href);
        await page.waitForLoadState('domcontentloaded');
        const comments = database('SELECT text,parent_id FROM comments WHERE text LIKE ?', ['%' + text + '%']);
        assert.equal(comments.length, 1, 'Successful password sign-in sends the saved comment exactly once');
        assert.equal(String(comments[0].parent_id), parent, 'The reply addressee survives sign-in');
        assert.ok(comments[0].text.includes(text));
        await page.goto(article);
        await prepareCommentForm(page, true);
        await page.reload();
        await prepareCommentForm(page, true);
        assert.equal(database('SELECT COUNT(*) AS count FROM comments WHERE text LIKE ?', ['%' + text + '%'])[0].count, 1);
        assert.equal(await page.locator('#comment-form .comment-editor-surface').textContent(), '', 'Successful sending clears the recovered draft');
        console.log('Password comment E2E ' + browser.browserType().name() + ': failed login, retained reply, automatic send and no duplicates');
    } finally { await context.close(); }
}

try {
    const {pageId} = JSON.parse(execFileSync(php, [resolve(directory, 'e2e-seed.php'), settings],
        {cwd: root, encoding: 'utf8', env: {...process.env, XDEBUG_MODE: 'off'}}));
    for (const [name, value] of Object.entries({REGISTER_AUTH_EMAIL_ENABLED: '1', REGISTER_MAIL_TRANSPORT: 'php_mail',
        REGISTER_MAIL_FROM_EMAIL: 'fixture@example.test', REGISTER_MAIL_ENVELOPE_EMAIL: 'fixture@example.test'})) {
        database('INSERT INTO config (name,value) VALUES (?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value', [name, value]);
    }
    database("INSERT INTO content (content_type,parent_id,slug_scope,title,excerpt,body,created_at,published_at,updated_at,revision,sort_order,published,featured,comments_enabled,slug,template) VALUES ('page',?,'root','Guest comment fixture','','<p>Page text</p>',?,?,?,1,0,1,0,1,'guest-comment-fixture','site.php')", [pageId, ...Array(3).fill(Math.floor(Date.now() / 1000))]);
    const fixturePage = database("SELECT id FROM content WHERE slug='guest-comment-fixture'")[0].id;
    database("INSERT INTO comments (content_type,content_id,time,nick,email,text,shown) VALUES ('page',?,?,?,'','Visible reply parent',1)", [fixturePage, Math.floor(Date.now() / 1000), parentName]);
    try { await unlink(resolve(scratch, 'cache/register_config.php')); } catch (error) { if (error.code !== 'ENOENT') throw error; }
    const quote = argument => "'" + argument.replace(/'/g, "'\\''") + "'";
    const sendmail = [php, resolve(directory, 'e2e-mail.php'), mailLog].map(quote).join(' ');
    server = spawn(php, ['-d', `sendmail_path=${sendmail}`, '-d', `session.save_path=${scratch}/sessions`, '-d', 'opcache.revalidate_freq=0',
        '-d', 'opcache.jit=disable', '-d', 'opcache.jit_buffer_size=0',
        '-S', `127.0.0.1:${port}`, '-t', root, resolve(sourceRoot, 'tools/dev-router.php')],
        {cwd: root, env: {...process.env, APP_ENV: `e2e-${id}`, XDEBUG_MODE: 'off'}, stdio: ['ignore', 'pipe', 'pipe']});
    server.stdout.on('data', data => { serverLog += data; });
    server.stderr.on('data', data => { serverLog += data; });
    server.on('error', error => { serverError = error; });
    for (let attempt = 0; ; attempt++) {
        if (serverError) throw serverError;
        if (server.exitCode !== null || server.signalCode !== null) throw new Error('PHP exited: ' + serverLog);
        try { if ((await fetch(origin, {signal: AbortSignal.timeout(2000)})).ok) break; } catch (_) { /* Server is starting. */ }
        if (attempt > 100) throw new Error('The disposable PHP server did not start: ' + serverLog);
        await new Promise(done => setTimeout(done, 100));
    }
    if (cached) {
        const options = {headers: {'User-Agent': 'Mozilla/5.0 cache regression'}};
        await fetch(article, options);
        const warm = await fetch(article, options);
        assert.equal(warm.headers.get('X-Register-Early-Cache'), 'hit');
        const html = await warm.text();
        assert.ok(html.includes('data-comment-form-deferred='));
        assert.ok(!html.includes('name="antispam_token"'));
        console.log('Cached comment E2E: a real early public response contains no private form token');
    }
    for (const engine of [chromium, firefox, webkit].filter(engine => !process.env.EDITOR_TEST_BROWSER
        || engine.name() === process.env.EDITOR_TEST_BROWSER)) {
        const browser = await engine.launch();
        try {
            await runReplyJourney(browser, true);
            await runReplyJourney(browser, false);
            await confirmWhileWritingAnotherComment(browser);
            await runGuestJourney(browser, true);
            await runGuestJourney(browser, false);
            await runPasswordCommentJourney(browser);
            await runPasswordCommentJourney(browser, true);
        } finally { await browser.close(); }
    }
} catch (error) {
    console.error(error.stack || String(error));
    console.error(serverLog.slice(-1500));
    process.exitCode = 1;
} finally {
    server?.kill('SIGTERM');
    if (server && server.exitCode === null && server.signalCode === null) await new Promise(done => server.once('exit', done));
    try { await unlink(config); } catch (error) { if (error.code !== 'ENOENT') throw error; }
}
