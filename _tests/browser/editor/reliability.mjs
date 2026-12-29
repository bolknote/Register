import {chromium, firefox, webkit} from 'playwright';
import {createFixtureServer} from './server.mjs';
import {runAdminRecoveryPresenceRegressions} from './admin-recovery-presence-tests.mjs';
import {runAdminAsyncDeadlineRegressions} from './admin-async-deadline-tests.mjs';
import {runHtmlContentLayoutRegressions} from './html-content-layout-tests.mjs';
import {runExpiredMediaRecoveryRegressions} from './expired-media-recovery-tests.mjs';
import {runPublicRecoveryWarningRegressions, runHtmlReloadLifecycleRegressions} from './review-followup-tests.mjs';
import {runNavigationRecoveryRegressions} from './navigation-recovery-tests.mjs';
import {runTagEditorRegressions} from './tag-editor-tests.mjs';
import {runDateLayoutRegressions} from './date-layout-tests.mjs';
import {runInitialLayoutRegressions} from './initial-layout-tests.mjs';
import {runHeaderActionsRegressions} from './header-actions-tests.mjs';
import {runResponsiveLayoutRegressions, runPrivatePostNoticeLayoutRegressions, runResponsiveImageDimensionsRegressions, runResponsiveEditorRegressions} from './responsive-layout-tests.mjs';
import {runImageOptimizerLoadRegressions} from './image-optimizer-load-tests.mjs';
import {runImageOptimizerCacheRegressions} from './image-optimizer-cache-tests.mjs';
import {runGifUploadRegressions} from './gif-upload-tests.mjs';
import {runSvgUploadRegressions} from './svg-upload-tests.mjs';

const engines = [chromium, firefox, webkit];
const selectedEngine = process.env.EDITOR_TEST_BROWSER;
if (selectedEngine && !engines.some(engine => engine.name() === selectedEngine)) {
    throw new Error(`Unknown editor browser: ${selectedEngine}`);
}
const server = createFixtureServer();
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;
try {
    for (const engine of engines.filter(engine => !selectedEngine || engine.name() === selectedEngine)) {
        const browser = await engine.launch();
        try {
            console.log(`${engine.name()} editor reliability regressions`);
            await runInitialLayoutRegressions(browser, origin);
            await runHeaderActionsRegressions(browser, origin);
            await runTagEditorRegressions(browser, origin);
            await runResponsiveLayoutRegressions(browser, origin);
            await runPrivatePostNoticeLayoutRegressions(browser, origin);
            await runResponsiveImageDimensionsRegressions(browser, origin);
            await runResponsiveEditorRegressions(browser, origin);
            await runImageOptimizerLoadRegressions(browser, origin);
            await runGifUploadRegressions(browser, origin);
            await runSvgUploadRegressions(browser, origin);
            await runImageOptimizerCacheRegressions(browser);
            await runAdminRecoveryPresenceRegressions(browser, origin);
            await runAdminAsyncDeadlineRegressions(browser, origin);
            await runHtmlContentLayoutRegressions(browser, origin);
            await runExpiredMediaRecoveryRegressions(browser, origin);
            await runPublicRecoveryWarningRegressions(browser, origin);
            await runHtmlReloadLifecycleRegressions(browser, origin);
            await runNavigationRecoveryRegressions(browser, origin);
            await runDateLayoutRegressions(browser, origin);
        } finally { await browser.close(); }
    }
} finally { await new Promise(resolve => server.close(resolve)); }
