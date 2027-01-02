import {createServer} from 'node:http';
import {readFile} from 'node:fs/promises';
import {pathToFileURL} from 'node:url';
import {execFileSync} from 'node:child_process';

// Only this loopback-only test server exposes the editor's private functions.
// The production asset and its event handlers are otherwise served unchanged.
export function createFixtureServer() {
    return createServer(async (request, response) => {
        response.setHeader('Cache-Control', 'no-store');
        // The public editor allows style attributes. Otherwise Firefox clears
        // font-weight on reparsing saved rich text under the fixture's CSP.
        const styles = request.url === '/recovery.html' ? "; style-src 'self'; style-src-attr 'unsafe-inline'" : '';
        response.setHeader('Content-Security-Policy', "default-src 'self'; script-src 'self'; connect-src 'self'; img-src 'self' data: blob:; media-src 'self'; object-src 'none'" + styles);
        try {
            const authUrl = new URL(request.url, 'http://127.0.0.1');
            if (request.method === 'GET' && ['/public-auth.html', '/auth'].includes(authUrl.pathname)) {
                response.setHeader('Content-Type', 'text/html; charset=utf-8');
                response.end(execFileSync(process.env.PHP_BIN || 'php', [
                    new URL('./public-auth-fixture.php', import.meta.url).pathname,
                    authUrl.searchParams.get('providers') || 'yandex',
                    authUrl.searchParams.get('email') || '1',
                    authUrl.searchParams.get('mode') || 'methods',
                    authUrl.pathname === '/auth' ? 'panel' : 'dialog',
                    authUrl.searchParams.get('lang') || 'ru',
                    authUrl.searchParams.get('prefix') || '',
                    authUrl.searchParams.get('deferred') === '1' ? 'deferred' : '',
                    authUrl.searchParams.get('user') || '',
                ], {encoding: 'utf8'}));
                return;
            }
            if (request.url === '/comment.html') {
                const html = await readFile(new URL('./comment.html', import.meta.url), 'utf8');
                const confirmation = execFileSync(process.env.PHP_BIN || 'php',
                    [new URL('./comment-confirmation-fixture.php', import.meta.url).pathname], {encoding: 'utf8'});
                response.setHeader('Content-Type', 'text/html; charset=utf-8');
                response.end(html.replace('<!-- comment-confirmation-fixture -->', confirmation));
                return;
            }
            if (/^\/initial-layout(?:-moderator|-guest)?\.html$/.test(request.url)) {
                response.setHeader('Content-Type', 'text/html; charset=utf-8');
                response.end(execFileSync(process.env.PHP_BIN || 'php',
                    [new URL('./responsive-layout-fixture.php', import.meta.url).pathname, request.url.slice(1, -5)], {encoding: 'utf8'}));
                return;
            }
            if (['/tag-layout.html', '/responsive-layout.html', '/scheduled-layout.html', '/draft-layout.html', '/header-guest.html', '/header-unread.html', '/header-long-title.html', '/header-oldschool.html', '/header-pixel-forest.html', '/header-system-1.html'].includes(request.url)) {
                response.setHeader('Content-Type', 'text/html; charset=utf-8');
                response.end(execFileSync(process.env.PHP_BIN || 'php',
                    [new URL('./responsive-layout-fixture.php', import.meta.url).pathname, request.url.slice(1, -5)], {encoding: 'utf8'}));
                return;
            }
            if (request.url === '/image-dimensions.html') {
                // Match the public page policy: authored style attributes are
                // allowed, but inline scripts/style elements are not.
                response.setHeader('Content-Security-Policy', response.getHeader('Content-Security-Policy')
                    + "; style-src 'self'; style-src-attr 'unsafe-inline'");
                response.setHeader('Content-Type', 'text/html; charset=utf-8');
                response.end(execFileSync(process.env.PHP_BIN || 'php',
                    [new URL('./responsive-layout-fixture.php', import.meta.url).pathname, 'image-dimensions'], {encoding: 'utf8'}));
                return;
            }
            if (request.url === '/tag-display.html') {
                response.setHeader('Content-Type', 'text/html; charset=utf-8');
                response.end(execFileSync(process.env.PHP_BIN || 'php',
                    [new URL('./tag-display-fixture.php', import.meta.url).pathname], {encoding: 'utf8'}));
                return;
            }
            if (new URL(request.url, 'http://127.0.0.1').pathname === '/reactions.html') {
                const zero = new URL(request.url, 'http://127.0.0.1').searchParams.has('zero');
                const widget = execFileSync(process.env.PHP_BIN || 'php',
                    [new URL('./reactions-fixture.php', import.meta.url).pathname, zero ? 'zero' : 'normal'],
                    {encoding: 'utf8'});
                response.setHeader('Content-Type', 'text/html; charset=utf-8');
                response.end(`<!doctype html><html lang="en"><head><meta charset="utf-8">
                    <meta name="viewport" content="width=device-width, initial-scale=1">
                    <link rel="stylesheet" href="/site.css"><link rel="stylesheet" href="/reactions.css">
                    <link rel="stylesheet" href="/reactions-fixture.css">
                    <script src="/reactions-fixture.js" defer></script><script src="/reactions.js" defer></script>
                    </head><body><article class="post-card"><h1>Reaction control fixture</h1>
                    <p>A normal article with imported reactions.</p><footer class="post foot">${widget}</footer>
                    </article></body></html>`);
                return;
            }
            if (request.url === '/reactions.js' && process.env.REACTIONS_TEST_REVISION) {
                response.setHeader('Content-Type', 'text/javascript');
                response.end(execFileSync('git',
                    ['show', `${process.env.REACTIONS_TEST_REVISION}:_assets/register/reactions/reactions.js`],
                    {encoding: 'utf8'}));
                return;
            }
            if (request.url === '/admin-save-redirect') {
                // WebKit cannot synthesize an intercepted redirect. Exercise
                // the real HTTP redirect and fetch's redirected/url properties.
                request.resume();
                response.writeHead(303, {Location: '/admin.html?id=10'});
                response.end();
                return;
            }
            if (request.url === '/image-optimizer/js/optimizer.js') {
                response.setHeader('Content-Type', 'text/javascript');
                response.end('export async function optimizeImage(blob) { return {blob, extension: "png", retina: false, width: 1, height: 1, displayWidth: 1, displayHeight: 1}; }');
                return;
            }
            if (request.url === '/admin-fetch.js') {
                // Exercise the real fetch interceptor without unrelated admin UI.
                const source = await readFile(new URL('../../../_admin/js/lib.js', import.meta.url), 'utf8');
                response.setHeader('Content-Type', 'text/javascript');
                response.end(source.slice(0, source.indexOf('window.AdminConfirm')));
                return;
            }
            if (request.url === '/admin-popup.js') {
                const source = await readFile(new URL('../../../_admin/js/lib.js', import.meta.url), 'utf8');
                response.setHeader('Content-Type', 'text/javascript');
                response.end(source.slice(source.indexOf('window.PopupMessages ='), source.indexOf('function DisplayError')));
                return;
            }
            if (request.url === '/editor.js') {
                const source = process.env.EDITOR_TEST_REVISION
                    ? execFileSync('git', ['show', `${process.env.EDITOR_TEST_REVISION}:_assets/register/post-inplace.js`], {encoding: 'utf8'})
                    : await readFile(new URL('../../../_assets/register/post-inplace.js', import.meta.url), 'utf8');
                response.setHeader('Content-Type', 'text/javascript');
                response.end(source.replace(/\}\)\(\);\s*$/u, `
                    window.editorTest = {editorStates, runFormattingCommand, contextInlineCode,
                        removeContextLink, applyContextLink, handleContextAction, contextBlockStyle,
                        beginImageCaptionEditing, finishImageCaptionEditing, insertMediaFiles,
                        beginInlineMediaCaption, finishInlineMediaCaption,
                        editableBodyHtml, prepareEditableMedia, stopEditing, markAiChanges,
                        normalizeMediaBodyStructure,
                        createEditorFieldSurfaces,
                        createBodyHistory: typeof createBodyHistory === 'function' ? createBodyHistory : null};
                })();`));
                return;
            }
            if (['/readability.html', '/readability-layout.html'].includes(request.url)) {
                const html = request.url === '/readability-layout.html'
                    ? execFileSync(process.env.PHP_BIN || 'php',
                        [new URL('./responsive-layout-fixture.php', import.meta.url).pathname, 'responsive-layout'], {encoding: 'utf8'})
                    : await readFile(new URL('./recovery.html', import.meta.url), 'utf8');
                const resources = execFileSync(process.env.PHP_BIN || 'php',
                    [new URL('./context-menu-fixture.php', import.meta.url).pathname], {encoding: 'utf8'});
                response.setHeader('Content-Type', 'text/html; charset=utf-8');
                response.end(html.replace('<html lang="en">', '<html lang="ru">')
                    .replace('<link rel="stylesheet" href="/post-recovery.css">',
                        '<link rel="stylesheet" href="/post-recovery.css"><link rel="stylesheet" href="/_assets/register/editor/readability.css">')
                    .replace('<div id="post-editor-resources" hidden>', '<div id="post-editor-resources" hidden>'
                        + resources.match(/<template class="post-editor-readability-template">[\s\S]*?<\/template>/u)[0]));
                return;
            }
            if (request.url === '/site.css' && process.env.EDITOR_TEST_REVISION) {
                response.setHeader('Content-Type', 'text/css');
                response.end(execFileSync(
                    'git',
                    ['show', `${process.env.EDITOR_TEST_REVISION}:_styles/register/site.css`],
                    {encoding: 'utf8'},
                ));
                return;
            }
            if (request.url === '/comment-editor.js') {
                response.setHeader('Content-Type', 'text/javascript');
                response.end(await readFile(new URL('../../../_assets/register/comment-editor.js', import.meta.url), 'utf8'));
                return;
            }
            if (request.url === '/comment-flow.js') {
                const source = await readFile(new URL('../../../_styles/register/script.js', import.meta.url), 'utf8');
                response.setHeader('Content-Type', 'text/javascript');
                response.end(source.replace(/\}\(\)\);\s*$/u, `
                    window.commentFlowTest = {initCommentModeration};
                }());`));
                return;
            }
            if (request.url === '/live-updates.js') {
                response.setHeader('Content-Type', 'text/javascript');
                response.end(await readFile(new URL('../../../_assets/register/live-updates.js', import.meta.url), 'utf8'));
                return;
            }
            const files = new Map([
                ['/image-optimizer/js/optimizer-loader.js.asset', ['../../../_assets/register/image-optimizer/js/optimizer-loader.js', 'text/javascript']],
                ['/responsive-layout-fixture.js', ['responsive-layout-fixture.js', 'text/javascript']],
                ['/responsive-image.svg', ['responsive-image.svg', 'image/svg+xml']],
                ['/responsive-retina-image.svg', ['responsive-retina-image.svg', 'image/svg+xml']],
                ['/responsive-blog.css', ['../../../_assets/register/blog/site.css', 'text/css']],
                ['/responsive-auth.css', ['../../../_assets/register/public-auth.css', 'text/css']],
                ['/_assets/register/public-auth.js', ['../../../_assets/register/public-auth.js', 'text/javascript']],
                ['/_assets/register/comment-submit.js', ['../../../_assets/register/comment-submit.js', 'text/javascript']],
                ['/_assets/register/partial-navigation.js', ['../../../_assets/register/partial-navigation.js', 'text/javascript']],
                ['/_assets/register/search/search.css', ['../../../_assets/register/search/search.css', 'text/css']],
                ['/_assets/register/search/header-search.js', ['../../../_assets/register/search/header-search.js', 'text/javascript']],
                ['/_assets/register/search/autocomplete.js', ['../../../_assets/register/search/autocomplete.js', 'text/javascript']],
                ['/telegram-stickers.html', ['telegram-stickers.html', 'text/html; charset=utf-8']],
                ['/stickers.js', ['../../../_assets/register/telegram/stickers.js', 'text/javascript']],
                ['/stickers.css', ['../../../_assets/register/telegram/stickers.css', 'text/css']],
                ['/sticker-renderer.js', ['../../../_assets/register/telegram/vendor/lottie/lottie_light_canvas.min.js', 'text/javascript']],
                ['/_pictures/fixture/comments/telegram/123/2/01-0123456789abcdef0123.json', ['../../_resources/telegram-sticker.json', 'application/json']],
                ['/', ['index.html', 'text/html; charset=utf-8']],
                ['/cases.js', ['cases.js', 'text/javascript']],
                ['/comment.html', ['comment.html', 'text/html; charset=utf-8']],
                ['/comment-cases.js', ['comment-cases.js', 'text/javascript']],
                ['/live.html', ['live.html', 'text/html; charset=utf-8']],
                ['/live-cases.js', ['live-cases.js', 'text/javascript']],
                ['/recovery.html', ['recovery.html', 'text/html; charset=utf-8']],
                ['/recovery-fixture.js', ['recovery-fixture.js', 'text/javascript']],
                ['/recovery-fixture.css', ['recovery-fixture.css', 'text/css']],
                ['/admin.html', ['admin.html', 'text/html; charset=utf-8']],
                ['/admin-fixture.js', ['admin-fixture.js', 'text/javascript']],
                ['/admin-popup.css', ['../../../_admin/css/admin-override.css', 'text/css']],
                ['/admin-editor.css', ['../../../_admin/css/register.css', 'text/css']],
                ['/admin-codemirror.js', ['../../../_admin/lib/codemirror/codemirror.min.js', 'text/javascript']],
                ['/admin-codemirror.css', ['../../../_admin/lib/codemirror.css', 'text/css']],
                ['/local-time.js', ['../../../_assets/register/local-time.js', 'text/javascript']],
                ['/post-recovery.js', ['../../../_assets/register/post-recovery.js', 'text/javascript']],
                ['/post-recovery.css', ['../../../_assets/register/post-recovery.css', 'text/css']],
                ['/site.css', ['../../../_styles/register/site.css', 'text/css']],
                ['/reactions.js', ['../../../_assets/register/reactions/reactions.js', 'text/javascript']],
                ['/reactions.css', ['../../../_assets/register/reactions/reactions.css', 'text/css']],
                ['/reactions-fixture.js', ['reactions-fixture.js', 'text/javascript']],
                ['/reactions-fixture.css', ['reactions-fixture.css', 'text/css']],
                ['/_assets/register/editor/html-preview.css', ['../../../_assets/register/editor/html-preview.css', 'text/css']],
                ['/_assets/register/editor/readability.css', ['../../../_assets/register/editor/readability.css', 'text/css']],
                ['/_assets/register/partial-navigation.css', ['../../../_assets/register/partial-navigation.css', 'text/css']],
                ['/comment-editor.css', ['../../../_assets/register/comment-editor.css', 'text/css']],
                ['/comment-undo.css', ['../../../_assets/register/comment-undo.css', 'text/css']],
                ['/comment-undo.js', ['../../../_assets/register/comment-undo.js', 'text/javascript']],
            ]);
            for (const module of ['panel', 'worker', 'metrics', 'ru-common']) {
                files.set(`/editor/readability/${module}.js`, [`../../../_assets/register/editor/readability/${module}.js`, 'text/javascript; charset=utf-8']);
            }
            for (const module of ['form', 'form-recovery', 'ai', 'image-alt', 'tags', 'shortcuts', 'dialogs', 'deps', 'hash', 'preview', 'social-preview', 'activitypub', 'codemirror', 'text/paragraphs', 'text/corrections', 'text/html', 'text/plain', 'utils/escape', 'utils/form-errors']) {
                files.set(`/admin/editor/${module}.js`, [`../../../_admin/js/editor/${module}.js`, 'text/javascript']);
            }
            for (const theme of ['oldschool', 'pixel-forest', 'system-1']) {
                files.set(`/_styles/${theme}/${theme}.css`, [`../../../_styles/${theme}/${theme}.css`, 'text/css']);
            }
            for (const module of ['storage', 'request', 'fields', 'boundaries', 'html-blocks', 'html-preview', 'history', 'tags', 'recovery']) {
                files.set(`/_assets/register/editor/${module}.js`, [`../../../_assets/register/editor/${module}.js`, 'text/javascript']);
            }
            const file = files.get(new URL(request.url, 'http://127.0.0.1').pathname);
            if (!file) { response.writeHead(404); response.end(); return; }
            response.setHeader('Content-Type', file[1]);
            response.end(await readFile(new URL(file[0], import.meta.url)));
        } catch (error) {
            response.writeHead(500);
            response.end(String(error));
        }
    });
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    const server = createFixtureServer();
    server.listen(Number(process.env.EDITOR_TEST_PORT) || 8082, '127.0.0.1', () => {
        console.log(`Editor regressions: http://127.0.0.1:${server.address().port}/`);
    });
}
