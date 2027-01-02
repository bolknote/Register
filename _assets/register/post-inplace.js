(() => {
    'use strict';

    const editorStates = new WeakMap();
    const editorConfigs = new WeakMap();
    const editorStatusTimers = new WeakMap();
    const postSaveFeedback = new WeakMap();
    const postAiFeedback = new WeakMap();
    let postSaveAnnouncementOwner = null;
    const emptyEditorConfig = Object.freeze({});
    const recoverySessions = new Set();
    let inlineCodeBoundarySequence = 0;
    let pendingMediaClipboard = null;
    let activeMediaDrag = null;
    const mediaDragType = 'application/x-register-media';
    const editorScriptUrl = new URL(document.currentScript?.src || window.location.href, window.location.href);
    const imageOptimizerUrl = (() => {
        const target = new URL('image-optimizer/js/optimizer.js', editorScriptUrl);
        const version = editorScriptUrl.searchParams.get('v');
        // Release builds put the entire optimizer graph's hash in this URL.
        // Do not replace it with the unrelated editor entry's version.
        if (version !== null && !target.searchParams.has('v')) {
            target.searchParams.set('v', version);
        }
        return target.toString();
    })();
    let imageOptimizerPromise = null;
    let imageOptimizerNeedsFreshContext = false;
    const aiImagePreviewMaxDimension = 1600;
    const aiImagePreviewPreferPngBytes = 1.5 * 1024 * 1024;
    const aiImagePreviewMaxPngBytes = 9 * 1024 * 1024;
    const aiImagePreviewJpegQuality = 0.9;
    const imageExtensions = new Set(['avif', 'bmp', 'gif', 'ico', 'jpeg', 'jpg', 'png', 'svg', 'webp']);
    const audioExtensions = new Set(['flac', 'mkv', 'mp3', 'mp4', 'ogg', 'wav', 'webm']);
    const aiCorrectionTokenPattern = /<[^>]*>|[\p{L}\p{N}_]+|\s+|[^\p{L}\p{N}_\s<>]+|[<>]/gu;
    const aiCorrectionMaxLookAhead = 24;
    const editorPlatform = (() => {
        const platform = String(navigator.userAgentData?.platform || navigator.platform || '').toLowerCase();
        if (/mac|iphone|ipad|ipod/u.test(platform)) {
            return 'macos';
        }
        if (platform.includes('win')) {
            return 'windows';
        }
        return 'linux';
    })();
    const editorShortcuts = editorPlatform === 'macos'
        ? {
            'create': ['⌥⌘N', 'Meta+Alt+N'],
            'save': ['⌘S', 'Meta+S'],
            'cancel': ['Esc', 'Escape'],
            'undo': ['⌘Z', 'Meta+Z'],
            'redo': ['⇧⌘Z', 'Meta+Shift+Z'],
            'copy': ['⌘C', 'Meta+C'],
            'cut': ['⌘X', 'Meta+X'],
            'select-all': ['⌘A', 'Meta+A'],
            'bold': ['⌘B', 'Meta+B'],
            'italic': ['⌘I', 'Meta+I'],
            'strike': ['⇧⌘X', 'Meta+Shift+X'],
            'open-link': ['⌘K', 'Meta+K'],
            'h2': ['⌥⌘2', 'Meta+Alt+2'],
            'h3': ['⌥⌘3', 'Meta+Alt+3'],
            'h4': ['⌥⌘4', 'Meta+Alt+4'],
            'quote': ['⇧⌘9', 'Meta+Shift+9'],
            'ordered-list': ['⇧⌘7', 'Meta+Shift+7'],
            'unordered-list': ['⇧⌘8', 'Meta+Shift+8'],
            'apply-link': ['↵', 'Enter'],
        }
        : {
            'create': ['Ctrl+Alt+N', 'Control+Alt+N'],
            'save': ['Ctrl+S', 'Control+S'],
            'cancel': ['Esc', 'Escape'],
            'undo': ['Ctrl+Z', 'Control+Z'],
            'redo': editorPlatform === 'windows'
                ? ['Ctrl+Y', 'Control+Y']
                : ['Ctrl+Shift+Z', 'Control+Shift+Z'],
            'copy': ['Ctrl+C', 'Control+C'],
            'cut': ['Ctrl+X', 'Control+X'],
            'select-all': ['Ctrl+A', 'Control+A'],
            'bold': ['Ctrl+B', 'Control+B'],
            'italic': ['Ctrl+I', 'Control+I'],
            'strike': ['Ctrl+Shift+X', 'Control+Shift+X'],
            'open-link': ['Ctrl+K', 'Control+K'],
            'h2': ['Ctrl+Alt+2', 'Control+Alt+2'],
            'h3': ['Ctrl+Alt+3', 'Control+Alt+3'],
            'h4': ['Ctrl+Alt+4', 'Control+Alt+4'],
            'quote': ['Ctrl+Shift+9', 'Control+Shift+9'],
            'ordered-list': ['Ctrl+Shift+7', 'Control+Shift+7'],
            'unordered-list': ['Ctrl+Shift+8', 'Control+Shift+8'],
            'apply-link': ['↵', 'Enter'],
        };

    const {createEditorFieldSurfaces} = window.RegisterEditorFields.create({});

    const {clearBoundaryCaret, clearSyntheticBoundaryCaret, boundaryNodeIsEmpty, isMediaBoundaryElement, editorBoundaryParagraphIsEmpty, topLevelBodyChild, hoistMediaFromParagraph, normalizeLeadingNestedMedia, leadingMediaIndex, prepareMediaInsertionRange, focusBeforeLeadingMedia, focusBeforeMedia, focusAfterMedia, mediaBesideCaret, revealBoundaryCaret, mediaBoundaryAtRange, isInlineCodeElement, inlineCodeBoundaryMarkerAtRange, syncBoundaryCaret, moveInsertionBeforeMediaBoundary, protectSelectedMediaBoundary, selectMediaForDeletion, selectedMediaBlock, protectMediaParagraphDeletion, collapseEmptyParagraphBesideMedia, expandCollapsedBoundaryParagraph, collapseEmptyLeadingParagraphAfterDelete, isMediaOwnedDirectChild, normalizeMediaBodyStructure} = window.RegisterEditorBoundaries.create({
        rangeIsInside, editorStates,
    });

    const {createBodyHistory, createFieldHistory} = window.RegisterEditorHistory.create({
        clearBoundaryCaret, clearError, clearStatus, closeContextMenu, focusEdge, selectionIsInside, syncBoundaryCaret, updateMediaUrls, getPendingMediaClipboard: () => pendingMediaClipboard, editorPlatform,
    });

    const {normalizeTags, loadTagSuggestions, createTagEditor} = window.RegisterEditorTags.create({
        clearError, clearStatus, editorConfig, handleEditingSaveShortcut, showError,
    });

    const {postRecoveryStore, recoverySnapshot, startPostRecovery, restorePostRecovery, refreshPostRecoveryOffers} = window.RegisterEditorRecovery.create({
        beginCreate, beginEdit, clearStatus, closeEditor, editableBodyHtml, editorConfig, editorTemplate, focusEdge, prepareEditableMedia, showEditorStatus, updateDateClock, editorStates, recoverySessions,
    });

    // The page owns one config and template set, including after partial navigation.
    // Cache by DOM node so replacing the page also replaces its language and settings.
    function editorConfig() {
        const resources = document.getElementById('post-editor-resources');
        if (!resources) {
            return emptyEditorConfig;
        }
        if (!editorConfigs.has(resources)) {
            let config = emptyEditorConfig;
            try {
                const parsed = JSON.parse(resources.dataset.config);
                if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
                    config = Object.freeze(parsed);
                }
            } catch (_error) {
                // The editor can still use its built-in labels if configuration is missing.
            }
            editorConfigs.set(resources, config);
        }
        return editorConfigs.get(resources);
    }

    function editorTemplate(selector) {
        return document.getElementById('post-editor-resources')?.querySelector(selector) || null;
    }

    function startReadability(state) {
        const template = editorTemplate('.post-editor-readability-template');
        if (!template || !window.Worker || !window.Intl?.Segmenter) return;
        const controller = new AbortController();
        const {signal} = controller;
        state.readability = controller;
        let composing = false;
        state.body.addEventListener('compositionstart', () => { composing = true; }, {signal});
        state.body.addEventListener('compositionend', () => { composing = false; }, {signal});
        document.addEventListener('register:navigation-will-update', () => controller.abort(), {signal});
        // The author can start typing before the readability assets arrive.
        const url = new URL('editor/readability/panel.js', editorScriptUrl);
        import(url.href).then(({createReadability}) => {
            if (!signal.aborted && state.body.isConnected) {
                createReadability(state, template, signal, () => composing);
            }
        }).catch(() => {
            controller.abort();
        });
    }

    function applyShortcutHints(root) {
        root.querySelectorAll('[data-editor-shortcut], [data-context-action]').forEach((element) => {
            const action = element.dataset.editorShortcut || element.dataset.contextAction;
            const shortcut = editorShortcuts[action];
            if (!shortcut) {
                return;
            }

            const [label, ariaLabel] = shortcut;
            const key = element.querySelector(':scope > kbd');
            if (key) {
                key.textContent = label;
            }
            if (element.hasAttribute('title')) {
                const title = element.dataset.shortcutTitle || element.getAttribute('title') || '';
                element.dataset.shortcutTitle = title;
                element.setAttribute('title', `${title} — ${label}`);
            }
            element.setAttribute('aria-keyshortcuts', ariaLabel);
        });
    }

    // Keep this comparison aligned with the admin editor's text/corrections.js.
    function tokenizeAiCorrection(text) {
        const result = [];
        let match;
        aiCorrectionTokenPattern.lastIndex = 0;
        while ((match = aiCorrectionTokenPattern.exec(text)) !== null) {
            result.push({
                text: match[0],
                start: match.index,
                end: match.index + match[0].length,
            });
        }
        return result;
    }

    function findAiCorrectionAnchor(before, after, beforeIndex, afterIndex) {
        let best = null;
        const beforeLimit = Math.min(before.length, beforeIndex + aiCorrectionMaxLookAhead + 1);
        const afterLimit = Math.min(after.length, afterIndex + aiCorrectionMaxLookAhead + 1);

        for (let i = beforeIndex; i < beforeLimit; i++) {
            for (let j = afterIndex; j < afterLimit; j++) {
                if (before[i].text !== after[j].text) {
                    continue;
                }

                const distance = i - beforeIndex + j - afterIndex;
                if (best === null || distance < best.distance) {
                    best = {beforeIndex: i, afterIndex: j, distance};
                }
            }
        }

        return best;
    }

    function addAiCorrectionRange(ranges, text, start, end) {
        while (start < end && /\s/u.test(text[start])) {
            start++;
        }
        while (end > start && /\s/u.test(text[end - 1])) {
            end--;
        }
        if (start === end) {
            return;
        }

        const previous = ranges[ranges.length - 1];
        if (previous && previous.end === start) {
            previous.end = end;
            return;
        }
        ranges.push({start, end});
    }

    function findAiCorrectionRanges(source, corrected) {
        if (source === corrected) {
            return [];
        }

        const before = tokenizeAiCorrection(source);
        const after = tokenizeAiCorrection(corrected);
        const ranges = [];
        let beforeIndex = 0;
        let afterIndex = 0;

        while (beforeIndex < before.length && afterIndex < after.length) {
            if (before[beforeIndex].text === after[afterIndex].text) {
                beforeIndex++;
                afterIndex++;
                continue;
            }

            const anchor = findAiCorrectionAnchor(before, after, beforeIndex, afterIndex);
            if (anchor === null) {
                addAiCorrectionRange(ranges, corrected, after[afterIndex].start, corrected.length);
                return ranges;
            }

            if (anchor.afterIndex > afterIndex) {
                addAiCorrectionRange(
                    ranges,
                    corrected,
                    after[afterIndex].start,
                    after[anchor.afterIndex - 1].end,
                );
            }
            beforeIndex = anchor.beforeIndex;
            afterIndex = anchor.afterIndex;
        }

        if (afterIndex < after.length) {
            addAiCorrectionRange(ranges, corrected, after[afterIndex].start, corrected.length);
        }

        return ranges;
    }

    function cardFor(element) {
        return element instanceof Element ? element.closest('.post-card[data-post-id], .post-card[data-tag-id]') : null;
    }

    function dispatch(name, root) {
        document.dispatchEvent(new CustomEvent(name, {detail: {root}}));
    }

    function destroyWidgets(root) {
        if (window.RegisterReactions && typeof window.RegisterReactions.destroy === 'function') {
            window.RegisterReactions.destroy(root);
        }
        dispatch('register:fragment-will-update', root);
    }

    function enhanceWidgets(root) {
        const enhancers = [
            [window.RegisterReactions, 'enhance'],
            [window.RegisterLocalTime, 'enhance'],
            [window.RegisterSyntaxHighlighting, 'highlight'],
            [window.RegisterMath, 'render'],
            [window.RegisterAudioPlayerLoader, 'enhance'],
        ];
        for (const [api, method] of enhancers) {
            if (api && typeof api[method] === 'function') {
                const result = api[method](root);
                if (result && typeof result.catch === 'function') {
                    result.catch(() => {});
                }
            }
        }
        dispatch('register:fragment-updated', root);
    }

    function unlock() {
        document.dispatchEvent(new CustomEvent('register:live-unlock'));
    }

    function refresh() {
        document.dispatchEvent(new CustomEvent('register:live-refresh'));
    }

    function acknowledgeLiveMutation(payload) {
        return Number.isSafeInteger(payload?.live_cursor)
            && payload.live_cursor > 0
            && window.RegisterLiveUpdates?.acknowledge?.(payload.live_cursor) === true;
    }

    // Let the server move or refill the feed, even while the button we
    // focused after saving is active. User-initiated focus still locks it.
    function focusBeforeFeedUpdate(target) {
        if (target instanceof HTMLElement && target.isConnected) {
            target.focus({preventScroll: true});
            if (document.activeElement === target) {
                target.setAttribute('data-live-restore-focus', '');
                target.addEventListener('blur', () => target.removeAttribute('data-live-restore-focus'), {once: true});
            }
        }
    }

    function refreshFeed(target) {
        // The save indicator briefly hides every button. Keep focus on the
        // article until the feed is replaced or the buttons reappear.
        const card = target?.closest('.post-inplace-tools[data-post-save-state]')?.closest('.post-card');
        if (card && !card.hasAttribute('tabindex')) {
            card.tabIndex = -1;
            card.addEventListener('blur', () => card.removeAttribute('tabindex'), {once: true});
        }
        focusBeforeFeedUpdate(card || target);
        refresh();
    }

    function editErrorFor(card) {
        return card?.querySelector(':scope > .post-inplace-edit-error') || null;
    }

    function errorFor(scope) {
        if (scope instanceof HTMLFormElement && scope.matches('.post-inplace-edit-form')) {
            return editErrorFor(cardFor(scope));
        }
        return scope?.querySelector?.('.post-inplace-error') || null;
    }

    function clearError(scope) {
        const error = errorFor(scope);
        if (error) {
            error.hidden = true;
            error.textContent = '';
        }
    }

    function showError(scope, message) {
        const error = errorFor(scope);
        if (!error) {
            return;
        }
        error.textContent = message;
        error.hidden = false;
        error.focus();
    }

    function clearStatus(card) {
        window.clearTimeout(editorStatusTimers.get(card));
        editorStatusTimers.delete(card);
        const status = card.querySelector(':scope > .post-inplace-status');
        if (status) {
            status.hidden = true;
            status.textContent = '';
            status.classList.remove('is-editor-toast', 'is-error');
        }
    }

    function showEditorStatus(state, message, error = false, duration = 0) {
        window.clearTimeout(editorStatusTimers.get(state.card));
        editorStatusTimers.delete(state.card);
        const status = state.card.querySelector(':scope > .post-inplace-status');
        if (!status) {
            return;
        }
        status.textContent = message;
        status.hidden = false;
        status.classList.remove('is-editor-toast');
        status.classList.toggle('is-error', error);
        if (duration > 0) {
            const timer = window.setTimeout(() => {
                if (status.textContent === message) clearStatus(state.card);
            }, duration);
            editorStatusTimers.set(state.card, timer);
        }
    }

    function postSaveAnnouncement() {
        let live = document.querySelector('.post-save-announcement');
        if (!live) {
            live = document.createElement('div');
            live.className = 'visually-hidden post-save-announcement';
            live.setAttribute('role', 'status');
            live.setAttribute('aria-live', 'polite');
            document.body.append(live);
        }
        return live;
    }

    function showPostSaveFeedback(card, phase = null) {
        const tools = card.querySelector(':scope > .post-inplace-tools');
        if (!tools) return;
        let feedback = postSaveFeedback.get(card);
        if (feedback) clearTimeout(feedback.timer);
        const announcement = document.querySelector('.post-save-announcement');
        if (!phase) {
            feedback?.element.remove();
            delete tools.dataset.postSaveState;
            postSaveFeedback.delete(card);
            if (announcement && postSaveAnnouncementOwner === feedback?.element) {
                announcement.textContent = '';
                postSaveAnnouncementOwner = null;
            }
            return;
        }
        if (!feedback) {
            const element = document.createElement('span');
            element.className = 'post-save-feedback';
            element.setAttribute('aria-hidden', 'true');
            element.innerHTML = '<span class="post-save-spinner"></span>'
                + '<svg class="post-save-check" viewBox="0 0 24 24"><path pathLength="1" d="m5 12.2 4.2 4.2L19 6.8"/></svg>'
                + '<span class="post-save-label"></span>';
            tools.append(element);
            feedback = {element, timer: null};
            postSaveFeedback.set(card, feedback);
        }
        const message = phase === 'saving'
            ? editorConfig().saveWorking || 'Saving…'
            : editorConfig().saveDone || 'Saved';
        feedback.element.querySelector('.post-save-label').textContent = message;
        tools.dataset.postSaveState = phase;
        if (phase === 'saving') {
            // The editing card is inert while submitting. Announce progress
            // outside that subtree so assistive technology can still hear it.
            const live = postSaveAnnouncement();
            live.textContent = message;
            postSaveAnnouncementOwner = feedback.element;
        } else {
            clearStatus(card);
            const live = postSaveAnnouncement();
            live.textContent = message;
            postSaveAnnouncementOwner = feedback.element;
            feedback.timer = setTimeout(() => {
                tools.dataset.postSaveState = 'returning';
                feedback.timer = setTimeout(() => {
                    showPostSaveFeedback(card);
                    if (card.isConnected && !editorStates.has(card)) {
                        const target = postToolsFocusTarget(card, '.post-edit-start');
                        if (document.activeElement === card && card.hasAttribute('data-live-restore-focus')) {
                            focusBeforeFeedUpdate(target);
                        } else if (document.activeElement === document.body) {
                            target?.focus({preventScroll: true});
                        }
                    }
                }, 180);
            }, 700);
        }
    }

    function showAiFeedback(state, phase = null, message = '') {
        let feedback = postAiFeedback.get(state.card);
        if (feedback) clearTimeout(feedback.timer);
        if (!phase || !state.card.isConnected) {
            feedback?.element.remove();
            if (postSaveAnnouncementOwner === feedback?.element) {
                postSaveAnnouncement().textContent = '';
                postSaveAnnouncementOwner = null;
            }
            postAiFeedback.delete(state.card);
            return;
        }
        const tools = state.card.querySelector(':scope > .post-inplace-tools');
        if (!tools) return;
        if (phase === 'working') clearStatus(state.card);
        if (!feedback) {
            const element = document.createElement('span');
            element.className = 'post-ai-feedback';
            element.setAttribute('role', 'img');
            element.innerHTML = '<span class="post-save-spinner"></span>'
                + '<svg class="post-ai-mark" viewBox="0 0 24 24" aria-hidden="true"><path d="m8 3 1.5 4.5L14 9l-4.5 1.5L8 15l-1.5-4.5L2 9l4.5-1.5Z"/><path class="post-ai-check" pathLength="1" d="m11 17 3 3 8-9"/></svg>';
            tools.insertBefore(element, tools.querySelector('.post-edit-draft'));
            feedback = {element, timer: null};
            postAiFeedback.set(state.card, feedback);
        }
        feedback.element.dataset.aiState = phase;
        feedback.element.title = message;
        feedback.element.setAttribute('aria-label', message);
        postSaveAnnouncement().textContent = message;
        postSaveAnnouncementOwner = feedback.element;
        if (phase !== 'working') feedback.timer = setTimeout(() => showAiFeedback(state), 900);
    }

    function closePostToolsMenu(tools, restoreFocus = false) {
        if (!(tools instanceof HTMLElement)) {
            return;
        }
        const wasOpen = tools.classList.contains('is-menu-open');
        const toggle = tools.querySelector('.post-tools-menu-toggle');
        tools.classList.remove('is-menu-open');
        toggle?.setAttribute('aria-expanded', 'false');
        if (wasOpen && restoreFocus && toggle instanceof HTMLElement) {
            toggle.focus();
        }
    }

    function closeOtherPostToolsMenus(activeTools = null) {
        document.querySelectorAll('.post-inplace-tools.is-menu-open').forEach((tools) => {
            if (tools !== activeTools) {
                closePostToolsMenu(tools, false);
            }
        });
    }

    function postToolsFocusTarget(card, fallbackSelector) {
        if (!(card instanceof HTMLElement)) {
            return null;
        }
        const toggle = card.querySelector(':scope > .post-inplace-tools .post-tools-menu-toggle');
        if (toggle instanceof HTMLElement && toggle.getClientRects().length > 0) {
            return toggle;
        }
        const fallback = card.querySelector(':scope > .post-inplace-tools ' + fallbackSelector);
        return fallback instanceof HTMLElement ? fallback : null;
    }

    let mobileViewportSheet;
    function fitMobileEditorViewport() {
        const viewport = window.visualViewport;
        if (!viewport || !window.matchMedia('(max-width: 760px)').matches
            || !document.querySelector('.post-card.is-editing, .post-inplace-tools[data-post-save-state]')) return;
        // Fixed elements use the layout viewport. The keyboard can resize or
        // pan only the visual viewport, leaving the layout dimensions intact.
        const root = document.documentElement;
        if (!mobileViewportSheet) {
            mobileViewportSheet = new CSSStyleSheet();
            document.adoptedStyleSheets = [...document.adoptedStyleSheets, mobileViewportSheet];
        }
        const right = Math.max(0, root.clientWidth - viewport.offsetLeft - viewport.width);
        const bottom = Math.max(0, root.clientHeight - viewport.offsetTop - viewport.height);
        mobileViewportSheet.replaceSync(`:root {
            --post-viewport-left: ${viewport.offsetLeft}px;
            --post-viewport-right: ${right}px;
            --post-viewport-bottom: ${bottom}px;
            --post-viewport-height: ${viewport.height}px;
        }`);
    }

    function toggleEditingTools(card, editing) {
        const tools = card.querySelector(':scope > .post-inplace-tools');
        if (!tools) {
            return;
        }
        closePostToolsMenu(tools, false);
        tools.querySelector('.post-edit-start')?.toggleAttribute('hidden', editing);
        tools.querySelector('.post-delete-start')?.toggleAttribute('hidden', editing);
        tools.querySelector('.post-edit-save')?.toggleAttribute('hidden', !editing);
        tools.querySelector('.post-edit-cancel')?.toggleAttribute('hidden', !editing);
        tools.querySelector('.post-edit-menu')?.toggleAttribute('hidden', !editing);
        const publishing = card.hasAttribute('data-post-creating') || card.classList.contains('is-draft-preview');
        tools.querySelector('.post-edit-draft')?.toggleAttribute('hidden', !editing || !publishing);
        const save = tools.querySelector('.post-edit-save');
        if (save && editorConfig().publishLabel) {
            save.dataset.saveLabel ||= save.getAttribute('aria-label') || save.dataset.shortcutTitle || save.title || save.textContent.trim();
            const label = publishing ? editorConfig().publishLabel : save.dataset.saveLabel;
            const caption = save.querySelector('.post-edit-save-label');
            if (caption) {
                caption.dataset.saveLabel ||= caption.textContent;
                caption.textContent = publishing ? label : caption.dataset.saveLabel;
            }
            save.dataset.shortcutTitle = label;
            save.title = label + ' — ' + editorShortcuts.save[0];
            save.setAttribute('aria-label', label);
        }
        if (editing) fitMobileEditorViewport();
    }

    function localDateTimeValue(timestamp) {
        const date = new Date(timestamp * 1000);
        const part = (value) => String(value).padStart(2, '0');
        return `${date.getFullYear()}-${part(date.getMonth() + 1)}-${part(date.getDate())}`
            + `T${part(date.getHours())}:${part(date.getMinutes())}:${part(date.getSeconds())}`;
    }

    function dateTimeText(date, locale) {
        try {
            let dateText = new Intl.DateTimeFormat(locale || undefined, {dateStyle: 'long'}).format(date);
            const timeText = new Intl.DateTimeFormat(locale || undefined, {timeStyle: 'short'}).format(date);
            if (locale?.toLowerCase().startsWith('ru')) {
                dateText = dateText.replace(/\s+г\.$/u, ' года');
                return `${dateText}, ${timeText}`;
            }
            return `${dateText}. ${timeText}`;
        } catch (_error) {
            return date.toLocaleString();
        }
    }

    function updateDatePreview(state) {
        const date = new Date(state.dateInput.value);
        if (Number.isNaN(date.getTime())) {
            return;
        }
        state.time.dateTime = date.toISOString();
        state.time.textContent = dateTimeText(date, state.time.dataset.locale || document.documentElement.lang);
    }

    function editorPublishedAt(state) {
        return state.autoDate ? Math.floor(Date.now() / 1000) : state.dateDirty
            ? Math.floor(new Date(state.dateInput.value).getTime() / 1000)
            : state.originalPublishedAt;
    }

    function updateDateClock(state) {
        const reset = state.card.querySelector('.post-inplace-date-now');
        if (reset) reset.hidden = !state.floatingDate || state.autoDate;
        if (!state.autoDate) return;
        const now = Math.floor(Date.now() / 1000);
        if (document.activeElement !== state.dateInput) {
            state.dateInput.value = localDateTimeValue(now);
            state.lastClockValue = state.dateInput.value;
        }
        const date = new Date(now * 1000);
        state.time.dateTime = date.toISOString();
        state.time.textContent = dateTimeText(date, state.time.dataset.locale || document.documentElement.lang);
    }

    function imageOptimizerFrame() {
        // A failed module graph can remain in a browser's module map. Changing
        // only the entry URL does not reset failed static dependencies. A fresh
        // about:blank context inherits our CSP and retries the entire graph,
        // without navigating the editor or using eval/inline/blob scripts.
        const frame = document.createElement('iframe');
        frame.hidden = true;
        frame.setAttribute('aria-hidden', 'true');
        frame.tabIndex = -1;
        document.body.append(frame);
        let disposed = false;
        const destroy = () => {
            disposed = true;
            frame.remove();
        };
        const promise = new Promise((resolve, reject) => {
            const realm = frame.contentWindow;
            realm.RegisterImageOptimizerLoader = {
                url: imageOptimizerUrl,
                resolve(module) {
                    if (disposed) return;
                    if (typeof module.optimizeImage !== 'function') {
                        reject(new Error('Invalid image processing module.'));
                        return;
                    }
                    resolve({async optimizeImage(file, options) {
                        try {
                            // The optimizer validates Blob identity in its own
                            // realm. Construct there, return a local Blob here.
                            const input = new realm.File([file], file.name || 'image', {type: file.type});
                            const result = await module.optimizeImage(input, options);
                            return {...result, blob: new Blob([result.blob], {type: result.blob.type})};
                        } catch (error) {
                            if (error?.name === 'AbortError') {
                                throw new DOMException(error.message, 'AbortError');
                            }
                            throw new Error(error?.message || 'Image processing failed.', {cause: error});
                        }
                    }});
                },
                reject(error) {
                    if (!disposed) reject(error);
                },
            };
            const script = frame.contentDocument.createElement('script');
            const loaderUrl = new URL('optimizer-loader.js.asset', imageOptimizerUrl);
            loaderUrl.search = new URL(imageOptimizerUrl).search;
            script.src = loaderUrl.toString();
            script.onerror = () => reject(new Error('Unable to load the image processing loader.'));
            frame.contentDocument.head.append(script);
        });
        return {promise, destroy};
    }

    function loadImageOptimizer() {
        // Opening the editor and uploading audio never load image codecs.
        if (!imageOptimizerPromise) {
            const options = {timeoutMs: Math.min(editorConfig().saveTimeoutMs ?? 15000, 15000),
                timeoutMessage: 'The image processing module did not finish loading.'};
            const loadFrame = async () => {
                const frame = imageOptimizerFrame();
                try {
                    return await window.RegisterEditorRequest.withDeadline(frame.promise, options, frame.destroy);
                } catch (error) {
                    frame.destroy();
                    throw error;
                }
            };
            const load = async () => {
                try {
                    if (imageOptimizerNeedsFreshContext) return await loadFrame();
                    const module = await window.RegisterEditorRequest.withDeadline(import(imageOptimizerUrl), options);
                    if (typeof module.optimizeImage !== 'function') throw new Error('Invalid image processing module.');
                    return module;
                } catch (_error) {
                    imageOptimizerNeedsFreshContext = true;
                    return loadFrame();
                }
            };
            const pending = load().catch((error) => {
                if (imageOptimizerPromise === pending) imageOptimizerPromise = null;
                const failure = new Error('Unable to load image processing.', {cause: error});
                failure.name = 'ImageOptimizerLoadError';
                throw failure;
            });
            imageOptimizerPromise = pending;
        }
        return imageOptimizerPromise;
    }

    function aiAltAbortError() {
        return new DOMException('Alt text generation was cancelled.', 'AbortError');
    }

    function throwIfAiAltAborted(signal) {
        if (signal.aborted) {
            throw aiAltAbortError();
        }
    }

    function loadAiAltImage(source, signal) {
        if (source instanceof HTMLImageElement && source.complete && source.naturalWidth > 0) {
            return Promise.resolve({image: source, release: () => {}});
        }

        if (source instanceof HTMLImageElement) {
            return new Promise((resolve, reject) => {
                const image = new Image();
                let settled = false;
                const cleanup = () => {
                    signal.removeEventListener('abort', abort);
                    image.onload = null;
                    image.onerror = null;
                };
                const fail = (error) => {
                    if (!settled) {
                        settled = true;
                        cleanup();
                        reject(error);
                    }
                };
                const abort = () => fail(aiAltAbortError());
                image.onload = () => {
                    if (!settled) {
                        settled = true;
                        cleanup();
                        resolve({image, release: () => {}});
                    }
                };
                image.onerror = () => fail(new Error('The image cannot be decoded for alt text.'));
                signal.addEventListener('abort', abort, {once: true});
                image.decoding = 'async';
                image.src = source.currentSrc || source.src;
            });
        }

        if (!(source instanceof Blob)) {
            return Promise.reject(new Error('The image source for alt text is unavailable.'));
        }

        return new Promise((resolve, reject) => {
            const url = URL.createObjectURL(source);
            const image = new Image();
            let settled = false;
            const cleanup = () => {
                signal.removeEventListener('abort', abort);
                image.onload = null;
                image.onerror = null;
            };
            const fail = (error) => {
                if (settled) {
                    return;
                }
                settled = true;
                cleanup();
                URL.revokeObjectURL(url);
                reject(error);
            };
            const abort = () => fail(aiAltAbortError());
            image.onload = () => {
                if (settled) {
                    return;
                }
                settled = true;
                cleanup();
                resolve({
                    image,
                    release: () => URL.revokeObjectURL(url),
                });
            };
            image.onerror = () => fail(new Error('The image cannot be decoded for alt text.'));
            signal.addEventListener('abort', abort, {once: true});
            image.decoding = 'async';
            image.src = url;
        });
    }

    function aiAltCanvasBlob(canvas, type, quality, signal) {
        return new Promise((resolve, reject) => {
            throwIfAiAltAborted(signal);
            let settled = false;
            const abort = () => {
                if (!settled) {
                    settled = true;
                    reject(aiAltAbortError());
                }
            };
            signal.addEventListener('abort', abort, {once: true});
            try {
                canvas.toBlob((blob) => {
                    signal.removeEventListener('abort', abort);
                    if (settled) {
                        return;
                    }
                    settled = true;
                    if (blob instanceof Blob && blob.size > 0) {
                        resolve(blob);
                    } else {
                        reject(new Error('The browser cannot prepare the image for alt text.'));
                    }
                }, type, quality);
            } catch (error) {
                signal.removeEventListener('abort', abort);
                settled = true;
                reject(error);
            }
        });
    }

    function aiAltCanvasContext(canvas) {
        let context = null;
        try {
            context = canvas.getContext('2d', {colorSpace: 'srgb'});
        } catch (_error) {
            context = null;
        }
        return context || canvas.getContext('2d');
    }

    async function prepareAiAltPreview(source, signal) {
        const decoded = await loadAiAltImage(source, signal);
        try {
            throwIfAiAltAborted(signal);
            const sourceWidth = decoded.image.naturalWidth || decoded.image.width;
            const sourceHeight = decoded.image.naturalHeight || decoded.image.height;
            if (sourceWidth <= 0 || sourceHeight <= 0) {
                throw new Error('The image has invalid dimensions.');
            }

            const scale = Math.min(1, aiImagePreviewMaxDimension / Math.max(sourceWidth, sourceHeight));
            const width = Math.max(1, Math.round(sourceWidth * scale));
            const height = Math.max(1, Math.round(sourceHeight * scale));
            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const context = aiAltCanvasContext(canvas);
            if (context === null) {
                throw new Error('The browser cannot prepare the image for alt text.');
            }
            context.drawImage(decoded.image, 0, 0, width, height);

            const png = await aiAltCanvasBlob(canvas, 'image/png', undefined, signal);
            if (png.size <= aiImagePreviewPreferPngBytes) {
                return {blob: png, extension: 'png'};
            }

            const jpegCanvas = document.createElement('canvas');
            jpegCanvas.width = width;
            jpegCanvas.height = height;
            const jpegContext = aiAltCanvasContext(jpegCanvas);
            if (jpegContext === null) {
                if (png.size <= aiImagePreviewMaxPngBytes) {
                    return {blob: png, extension: 'png'};
                }
                throw new Error('The browser cannot prepare the image for alt text.');
            }
            jpegContext.fillStyle = '#fff';
            jpegContext.fillRect(0, 0, width, height);
            jpegContext.drawImage(decoded.image, 0, 0, width, height);
            const jpeg = await aiAltCanvasBlob(
                jpegCanvas,
                'image/jpeg',
                aiImagePreviewJpegQuality,
                signal,
            );
            if (png.size <= aiImagePreviewMaxPngBytes && png.size <= jpeg.size * 1.25) {
                return {blob: png, extension: 'png'};
            }
            return {blob: jpeg, extension: 'jpg'};
        } finally {
            decoded.release();
        }
    }

    function releasableMediaIds(state) {
        // Once exposed through recovery, a file may be in another live editor
        // even after its local copy is removed. Let the server expire it instead.
        return Array.from(state.uploadedMediaIds).filter(id => !state.recoveryMediaIds.has(id));
    }

    function releasePendingMedia(state) {
        const mediaIds = releasableMediaIds(state);
        state.uploadedMediaIds.clear();
        if (mediaIds.length === 0) {
            return;
        }
        const token = state.form.elements.namedItem('inplace_token');
        const data = new FormData();
        data.set('inplace_action', 'media_release');
        data.set('inplace_token', token instanceof HTMLInputElement ? token.value : '');
        data.set('media_ids', mediaIds.join(','));
        window.fetch(state.form.action, {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            keepalive: true,
        }).catch(() => {});
    }

    function setEditable(element, label, multiline) {
        element.setAttribute('contenteditable', 'true');
        element.setAttribute('role', 'textbox');
        element.setAttribute('aria-label', label);
        element.setAttribute('spellcheck', 'true');
        if (multiline) {
            element.setAttribute('aria-multiline', 'true');
        }
    }

    function unsetEditable(element) {
        element.removeAttribute('contenteditable');
        element.removeAttribute('role');
        element.removeAttribute('aria-label');
        element.removeAttribute('aria-multiline');
        element.removeAttribute('spellcheck');
    }

    function detachEditableBodyStyles(body) {
        return Array.from(body.querySelectorAll('style')).map((style, index) => {
            document.head.append(style);
            return {index, style};
        });
    }

    function restoreEditableBodyStyles(state) {
        const replacements = Array.from(state.body.querySelectorAll('style'));
        state.detachedBodyStyles.forEach(({index, style}) => {
            if (replacements[index]?.isConnected) {
                replacements[index].replaceWith(style);
            } else {
                state.body.append(style);
            }
        });
        state.detachedBodyStyles.length = 0;
    }

    function restoreTypographicNoBreaks(body, words, editing = true) {
        if (words.size === 0) {
            return;
        }
        const walker = document.createTreeWalker(body, NodeFilter.SHOW_TEXT);
        const nodes = [];
        let node;
        while ((node = walker.nextNode())) {
            if (!node.parentElement.closest('nobr, pre, code, tt, kbd, style, script, textarea')) {
                nodes.push(node);
            }
        }
        nodes.forEach((text) => {
            const matches = Array.from(text.data.matchAll(/[^\s<>-]+-[^\s<]+/gu))
                .filter((match) => words.has(match[0]));
            matches.reverse().forEach((match) => {
                const word = text.splitText(match.index);
                word.splitText(match[0].length);
                const wrapper = document.createElement('nobr');
                if (editing) {
                    wrapper.setAttribute('data-post-editor-nowrap', '');
                }
                word.replaceWith(wrapper);
                wrapper.append(word);
            });
        });
    }

    function createFootHeightSpacer(foot) {
        const spacer = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        spacer.classList.add('post-editor-foot-spacer');
        spacer.setAttribute('width', '0');
        spacer.setAttribute('height', String(foot.getBoundingClientRect().height));
        spacer.setAttribute('aria-hidden', 'true');
        spacer.setAttribute('focusable', 'false');
        return spacer;
    }

    // Paint editor fields outside the content flow. Font leading belongs to the text layout,
    // not to the field's padding; measuring it keeps the visible gutters equal without moving
    // a baseline, changing line wrapping, or adding nodes to the editable/saved HTML.
    function focusEdge(element, atEnd) {
        element.focus();
        const selection = window.getSelection();
        if (!selection) {
            return;
        }
        const range = document.createRange();
        range.selectNodeContents(element);
        range.collapse(!atEnd);
        selection.removeAllRanges();
        selection.addRange(range);
        syncBoundaryCaret();
    }

    function prepareEditableMedia(root) {
        normalizeMediaBodyStructure(root);
        root.querySelectorAll('audio[controls]').forEach((audio) => {
            audio.setAttribute('data-register-audio-native', '');
        });
        prepareInlineMediaCaptionEntries(root);
    }

    function clearAiChangeMarks(root) {
        const marks = root.querySelectorAll('.post-editor-ai-change');
        if (marks.length === 0) {
            return;
        }

        const selection = window.getSelection();
        const preserveSelection = selection?.rangeCount > 0
            && root.contains(selection.anchorNode)
            && root.contains(selection.focusNode);
        const anchorNode = preserveSelection ? selection.anchorNode : null;
        const anchorOffset = preserveSelection ? selection.anchorOffset : 0;
        const focusNode = preserveSelection ? selection.focusNode : null;
        const focusOffset = preserveSelection ? selection.focusOffset : 0;

        marks.forEach((mark) => {
            mark.replaceWith(...mark.childNodes);
        });

        // Moving the marked text nodes makes the browser relocate its live caret
        // to the former span boundary. Restore the original position in the text.
        if (preserveSelection && root.contains(anchorNode) && root.contains(focusNode)) {
            selection.setBaseAndExtent(anchorNode, anchorOffset, focusNode, focusOffset);
        }
    }

    function textFromHtml(html) {
        const template = document.createElement('template');
        template.innerHTML = html;
        return template.content.textContent || '';
    }

    function textSegments(roots) {
        const segments = [];
        let offset = 0;

        roots.forEach((root) => {
            const nodes = [];
            if (root instanceof Text) {
                nodes.push(root);
            } else {
                const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
                let node;
                while ((node = walker.nextNode()) !== null) {
                    nodes.push(node);
                }
            }

            nodes.forEach((node) => {
                if (node.parentElement?.closest('[data-post-html-source]')) return;
                const start = offset;
                offset += node.data.length;
                segments.push({node, start, end: offset});
            });
        });

        return segments;
    }

    function markAiChanges(roots, sourceText) {
        const segments = textSegments(roots);
        const correctedText = segments.map((segment) => segment.node.data).join('');
        const ranges = findAiCorrectionRanges(sourceText, correctedText);
        const portions = [];

        ranges.forEach((range) => {
            segments.forEach((segment) => {
                const start = Math.max(range.start, segment.start);
                const end = Math.min(range.end, segment.end);
                if (start < end) {
                    portions.push({
                        node: segment.node,
                        start: start - segment.start,
                        end: end - segment.start,
                        documentOffset: start,
                    });
                }
            });
        });

        portions.sort((left, right) => right.documentOffset - left.documentOffset);
        portions.forEach((portion) => {
            let changedText = portion.node;
            if (portion.end < changedText.data.length) {
                changedText.splitText(portion.end);
            }
            if (portion.start > 0) {
                changedText = changedText.splitText(portion.start);
            }
            const mark = document.createElement('span');
            mark.className = 'post-editor-ai-change';
            changedText.replaceWith(mark);
            mark.append(changedText);
        });
    }

    function removeInlineCodeExitMarkers(root) {
        root.querySelectorAll('[data-post-inline-code-exit]').forEach((marker) => marker.remove());
    }

    function removeTrailingEditorArtifacts(root) {
        root.querySelectorAll('.post-media-picture').forEach((picture) => {
            if (!picture.querySelector('img, video, audio') && picture.textContent.trim() === '') {
                picture.remove();
            }
        });
        while (editorBoundaryParagraphIsEmpty(root.lastElementChild)) {
            root.lastElementChild.remove();
        }
    }

    function editableBodyHtml(state) {
        const clone = state.body.cloneNode(true);
        window.RegisterEditorHtmlBlocks.strip(clone);
        normalizeMediaBodyStructure(clone);
        removeInlineCodeExitMarkers(clone);
        clone.querySelectorAll('p.post-editor-collapsed-boundary-paragraph').forEach((paragraph) => {
            paragraph.remove();
        });
        clone.querySelectorAll('[data-post-editor-nowrap]').forEach((wrapper) => {
            wrapper.replaceWith(...wrapper.childNodes);
        });
        clone.querySelectorAll('.post-editor-body-paragraph, .post-editor-empty-paragraph').forEach((paragraph) => {
            paragraph.classList.remove('post-editor-body-paragraph', 'post-editor-empty-paragraph');
            if (paragraph.getAttribute('class') === '') {
                paragraph.removeAttribute('class');
            }
        });
        clone.querySelectorAll('.has-leading-boundary-caret').forEach(clearBoundaryCaret);
        clearAiChangeMarks(clone);
        clone.querySelectorAll('[data-register-audio-native]').forEach((audio) => {
            audio.removeAttribute('data-register-audio-native');
        });
        clone.querySelectorAll('.post-editor-context-anchor').forEach((anchor) => anchor.remove());
        clone.querySelectorAll('.post-media-caption-toolbar').forEach((toolbar) => toolbar.remove());
        clone.querySelectorAll('.post-media-overlay-caption.is-editing-caption').forEach((caption) => {
            caption.classList.remove('is-editing-caption');
            caption.removeAttribute('contenteditable');
            caption.removeAttribute('role');
            caption.removeAttribute('aria-label');
            caption.removeAttribute('aria-multiline');
            caption.removeAttribute('spellcheck');
            caption.removeAttribute('data-placeholder');
            caption.removeAttribute('tabindex');
        });
        clone.querySelectorAll(
            '.is-editing-inline-caption, .is-inline-caption-entry',
        ).forEach((caption) => {
            const text = inlineMediaCaptionText(caption);
            if (text === '') {
                caption.remove();
                return;
            }
            clearInlineMediaCaptionAttributes(caption);
            caption.textContent = text;
        });
        clone.querySelectorAll('span[style]').forEach((span) => {
            const declarations = String(span.getAttribute('style') || '')
                .split(';')
                .map((declaration) => declaration.trim())
                .filter(Boolean);
            const browserDefaultsOnly = declarations.every((declaration) => {
                const separator = declaration.indexOf(':');
                const property = declaration.slice(0, separator).trim().toLowerCase();
                const value = declaration.slice(separator + 1).trim().toLowerCase();
                return (
                    (property === 'color' && value === 'inherit')
                    || (property === 'font-size' && value === '1em')
                    || (property === 'text-wrap-mode' && value === 'initial')
                );
            });
            if (browserDefaultsOnly) {
                span.removeAttribute('style');
            }
            if (span.attributes.length === 0) span.replaceWith(...span.childNodes);
        });
        // A pasted paragraph can become a heading inside another heading.
        // The HTML parser would close the outer heading at the inner one,
        // silently dropping the heading style from all following text.
        for (const heading of Array.from(clone.querySelectorAll(headingTags)).reverse()) {
            if (!heading.querySelector(':scope > :is(' + headingTags + ')')) continue;
            const replacement = document.createDocumentFragment();
            splitParagraphs(heading, replacement);
            heading.replaceWith(replacement);
        }
        // A browser-only span around BR can hide the empty final paragraph
        // until its wrapper has been stripped. Save the same HTML on reopen.
        removeTrailingEditorArtifacts(clone);
        return window.RegisterEditorHtmlBlocks.serialize(clone);
    }

    function restoreHeadingLink(state) {
        if (!state.titleLink || !state.titleLinkHadHref) {
            return;
        }
        state.titleLink.setAttribute('href', state.titleLinkHref);
    }

    function editorHasUnsavedChanges(state) {
        return state.titleDirty
            || state.bodyDirty
            || state.tagsDirty
            || state.dateDirty
            || state.mediaUploads.size > 0
            || state.uploadedMediaIds.size > 0
            || (state.title.textContent || '') !== state.originalTitleText
            || editableBodyHtml(state) !== state.originalEditableBodyHtml
            || state.tagEditor?.hasChanges()
            || (state.slugField && state.slugField.value !== state.originalSlug)
            || (!state.isTag && !state.autoDate && state.dateInput.value !== state.originalDateInputValue);
    }

    function closeDiscardChangesDialog(state, restoreFocus) {
        const confirmation = state.discardConfirmation;
        if (!confirmation) {
            return;
        }

        state.discardConfirmation = null;
        confirmation.controller.abort();
        confirmation.backdrop.remove();
        if (restoreFocus && confirmation.restoreTarget?.isConnected) {
            confirmation.restoreTarget.focus({preventScroll: true});
        }
    }

    function closePublicationConfirmation(state, confirmed = false, restoreFocus = true) {
        const confirmation = state.publicationConfirmation;
        if (!confirmation) return;
        state.publicationConfirmation = null;
        confirmation.controller.abort();
        if (confirmation.dialog.open) confirmation.dialog.close();
        confirmation.dialog.remove();
        if (!confirmed && restoreFocus && editorStates.get(state.card) === state) {
            const target = confirmation.restoreTarget?.isConnected ? confirmation.restoreTarget : state.body;
            target.focus({preventScroll: true});
        }
        confirmation.resolve(confirmed);
    }

    function requestPublicationConfirmation(state) {
        const template = editorTemplate('.post-publish-template');
        const dialog = template?.content.querySelector('.post-publish-confirmation')?.cloneNode(true);
        const heading = dialog?.querySelector('[data-publish-heading]');
        const title = dialog?.querySelector('[data-publish-title]');
        const message = dialog?.querySelector('[data-publish-message]');
        const cancel = dialog?.querySelector('[data-publish-action="cancel"]');
        const confirm = dialog?.querySelector('[data-publish-action="confirm"]');
        if (!(dialog instanceof HTMLDialogElement) || !heading || !title || !message || !cancel || !confirm) {
            throw new Error(editorConfig().publishConfirmationError || 'Unable to open publication confirmation. Your text remains in the editor.');
        }
        const config = editorConfig();
        const updateIntent = () => {
            const publicationAt = editorPublishedAt(state);
            const scheduled = !state.autoDate && publicationAt > Math.floor(Date.now() / 1000);
            heading.textContent = scheduled ? config.confirmSchedule || 'Schedule publication?'
                : config.confirmPublish || 'Publish this post?';
            title.textContent = state.title.textContent || '';
            message.textContent = scheduled
                ? (config.scheduleWarning || 'The post will become visible to all readers on %s.').replace('%s',
                    dateTimeText(new Date(publicationAt * 1000), state.time.dataset.locale || document.documentElement.lang))
                : config.publishWarning || 'The post will become visible to all readers.';
            confirm.textContent = scheduled ? config.scheduleLabel || 'Schedule' : config.publishLabel || 'Publish';
            return `${scheduled}:${state.autoDate ? 'now' : publicationAt}`;
        };
        let intent = updateIntent();
        const id = window.RegisterEditorStorage.recordId();
        heading.id = 'post-publish-heading-' + id;
        message.id = 'post-publish-message-' + id;
        dialog.setAttribute('aria-labelledby', heading.id);
        dialog.setAttribute('aria-describedby', message.id);
        const controller = new AbortController();
        const options = {signal: controller.signal};
        return new Promise((resolve) => {
            state.publicationConfirmation = {dialog, controller, resolve, restoreTarget: document.activeElement};
            dialog.addEventListener('click', event => {
                const action = event.target instanceof Element ? event.target.closest('[data-publish-action]') : null;
                if (action) {
                    if (action.dataset.publishAction === 'confirm') {
                        const currentIntent = updateIntent();
                        if (intent !== currentIntent) {
                            intent = currentIntent;
                            cancel.focus({preventScroll: true});
                            return;
                        }
                    }
                    closePublicationConfirmation(state, action.dataset.publishAction === 'confirm');
                } else if (event.target === dialog) {
                    const bounds = dialog.getBoundingClientRect();
                    if (event.clientX < bounds.left || event.clientX > bounds.right
                        || event.clientY < bounds.top || event.clientY > bounds.bottom) closePublicationConfirmation(state);
                }
            }, options);
            dialog.addEventListener('cancel', event => {
                event.preventDefault();
                closePublicationConfirmation(state);
            }, options);
            dialog.addEventListener('close', () => closePublicationConfirmation(state), options);
            dialog.addEventListener('keydown', event => {
                if (event.key === 'Tab') {
                    event.preventDefault();
                    (document.activeElement === cancel ? confirm : cancel).focus();
                    return;
                }
                if ((event.ctrlKey || event.metaKey) && (event.code === 'KeyS' || event.key.toLowerCase() === 's')) {
                    event.preventDefault();
                    event.stopPropagation();
                }
            }, options);
            document.body.append(dialog);
            dialog.showModal();
            cancel.focus({preventScroll: true});
        });
    }

    function requestCloseEditor(card, restoreFocus) {
        const state = editorStates.get(card);
        if (!state || state.submitting) {
            return;
        }
        if (!editorHasUnsavedChanges(state)) {
            closeEditor(card, restoreFocus, true);
            return;
        }
        if (state.discardConfirmation) {
            state.discardConfirmation.continueButton.focus({preventScroll: true});
            return;
        }

        const template = editorTemplate('.post-discard-changes-template');
        const fragment = template instanceof HTMLTemplateElement
            ? template.content.cloneNode(true)
            : null;
        const backdrop = fragment?.querySelector('.post-discard-changes-backdrop');
        const dialog = fragment?.querySelector('.post-discard-changes-dialog');
        const continueButton = fragment?.querySelector('[data-discard-changes-action="continue"]');
        if (
            !(backdrop instanceof HTMLElement)
            || !(dialog instanceof HTMLElement)
            || !(continueButton instanceof HTMLButtonElement)
        ) {
            return;
        }

        const controller = new AbortController();
        const restoreTarget = document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
        const keepEditing = () => closeDiscardChangesDialog(state, true);
        const discard = () => {
            closeDiscardChangesDialog(state, false);
            closeEditor(card, restoreFocus, true);
        };
        state.discardConfirmation = {
            backdrop,
            dialog,
            continueButton,
            controller,
            restoreTarget,
        };
        document.body.append(fragment);
        backdrop.addEventListener('click', (event) => {
            const button = event.target instanceof Element
                ? event.target.closest('[data-discard-changes-action]')
                : null;
            if (button instanceof HTMLButtonElement) {
                if (button.dataset.discardChangesAction === 'discard') {
                    discard();
                } else {
                    keepEditing();
                }
                return;
            }
            if (event.target === backdrop) {
                keepEditing();
            }
        }, {signal: controller.signal});
        document.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape') {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            keepEditing();
        }, {capture: true, signal: controller.signal});
        continueButton.focus({preventScroll: true});
    }

    function stopEditing(state) {
        closePublicationConfirmation(state, false, false);
        clearInterval(state.dateClockTimer);
        showAiFeedback(state);
        if (pendingMediaClipboard?.state === state) pendingMediaClipboard = null;
        if (activeMediaDrag?.state === state) activeMediaDrag = null;
        state.recovery?.stop();
        state.readability?.abort();
        state.htmlBlocks?.destroy();
        state.history?.destroy();
        state.titleHistory?.destroy();
        closeDiscardChangesDialog(state, false);
        closeContextMenu(state, false);
        state.imageCaptionEditor?.controller.abort();
        state.imageCaptionEditor?.history?.destroy();
        state.imageCaptionEditor = null;
        state.mediaCaptionEditors.forEach((editor) => {
            editor.controller.abort();
            editor.history?.destroy();
        });
        state.mediaCaptionEditors.clear();
        state.aiController?.abort();
        state.aiController = null;
        state.aiAltControllers.forEach((controller) => controller.abort());
        state.aiAltControllers.clear();
        state.mediaControllers.forEach((controller) => controller.abort());
        state.mediaControllers.clear();
        state.body.classList.remove('is-media-dragover');
        clearBoundaryCaret(state.body);
        clearSyntheticBoundaryCaret(state.body);
        state.body.querySelectorAll('.has-leading-boundary-caret').forEach(clearBoundaryCaret);
        clearAiChangeMarks(state.body);
        if (state.dateInput) state.dateInput.hidden = true;
        if (state.dateButton) state.dateButton.hidden = true;
        state.card.querySelector('.post-inplace-date-now')?.setAttribute('hidden', '');
        unsetEditable(state.title);
        unsetEditable(state.body);
        restoreEditableBodyStyles(state);
        restoreHeadingLink(state);
        if (state.footSpacer) state.footSpacer.remove();
        state.fieldSurfaces?.destroy();
        state.card.classList.remove('is-editing');
        state.card.removeAttribute('aria-busy');
        clearStatus(state.card);
        clearError(state.form);
        toggleEditingTools(state.card, false);
        editorStates.delete(state.card);
    }

    function editorElements(card) {
        const form = card.querySelector(':scope > .post-inplace-edit-form');
        const title = card.querySelector(':scope > :is(.post.head, h1) [data-post-inplace-title]');
        const body = card.querySelector(':scope > .post.body[data-post-inplace-body]');
        const tags = card.querySelector(':scope > .post.foot [data-post-inplace-tags-values]');
        const tagsHost = tags?.closest('.post-foot-tags');
        const foot = tags?.closest('.post.foot');
        const titleField = form?.elements.namedItem('title');
        const bodyField = form?.elements.namedItem('body');
        const tagsField = form?.elements.namedItem('tags');
        const publishedAtField = form?.elements.namedItem('published_at');
        const slugField = form?.elements.namedItem('slug');
        const uploadedMediaField = form?.elements.namedItem('uploaded_media_ids');
        const dateInput = card.querySelector(':scope > .post.time > .post-inplace-datetime');
        const dateButton = card.querySelector(':scope > .post.time > .post-inplace-date-button');
        const time = card.querySelector(':scope > .post.time > time');
        if (
            !(form instanceof HTMLFormElement)
            || !(title instanceof HTMLElement)
            || !(body instanceof HTMLElement)
            || !(titleField instanceof HTMLInputElement)
            || !(bodyField instanceof HTMLTextAreaElement)
        ) {
            return null;
        }
        if (card.hasAttribute('data-tag-id')) {
            return {isTag: true, form, title, body, titleField, bodyField};
        }
        if (
            !(tags instanceof HTMLElement)
            || !(tagsHost instanceof HTMLElement)
            || !(foot instanceof HTMLElement)
            || !(tagsField instanceof HTMLInputElement)
            || !(publishedAtField instanceof HTMLInputElement)
            || !(uploadedMediaField instanceof HTMLInputElement)
            || !(dateInput instanceof HTMLInputElement)
            || !(dateButton instanceof HTMLButtonElement)
            || !(time instanceof HTMLTimeElement)
        ) {
            return null;
        }
        return {
            form,
            title,
            body,
            tags,
            tagsHost,
            foot,
            titleField,
            bodyField,
            tagsField,
            publishedAtField,
            slugField,
            uploadedMediaField,
            dateInput,
            dateButton,
            time,
        };
    }

    function closeEditor(card, restoreFocus, discard = false) {
        const state = editorStates.get(card);
        if (!state) {
            return true;
        }
        // Switching editors must retain the latest text, not merely an older
        // copy from before storage became unavailable or the draft grew too big.
        if (!discard && editorHasUnsavedChanges(state) && !state.recovery?.persist()) {
            if (state.isTag) {
                requestCloseEditor(card, restoreFocus);
                return false;
            }
            showEditorStatus(state, editorConfig().recoveryUnavailable || 'Unable to save a local copy. Keep this tab open.', true);
            return false;
        }

        const creating = state.creating;
        if (state.recovery?.stop(discard)) {
            // Uploaded files referenced by a saved local copy must survive reload
            // or switching editors. The server still bounds pending-media lifetime.
            state.uploadedMediaIds.clear();
        }
        releasePendingMedia(state);
        state.title.innerHTML = state.originalTitleHtml;
        state.body.innerHTML = state.originalBody;
        restoreTypographicNoBreaks(state.body, state.originalNoBreaks, false);
        state.titleField.value = state.originalTitle;
        state.bodyField.value = state.originalBody;
        if (!state.isTag) {
            state.tags.innerHTML = state.originalTagsHtml;
            state.tagsHost.classList.toggle('is-empty', state.originalTags === '');
            state.tagsField.value = state.originalTags;
            state.publishedAtField.value = String(state.originalPublishedAt);
            if (state.slugField) state.slugField.value = state.originalSlug;
            state.time.dateTime = state.originalTimeDateTime;
            state.time.textContent = state.originalTimeText;
        }
        stopEditing(state);
        state.form.reset();
        clearError(state.form);
        enhanceWidgets(state.body);
        unlock();

        refreshPostRecoveryOffers();

        if (creating) {
            card.remove();
            if (restoreFocus) {
                document.querySelector('.post-create-start')?.focus();
            }
            return true;
        }

        if (restoreFocus) {
            postToolsFocusTarget(card, '.post-edit-start')?.focus();
        }
        return true;
    }

    function closeConfirmation(card, restoreFocus) {
        const confirmation = card.querySelector(':scope > .post-delete-confirmation');
        if (!confirmation) {
            return;
        }
        if (confirmation instanceof HTMLDialogElement && confirmation.open) {
            confirmation.close();
        }
        confirmation.hidden = true;
        card.classList.remove('is-confirming');
        clearError(confirmation);
        if (restoreFocus) {
            postToolsFocusTarget(card, '.post-delete-start')?.focus();
        }
        unlock();
    }

    function closeOtherCards(activeCard) {
        if (Array.from(document.querySelectorAll('.post-card.is-editing')).some((card) => (
            card !== activeCard && editorStates.get(card)?.submitting
        ))) {
            return false;
        }
        for (const card of document.querySelectorAll('.post-card.is-editing, .post-card.is-confirming')) {
            if (card === activeCard) {
                continue;
            }
            if (!closeEditor(card, false)) return false;
            closeConfirmation(card, false);
        }
        return true;
    }

    function beginEdit(link) {
        const card = cardFor(link);
        if (!card) {
            return false;
        }
        if (editorStates.has(card)) {
            return true;
        }
        showPostSaveFeedback(card);
        postSaveAnnouncement();

        const elements = editorElements(card);
        if (!elements) {
            return false;
        }

        if (!closeOtherCards(card)) {
            return false;
        }
        closeConfirmation(card, false);
        clearError(elements.form);
        clearStatus(card);

        const titleLink = elements.title.closest('a');
        const state = {
            ...elements,
            card,
            originalTitle: elements.titleField.value,
            originalTitleHtml: elements.title.innerHTML,
            originalTitleText: elements.title.textContent || '',
            originalBody: elements.bodyField.value,
            originalNoBreaks: new Set(Array.from(elements.body.querySelectorAll('nobr'), (word) => word.textContent)),
            originalTags: elements.tagsField?.value,
            originalTagsHtml: elements.tags?.innerHTML,
            originalPublishedAt: Number(elements.publishedAtField?.value),
            originalSlug: elements.slugField?.value || '',
            originalDateInputValue: '',
            originalEditableBodyHtml: '',
            originalTimeDateTime: elements.time?.dateTime,
            originalTimeText: elements.time?.textContent || '',
            titleDirty: false,
            bodyDirty: false,
            tagsDirty: false,
            dateDirty: false,
            floatingDate: card.hasAttribute('data-post-creating') || card.classList.contains('is-draft-preview'),
            autoDate: card.hasAttribute('data-post-creating') || card.dataset.postDateMode === 'now',
            creating: card.hasAttribute('data-post-creating'),
            requestId: card.hasAttribute('data-post-creating') ? window.RegisterEditorStorage.recordId() : null,
            mediaUploads: new Set(),
            mediaControllers: new Set(),
            imageUploadTail: Promise.resolve(),
            uploadedMediaIds: new Set(),
            recoveryMediaIds: new Set(),
            mediaCaptionEditors: new Map(),
            contextMenu: null,
            imageCaptionEditor: null,
            aiController: null,
            aiAltControllers: new Set(),
            aiAltTasks: new Set(),
            aiAltImages: new WeakMap(),
            aiAltFailures: new WeakSet(),
            aiAltTail: Promise.resolve(),
            aiAltPending: 0,
            aiAltStatusPending: 0,
            discardConfirmation: null,
            submitting: false,
            titleLink,
            titleLinkHadHref: titleLink?.hasAttribute('href') || false,
            titleLinkHref: titleLink?.getAttribute('href') || '',
            footSpacer: elements.isTag ? null : createFootHeightSpacer(elements.foot),
            detachedBodyStyles: detachEditableBodyStyles(elements.body),
        };

        destroyWidgets(elements.body);
        elements.body.innerHTML = window.RegisterEditorHtmlBlocks.editableHtml(state.originalBody);
        restoreTypographicNoBreaks(elements.body, state.originalNoBreaks);
        prepareEditableMedia(elements.body);
        state.originalEditableBodyHtml = editableBodyHtml(state);
        elements.tags?.replaceChildren();
        if (state.titleLinkHadHref) {
            titleLink.removeAttribute('href');
        }

        editorStates.set(card, state);
        if (state.isTag) {
            setEditable(elements.title, elements.title.dataset.placeholder, false);
            setEditable(elements.body, elements.body.dataset.placeholder, true);
        } else {
            setEditable(elements.title, editorConfig().titleLabel || 'Title', false);
            setEditable(elements.body, editorConfig().bodyLabel || 'Post text', true);
            elements.title.dataset.placeholder = editorConfig().titlePlaceholder || '';
            elements.dateInput.value = localDateTimeValue(state.originalPublishedAt);
            state.originalDateInputValue = elements.dateInput.value;
            elements.dateInput.hidden = false;
            elements.dateButton.hidden = false;
            state.tagEditor = createTagEditor(state);
            updateDateClock(state);
            if (state.floatingDate) state.dateClockTimer = setInterval(() => updateDateClock(state), 1000);
        }
        if (state.creating) {
            let operation = state.form.elements.namedItem('request_id');
            if (!operation) {
                operation = document.createElement('input');
                operation.type = 'hidden';
                operation.name = 'request_id';
                state.form.append(operation);
            }
            operation.value = state.requestId;
        }
        if (!state.creating && !state.isTag) {
            elements.foot.append(state.footSpacer);
        }
        card.classList.add('is-editing');
        state.fieldSurfaces = createEditorFieldSurfaces(state);
        applyShortcutHints(card);
        toggleEditingTools(card, true);
        document.execCommand('defaultParagraphSeparator', false, 'p');
        if (!state.isTag) {
            state.htmlBlocks = window.RegisterEditorHtmlBlocks.create(state, {
                config: editorConfig,
                focusAfter: node => focusAfterHtmlBlock(state, node),
            });
            state.htmlBlocks.prepare();
        }
        state.history = createBodyHistory(state, () => {
            state.htmlBlocks?.prepare();
            restoreInlineCodeBoundary(state);
        });
        state.titleHistory = createFieldHistory(state, elements.title, new AbortController(), () => {
            state.titleDirty = true;
        });
        if (!state.isTag) startPostRecovery(state);
        focusEdge(elements.title, true);
        if (state.isTag) return true;
        startReadability(state);
        queueMicrotask(() => {
            if (editorStates.get(card) === state) {
                generateMissingImageAlts(state);
            }
        });

        return true;
    }

    function beginCreate(button) {
        const slot = button.closest('[data-post-create-slot]')
            || document.querySelector('[data-post-create-slot]');
        const existing = document.querySelector('.post-card[data-post-creating]');
        if (existing instanceof HTMLElement) {
            const state = editorStates.get(existing);
            state?.title.focus();
            return true;
        }
        const template = slot?.querySelector('.post-create-template');
        if (!(slot instanceof HTMLElement) || !(template instanceof HTMLTemplateElement)) {
            return false;
        }

        const fragment = template.content.cloneNode(true);
        const card = fragment.querySelector('.post-card[data-post-creating]');
        const edit = card?.querySelector('.post-edit-start');
        if (!(card instanceof HTMLElement) || !(edit instanceof HTMLElement)) {
            return false;
        }
        const host = document.querySelector('.live-post-feed')
            || document.querySelector('.tag-post-list')
            || document.querySelector('#content');
        if (!(host instanceof HTMLElement)) {
            return false;
        }

        const publishedAt = Math.floor(Date.now() / 1000);
        const publishedAtField = card.querySelector(
            ':scope > .post-inplace-edit-form input[name="published_at"]',
        );
        const time = card.querySelector(':scope > .post.time > time');
        if (!(publishedAtField instanceof HTMLInputElement) || !(time instanceof HTMLTimeElement)) {
            return false;
        }
        const publicationDate = new Date(publishedAt * 1000);
        publishedAtField.value = String(publishedAt);
        publishedAtField.defaultValue = publishedAtField.value;
        time.dateTime = publicationDate.toISOString();
        time.textContent = dateTimeText(
            publicationDate,
            time.dataset.locale || document.documentElement.lang,
        );
        time.dataset.localTimeReady = '1';

        host.prepend(fragment);
        if (!beginEdit(edit)) {
            card.remove();
            return false;
        }

        return true;
    }

    function beginDelete(button) {
        const card = cardFor(button);
        const confirmation = card?.querySelector(':scope > .post-delete-confirmation');
        if (!card || !confirmation) {
            return;
        }

        if (editorStates.get(card)?.submitting || !closeOtherCards(card)) {
            return;
        }
        if (!closeEditor(card, false)) return;
        closePostToolsMenu(card.querySelector(':scope > .post-inplace-tools'), false);
        card.classList.add('is-confirming');
        confirmation.hidden = false;
        if (confirmation instanceof HTMLDialogElement && !confirmation.open) {
            confirmation.showModal();
        }
        clearError(confirmation);
        clearStatus(card);
        confirmation.querySelector('.post-delete-cancel')?.focus();
    }

    function syncEditor(state) {
        finishImageCaptionEditing(state, true, false);
        finishInlineMediaCaptions(state);
        closeContextMenu(state, false);
        if (normalizeMediaBodyStructure(state.body)) {
            state.bodyDirty = true;
        }
        if (state.isTag) {
            state.titleField.value = state.titleDirty
                ? (state.title.textContent || '').replace(/\u00a0/gu, ' ').trim()
                : state.originalTitle;
            state.bodyField.value = state.bodyDirty ? editableBodyHtml(state) : state.originalBody;
            if (state.bodyDirty && !state.body.textContent.trim() && !state.body.querySelector('img, video, audio, hr, iframe')) {
                state.bodyField.value = '';
            }
            return true;
        }
        const titleSource = state.titleDirty ? (state.title.textContent || '') : state.originalTitle;
        const title = titleSource
            .replace(/\u00a0/gu, ' ')
            .replace(/\s+/gu, ' ')
            .trim();
        if (title === '' || Array.from(title).length > 255) {
            showError(state.form, editorConfig().invalidContent || editorConfig().editError || 'Invalid post content.');
            focusEdge(state.title, true);
            return false;
        }

        if (state.titleDirty) {
            state.titleHistory?.before();
            state.title.textContent = title;
            state.titleHistory?.record();
        }
        state.titleField.value = title;
        state.bodyField.value = state.bodyDirty ? editableBodyHtml(state) : state.originalBody;

        const publishedAt = editorPublishedAt(state);
        if (!Number.isInteger(publishedAt) || publishedAt < 1 || publishedAt > 4102444799) {
            showError(state.form, editorConfig().invalidContent || editorConfig().editError || 'Invalid post content.');
            state.dateInput.focus();
            return false;
        }
        state.publishedAtField.value = String(publishedAt);

        const tags = state.tagEditor.sync();
        if (tags === null) {
            showError(state.form, editorConfig().invalidTags || editorConfig().editError || 'Invalid post tags.');
            state.tagEditor.focus();
            return false;
        }
        const tagValue = tags.join(', ');
        state.tagsHost.classList.toggle('is-empty', tagValue === '');
        state.tagsField.value = tagValue;
        // The server uses this list to discard unused uploads on save. Used
        // media is registered from the body, including files shared by recovery.
        state.uploadedMediaField.value = releasableMediaIds(state).join(',');
        return true;
    }

    function mediaKindForFile(file) {
        const dot = file.name.lastIndexOf('.');
        const extension = dot >= 0 ? file.name.slice(dot + 1).toLowerCase() : '';
        const type = file.type.toLowerCase();
        const imageType = type === '' || type.startsWith('image/')
            || (extension === 'svg' && ['application/xml', 'text/xml'].includes(type));
        if (imageExtensions.has(extension) && imageType) {
            return 'image';
        }
        if (
            audioExtensions.has(extension)
            && (type === '' || type.startsWith('audio/') || type === 'application/ogg')
        ) {
            return 'audio';
        }
        return null;
    }

    function mediaMessage(template, fileName) {
        return String(template || '').replace('%s', fileName);
    }

    function createMediaUploadPending(state, file, kind) {
        if (kind !== 'image') {
            const element = document.createElement('span');
            const message = mediaMessage(
                editorConfig().mediaUploading || 'Uploading “%s”…',
                file.name,
            );
            element.className = 'post-media-upload';
            element.contentEditable = 'false';
            element.dataset.mediaKind = kind;
            element.setAttribute('role', 'status');
            element.setAttribute('aria-label', message);
            element.textContent = message;
            return {
                element,
                image: null,
                progress: null,
                progressMessage: null,
                previewUrl: null,
            };
        }

        const vector = /\.svg$/iu.test(file.name);
        // A dropped SVG can have an empty or generic XML MIME type. The blob URL
        // needs the image MIME type before the optimizer or upload has started.
        const preview = vector && file.type !== 'image/svg+xml'
            ? file.slice(0, file.size, 'image/svg+xml') : file;
        const previewUrl = URL.createObjectURL(preview);
        const image = document.createElement('img');
        image.className = 'post-media-image';
        if (vector) image.classList.add('post-media-vector');
        image.setAttribute('src', previewUrl);
        image.setAttribute('alt', '');
        image.setAttribute('decoding', 'async');

        const progressMessage = document.createElement('span');
        progressMessage.className = 'post-media-processing-message';
        const progress = document.createElement('span');
        progress.className = 'post-media-processing-progress';
        progress.setAttribute('role', 'status');
        progress.setAttribute('aria-live', 'polite');
        progress.append(progressMessage);

        const element = document.createElement('div');
        element.className = 'post-picture post-media-picture is-processing';
        element.contentEditable = 'false';
        element.dataset.mediaKind = kind;
        element.append(image, progress);

        const pending = {
            element,
            image,
            progress,
            progressMessage,
            previewUrl,
        };
        updateMediaUploadPending(
            pending,
            mediaMessage(editorConfig().mediaQueued || 'Queued: “%s”', file.name),
            'queued',
        );
        return pending;
    }

    function updateMediaUploadPending(pending, message, stage) {
        pending.element.dataset.mediaStage = stage;
        if (pending.progress instanceof HTMLElement && pending.progressMessage instanceof HTMLElement) {
            pending.progressMessage.textContent = message;
            pending.progress.setAttribute('aria-label', message);
            return;
        }
        pending.element.textContent = message;
        pending.element.setAttribute('aria-label', message);
    }

    function releaseMediaUploadPreview(pending) {
        if (typeof pending.previewUrl !== 'string' || pending.previewUrl === '') {
            return;
        }
        URL.revokeObjectURL(pending.previewUrl);
        pending.previewUrl = null;
    }

    async function revealProcessedImage(pending) {
        if (pending.progress instanceof HTMLElement) {
            pending.progress.classList.add('is-finishing');
            const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true;
            await new Promise((resolve) => window.setTimeout(resolve, reduceMotion ? 0 : 180));
            pending.progress.remove();
        }
        pending.element.classList.remove('is-processing');
        pending.element.removeAttribute('contenteditable');
        pending.element.removeAttribute('data-media-kind');
        pending.element.removeAttribute('data-media-stage');
    }

    function applyImageMediaPayload(pending, payload) {
        const image = pending.image;
        if (!(image instanceof HTMLImageElement)) {
            throw new Error('The image preview is unavailable.');
        }
        image.dataset.postMediaId = String(payload.media_id);
        if (payload.persistent_identity === true) image.dataset.postMediaIdentity = '1';
        if (Number.isInteger(payload.width) && payload.width > 0) {
            image.setAttribute('width', String(payload.width));
        }
        if (Number.isInteger(payload.height) && payload.height > 0) {
            image.setAttribute('height', String(payload.height));
        }
        return image;
    }

    function bodyRange(state, candidate = null) {
        if (candidate instanceof Range && state.body.contains(candidate.commonAncestorContainer)) {
            const range = candidate.cloneRange();
            range.collapse(true);
            return range;
        }

        const range = document.createRange();
        range.selectNodeContents(state.body);
        range.collapse(false);
        return range;
    }

    function bodyRangeFromPoint(state, clientX, clientY) {
        let range = null;
        if (typeof document.caretPositionFromPoint === 'function') {
            const position = document.caretPositionFromPoint(clientX, clientY);
            if (position) {
                range = document.createRange();
                range.setStart(position.offsetNode, position.offset);
                range.collapse(true);
            }
        } else if (typeof document.caretRangeFromPoint === 'function') {
            range = document.caretRangeFromPoint(clientX, clientY);
        }

        return bodyRange(state, range);
    }

    function createAudioMediaElement(payload, file) {
        const audio = document.createElement('audio');
        audio.className = 'post-media-audio';
        audio.setAttribute('src', payload.url);
        audio.setAttribute('preload', 'metadata');
        audio.setAttribute('controls', '');
        audio.setAttribute('data-register-audio-native', '');
        audio.dataset.postMediaId = String(payload.media_id);
        if (payload.persistent_identity === true) audio.dataset.postMediaIdentity = '1';
        audio.dataset.title = typeof payload.name === 'string' && payload.name !== ''
            ? payload.name
            : file.name;
        return audio;
    }

    function inlineMediaCaptionText(caption) {
        const text = typeof caption.innerText === 'string' ? caption.innerText : caption.textContent;
        return String(text || '').replace(/\r\n?/gu, '\n').trim();
    }

    function inlineMediaCaptionPlaceholder() {
        return editorConfig().mediaCaptionPlaceholder || 'Add a caption…';
    }

    function clearInlineMediaCaptionAttributes(caption) {
        caption.classList.remove('is-editing-inline-caption', 'is-inline-caption-entry');
        if (caption.getAttribute('class') === '') {
            caption.removeAttribute('class');
        }
        caption.removeAttribute('contenteditable');
        caption.removeAttribute('role');
        caption.removeAttribute('aria-label');
        caption.removeAttribute('aria-multiline');
        caption.removeAttribute('spellcheck');
        caption.removeAttribute('data-placeholder');
        caption.removeAttribute('tabindex');
    }

    function configureInlineMediaCaptionEntry(caption, placeholder) {
        clearInlineMediaCaptionAttributes(caption);
        caption.classList.add('is-inline-caption-entry');
        caption.setAttribute('contenteditable', 'false');
        caption.setAttribute('role', 'button');
        caption.setAttribute('aria-label', placeholder);
        caption.setAttribute('tabindex', '0');
        caption.dataset.placeholder = placeholder;
    }

    function prepareInlineMediaCaptionEntries(root) {
        const placeholder = inlineMediaCaptionPlaceholder();
        root.querySelectorAll('.post-media-picture').forEach((picture) => {
            if (!picture.querySelector('img') || picture.classList.contains('is-processing')) {
                return;
            }
            let caption = picture.querySelector(
                ':scope > .post-caption:not(.post-media-overlay-caption), '
                + ':scope > figcaption:not(.post-media-overlay-caption)',
            );
            if (!(caption instanceof HTMLElement)) {
                caption = document.createElement('div');
                caption.className = 'post-caption';
                picture.append(caption);
            }
            if (!caption.classList.contains('is-editing-inline-caption')) {
                configureInlineMediaCaptionEntry(caption, placeholder);
            }
        });
    }

    function finishInlineMediaCaption(state, caption, restoreFocus = false) {
        const editor = state.mediaCaptionEditors.get(caption);
        if (!editor || !(editor.controller instanceof AbortController)) {
            return;
        }
        state.mediaCaptionEditors.delete(caption);
        editor.controller.abort();
        editor.history?.destroy();
        const selection = window.getSelection();
        const selectionWasInside = Boolean(selection?.anchorNode && caption.contains(selection.anchorNode));
        if (document.activeElement === caption) {
            caption.blur();
        }
        if (selectionWasInside) {
            selection?.removeAllRanges();
        }

        const text = inlineMediaCaptionText(caption);
        caption.textContent = text;
        configureInlineMediaCaptionEntry(
            caption,
            editorConfig().mediaCaptionPlaceholder || 'Add a caption…',
        );
        if (editor.bodyContentEditable === null) {
            state.body.removeAttribute('contenteditable');
        } else {
            state.body.setAttribute('contenteditable', editor.bodyContentEditable);
        }
        if (text !== editor.original) {
            markBodyChanged(state);
        }
        // History was suspended even for an unchanged caption. Retain async
        // changes that arrived during the session before the next undo.
        if (restoreFocus) {
            const media = caption.closest('.post-media-picture');
            if (!(media instanceof HTMLElement) || !focusAfterMedia(state.body, media)) {
                focusEdge(state.body, true);
            }
        }
        state.history?.record();
    }

    function finishInlineMediaCaptions(state) {
        Array.from(state.mediaCaptionEditors.keys()).forEach((caption) => {
            finishInlineMediaCaption(state, caption, false);
        });
    }

    function beginInlineMediaCaption(state, caption) {
        if (state.mediaCaptionEditors.has(caption)) {
            focusInlineMediaCaption(state, caption);
            return;
        }
        finishInlineMediaCaptions(state);
        finishImageCaptionEditing(state, true, false);
        state.history?.before();
        const controller = new AbortController();
        const placeholder = editorConfig().mediaCaptionPlaceholder || 'Add a caption…';
        const original = inlineMediaCaptionText(caption);
        const editor = {
            controller,
            original,
            bodyContentEditable: state.body.getAttribute('contenteditable'),
        };
        state.mediaCaptionEditors.set(caption, editor);
        // Give Select All its own editing host. Native undo can still cross host
        // boundaries in Firefox, so keep a separate bounded caption history too.
        state.body.setAttribute('contenteditable', 'false');
        clearInlineMediaCaptionAttributes(caption);
        caption.classList.add('is-editing-inline-caption');
        caption.setAttribute('contenteditable', 'true');
        caption.setAttribute('role', 'textbox');
        caption.setAttribute('aria-label', placeholder);
        caption.setAttribute('aria-multiline', 'true');
        caption.setAttribute('spellcheck', 'true');
        caption.setAttribute('tabindex', '0');
        caption.dataset.placeholder = placeholder;
        editor.history = createFieldHistory(state, caption, controller);
        const selectionIsInside = () => {
            const selection = window.getSelection();
            const range = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
            return Boolean(
                range
                && caption.contains(range.startContainer)
                && caption.contains(range.endContainer)
            );
        };
        const keydown = (event) => {
            if (!selectionIsInside()) {
                return;
            }
            if (selectInlineMediaForDeletion(event, state, caption)
                || moveFromInlineMediaCaption(event, state, caption)) {
                return;
            }
            if (
                event.key === 'Escape'
                || (event.key === 'Enter' && !event.shiftKey && !event.isComposing)
            ) {
                event.preventDefault();
                event.stopPropagation();
                finishInlineMediaCaption(state, caption, true);
                return;
            }
            if (event.key === 'Enter' && event.shiftKey && !event.isComposing) {
                event.preventDefault();
                event.stopPropagation();
                document.execCommand('insertLineBreak');
            }
        };
        const paste = (event) => {
            if (!selectionIsInside()) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            // insertText creates P blocks for newlines in a DIV editing host.
            // innerText then counts their paragraph gaps as extra blank lines.
            const text = (event.clipboardData?.getData('text/plain') || '').replace(/\r\n?/gu, '\n');
            const html = text.replace(/&/gu, '&amp;').replace(/</gu, '&lt;').replace(/>/gu, '&gt;')
                .replace(/\n/gu, '<br>');
            document.execCommand('insertHTML', false, html);
        };
        const beforeinput = (event) => {
            selectInlineMediaForDeletion(event, state, caption);
        };
        caption.addEventListener('keydown', keydown, {signal: controller.signal});
        caption.addEventListener('beforeinput', beforeinput, {signal: controller.signal});
        caption.addEventListener('paste', paste, {signal: controller.signal});
        caption.addEventListener('blur', () => {
            window.setTimeout(() => {
                if (state.mediaCaptionEditors.has(caption) && document.activeElement !== caption) {
                    finishInlineMediaCaption(state, caption, false);
                }
            }, 0);
        }, {signal: controller.signal});
        // Retain selection-based routing for browsers that deliver caption keys
        // or clipboard events through the outer body.
        state.body.addEventListener('keydown', keydown, {signal: controller.signal});
        state.body.addEventListener('beforeinput', beforeinput, {signal: controller.signal});
        state.body.addEventListener('paste', paste, {signal: controller.signal});
    }

    function selectInlineMediaForDeletion(event, state, caption) {
        if (event.defaultPrevented || !event.cancelable || event.isComposing
            || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey
            || (event.key !== 'Backspace' && event.inputType !== 'deleteContentBackward')) return false;
        const selection = window.getSelection();
        const range = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
        if (!range?.collapsed || !caption.contains(range.startContainer)) return false;
        const prefix = range.cloneRange();
        prefix.selectNodeContents(caption);
        prefix.setEnd(range.startContainer, range.startOffset);
        if (prefix.toString() !== '' || prefix.cloneContents().querySelector('br')) return false;
        const media = caption.closest('.post-media-picture');
        if (!isMediaBoundaryElement(state.body, media)) return false;

        event.preventDefault();
        event.stopPropagation();
        finishInlineMediaCaption(state, caption, false);
        return selectMediaForDeletion(state.body, media);
    }

    function selectionStartsAt(element) {
        const selection = window.getSelection();
        if (!selection || selection.rangeCount !== 1) {
            return false;
        }
        const range = selection.getRangeAt(0);
        if (!range.collapsed || !element.contains(range.startContainer)) {
            return false;
        }
        if (inlineMediaCaptionText(element) === '') {
            return true;
        }

        const prefix = document.createRange();
        prefix.selectNodeContents(element);
        prefix.setEnd(range.startContainer, range.startOffset);
        return prefix.toString() === '';
    }

    function selectionEndsAt(element) {
        const selection = window.getSelection();
        if (!selection || selection.rangeCount !== 1) {
            return false;
        }
        const range = selection.getRangeAt(0);
        if (!range.collapsed || !element.contains(range.endContainer)) {
            return false;
        }
        if (inlineMediaCaptionText(element) === '') {
            return true;
        }

        const suffix = document.createRange();
        suffix.selectNodeContents(element);
        suffix.setStart(range.endContainer, range.endOffset);
        return suffix.toString() === '';
    }

    function moveFromLeadingMediaCaption(event, state, caption) {
        if (
            (event.key !== 'ArrowUp' && event.key !== 'ArrowLeft')
            || event.altKey
            || event.ctrlKey
            || event.metaKey
            || event.shiftKey
            || event.isComposing
            || !selectionStartsAt(caption)
        ) {
            return false;
        }

        const media = caption.closest('.post-media-picture');
        if (!(media instanceof HTMLElement) || leadingMediaIndex(state.body, media) < 0) {
            return false;
        }

        event.preventDefault();
        event.stopPropagation();
        finishInlineMediaCaption(state, caption, false);
        focusBeforeLeadingMedia(state.body, media);
        revealBoundaryCaret(state.body);
        return true;
    }

    function moveFromInlineMediaCaption(event, state, caption) {
        if (moveFromLeadingMediaCaption(event, state, caption)) {
            return true;
        }
        if (
            (event.key !== 'ArrowDown' && event.key !== 'ArrowRight')
            || event.altKey
            || event.ctrlKey
            || event.metaKey
            || event.shiftKey
            || event.isComposing
            || !selectionEndsAt(caption)
        ) {
            return false;
        }

        const media = caption.closest('.post-media-picture');
        if (!(media instanceof HTMLElement) || media.parentElement !== state.body) {
            return false;
        }

        event.preventDefault();
        event.stopPropagation();
        finishInlineMediaCaption(state, caption, false);
        focusAfterMedia(state.body, media);
        revealBoundaryCaret(state.body);
        return true;
    }

    function moveFromBodyMediaBoundary(event, state) {
        if (
            (event.key !== 'ArrowUp' && event.key !== 'ArrowDown' && event.key !== 'ArrowRight')
            || event.altKey
            || event.ctrlKey
            || event.metaKey
            || event.shiftKey
            || event.isComposing
            || event.target !== state.body
        ) {
            return false;
        }

        const selection = window.getSelection();
        if (!selection || selection.rangeCount !== 1) {
            return false;
        }
        const range = selection.getRangeAt(0);
        const media = event.key === 'ArrowUp'
            ? mediaBesideCaret(state.body, range, -1)
            : mediaBoundaryAtRange(state.body, range)
                || (event.key === 'ArrowDown' ? mediaBesideCaret(state.body, range, 1) : null);
        if (!(media instanceof HTMLElement)) {
            return false;
        }

        event.preventDefault();
        event.stopPropagation();
        if (event.key === 'ArrowUp') {
            focusBeforeMedia(state.body, media);
            revealBoundaryCaret(state.body);
            return true;
        }
        if (event.key === 'ArrowDown') {
            focusAfterMedia(state.body, media);
            revealBoundaryCaret(state.body);
            return true;
        }
        const caption = media.querySelector(
            ':scope > .post-caption:not(.post-media-overlay-caption), '
            + ':scope > figcaption:not(.post-media-overlay-caption)',
        );
        if (caption instanceof HTMLElement) {
            beginInlineMediaCaption(state, caption);
            focusInlineMediaCaption(state, caption);
        } else {
            focusAfterMedia(state.body, media);
        }
        return true;
    }

    function keepCaretInTrailingEmptyParagraph(event, state) {
        if (
            event.key !== 'ArrowDown'
            || event.altKey
            || event.ctrlKey
            || event.metaKey
            || event.shiftKey
            || event.isComposing
            || event.target !== state.body
        ) {
            return false;
        }

        const selection = window.getSelection();
        const range = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
        if (!range?.collapsed) {
            return false;
        }
        const paragraph = topLevelBodyChild(state.body, range.startContainer);
        if (
            !editorBoundaryParagraphIsEmpty(paragraph)
            || Array.from(state.body.childNodes)
                .slice(Array.from(state.body.childNodes).indexOf(paragraph) + 1)
                .some((node) => !boundaryNodeIsEmpty(node))
        ) {
            return false;
        }

        // Opera/Chromium can move the selection out of the editing host when
        // ArrowDown is pressed on its last empty line. Keep that final body line
        // active so the next typed character cannot disappear into the page.
        event.preventDefault();
        event.stopPropagation();
        state.body.focus({preventScroll: true});
        const caret = document.createRange();
        caret.selectNodeContents(paragraph);
        caret.collapse(true);
        selection.removeAllRanges();
        selection.addRange(caret);
        syncBoundaryCaret();
        revealBoundaryCaret(state.body);
        return true;
    }

    function moveFromMediaSideClick(event, state) {
        if (
            event.button !== 0
            || event.altKey
            || event.ctrlKey
            || event.metaKey
            || event.shiftKey
            || event.target !== state.body
        ) {
            return false;
        }

        const media = Array.from(state.body.childNodes).find((node) => {
            if (!isMediaBoundaryElement(state.body, node)) {
                return false;
            }
            const bounds = node.getBoundingClientRect();
            return event.clientY >= bounds.top && event.clientY <= bounds.bottom;
        });
        if (!(media instanceof HTMLElement)) {
            return false;
        }

        // A click beside a block image has no meaningful horizontal text
        // position. Chromium-based browsers can nevertheless paint a native
        // caret at the image's top-right DOM boundary. Treat the surrounding
        // whitespace as the ordinary line after the image instead. This runs
        // on pointerdown so the browser cannot overwrite the corrected range
        // with its own boundary selection before the subsequent click.
        event.preventDefault();
        focusAfterMedia(state.body, media);
        return true;
    }

    function focusInlineMediaCaption(state, caption) {
        clearBoundaryCaret(state.body);
        clearSyntheticBoundaryCaret(state.body);
        state.body.querySelectorAll('.has-leading-boundary-caret').forEach(clearBoundaryCaret);
        if (!caption.isConnected || !state.mediaCaptionEditors.has(caption)) {
            return;
        }
        caption.focus({preventScroll: true});
        const selection = window.getSelection();
        if (!selection) {
            return;
        }
        const range = document.createRange();
        range.selectNodeContents(caption);
        range.collapse(false);
        selection.removeAllRanges();
        selection.addRange(range);
    }

    function startMediaUpload(state, file, kind, pending) {
        const token = state.form.elements.namedItem('inplace_token');
        const controller = new AbortController();
        const formData = new FormData();
        formData.append('inplace_action', 'media');
        formData.append('inplace_token', token instanceof HTMLInputElement ? token.value : '');
        state.mediaControllers.add(controller);

        const run = async () => {
            let completed = null;
            try {
                if (controller.signal.aborted) {
                    throw new DOMException('Media upload was cancelled.', 'AbortError');
                }
                let uploadFile = file;
                let uploadName = file.name;
                if (kind === 'image') {
                    const optimizingMessage = mediaMessage(
                        editorConfig().mediaOptimizing || 'Optimizing “%s”…',
                        file.name,
                    );
                    updateMediaUploadPending(pending, optimizingMessage, 'optimizing');
                    const optimizer = await loadImageOptimizer();
                    const optimized = await optimizer.optimizeImage(file, {
                        signal: controller.signal,
                    });
                    uploadFile = optimized.blob;
                    uploadName = `image${optimized.retina ? '@2x' : ''}.${optimized.extension}`;
                    formData.append('media_retina', optimized.retina ? '1' : '0');
                    formData.append('media_width', String(optimized.width));
                    formData.append('media_height', String(optimized.height));
                    formData.append('media_display_width', String(optimized.displayWidth));
                    formData.append('media_display_height', String(optimized.displayHeight));
                }

                const publishedAt = editorPublishedAt(state);
                if (!Number.isInteger(publishedAt) || publishedAt < 1 || publishedAt > 4102444799) {
                    throw new Error(editorConfig().invalidContent || 'Invalid post content.');
                }
                const uploadingMessage = mediaMessage(
                    editorConfig().mediaUploading || 'Uploading “%s”…',
                    file.name,
                );
                updateMediaUploadPending(pending, uploadingMessage, 'uploading');
                formData.append('published_at', String(publishedAt));
                formData.append('media', uploadFile, uploadName);

                const {response, data: payload} = await window.RegisterEditorRequest.requestJson(state.form.action, {
                    method: 'POST',
                    body: formData,
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    signal: controller.signal,
                }, {timeoutMs: editorConfig().saveTimeoutMs, timeoutMessage: editorConfig().saveTimeout});

                if (
                    !response.ok
                    || !payload
                    || payload.success !== true
                    || payload.action !== 'media'
                    || payload.kind !== kind
                    || !Number.isInteger(payload.media_id)
                    || payload.media_id <= 0
                    || typeof payload.url !== 'string'
                    || payload.url === ''
                    || (kind === 'image' && (
                        !Number.isInteger(payload.width)
                        || payload.width <= 0
                        || !Number.isInteger(payload.height)
                        || payload.height <= 0
                    ))
                ) {
                    throw new Error(
                        payload?.message
                        || mediaMessage(editorConfig().mediaUploadFailed || 'Unable to upload “%s”.', file.name),
                    );
                }
                if (editorStates.get(state.card) !== state) {
                    // A response can win the race with abort after cancelling an
                    // editor. The server-created file still needs to be released.
                    state.uploadedMediaIds.add(payload.media_id);
                    releasePendingMedia(state);
                    releaseMediaUploadPreview(pending);
                    return;
                }

                state.uploadedMediaIds.add(payload.media_id);
                state.bodyDirty = true;
                clearStatus(state.card);

                if (kind === 'image') {
                    const image = applyImageMediaPayload(pending, payload);
                    if (aiAltEnabled()) {
                        updateMediaUploadPending(
                            pending,
                            editorConfig().aiAltWorking || 'AI is creating alt text…',
                            'alt',
                        );
                        await queueImageAlt(state, image, uploadFile, false, false);
                    }
                    if (editorStates.get(state.card) !== state) {
                        releaseMediaUploadPreview(pending);
                        return;
                    }
                    image.setAttribute('src', payload.url);
                    image.setAttribute('loading', 'lazy');
                    releaseMediaUploadPreview(pending);
                    await revealProcessedImage(pending);

                    const caption = document.createElement('div');
                    caption.className = 'post-caption';
                    pending.element.append(caption);
                    configureInlineMediaCaptionEntry(
                        caption,
                        editorConfig().mediaCaptionPlaceholder || 'Add a caption…',
                    );
                    completed = pending.element;
                } else {
                    const audio = createAudioMediaElement(payload, file);
                    pending.element.replaceWith(audio);
                    completed = audio;
                }
            } catch (error) {
                releaseMediaUploadPreview(pending);
                pending.element.remove();
                if (error instanceof DOMException && error.name === 'AbortError') {
                    return;
                }
                const failure = error?.name === 'ImageOptimizerLoadError'
                    ? new Error(mediaMessage(editorConfig().mediaOptimizerUnavailable
                        || 'Unable to load image processing for “%s”. The image was not uploaded; your text remains in the editor. Try inserting the image again.', file.name), {cause: error})
                    : (error instanceof Error ? error
                        : new Error(mediaMessage(editorConfig().mediaUploadFailed || 'Unable to upload “%s”.', file.name)));
                showError(state.form, failure.message);
                // Keep idle uploads handled, but let a waiting save detect failure.
                return failure;
            } finally {
                pending.completed = completed;
                pending.settled = true;
                state.history?.resolveUpload(pending, completed);
                if (kind === 'image' && completed) {
                    revealBoundaryCaret(state.body, completed);
                }
                state.mediaControllers.delete(controller);
            }
        };

        const upload = kind === 'image'
            ? state.imageUploadTail.catch(() => {}).then(run)
            : run();
        if (kind === 'image') {
            state.imageUploadTail = upload;
        }

        state.mediaUploads.add(upload);
        upload.finally(() => state.mediaUploads.delete(upload));
    }

    function legacyMediaIds(body) {
        return Array.from(new Set(Array.from(body.querySelectorAll('[data-post-media-id]'))
            .filter(element => element.dataset.postMediaIdentity !== '1')
            .map(element => Number(element.dataset.postMediaId))));
    }

    async function redatePendingMedia(state) {
        const body = parseBody('<div data-post-inplace-body>' + editableBodyHtml(state) + '</div>');
        const bodyIds = new Set(Array.from(body.querySelectorAll('[data-post-media-id]'),
            element => Number(element.dataset.postMediaId)));
        const usedIds = Array.from(state.uploadedMediaIds).filter(id => bodyIds.has(id));
        if (usedIds.length === 0) {
            return;
        }

        const publishedAt = editorPublishedAt(state);
        if (!Number.isInteger(publishedAt) || publishedAt < 1 || publishedAt > 4102444799) {
            throw new Error(editorConfig().invalidContent || 'Invalid post content.');
        }
        const token = state.form.elements.namedItem('inplace_token');
        const data = new FormData();
        data.set('inplace_action', 'media_redate');
        data.set('inplace_token', token instanceof HTMLInputElement ? token.value : '');
        data.set('media_ids', usedIds.join(','));
        const legacyIds = new Set(legacyMediaIds(body));
        data.set('legacy_media_ids', usedIds.filter(id => legacyIds.has(id)).join(','));
        data.set('published_at', String(publishedAt));
        const {response, data: payload} = await window.RegisterEditorRequest.requestJson(state.form.action, {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        }, {timeoutMs: editorConfig().saveTimeoutMs, timeoutMessage: editorConfig().saveTimeout});

        if (!response.ok || payload?.success !== true || !Array.isArray(payload.media)) {
            throw new Error(payload?.message || editorConfig().mediaUploadFailed || 'Unable to name the image.');
        }

        const mediaById = new Map(payload.media.map((media) => [Number(media.media_id), media]));
        updateMediaUrls(state.body, mediaById);
        state.history?.redateMedia(mediaById);
    }

    function updateMediaUrls(root, mediaById) {
        const selector = '[data-post-media-id][src]';
        const elements = Array.from(root.querySelectorAll(selector));
        if (root instanceof Element && root.matches(selector)) elements.unshift(root);
        elements.forEach((element) => {
            const media = mediaById.get(Number(element.dataset.postMediaId));
            if (!media || typeof media.url !== 'string' || media.url === '') {
                return;
            }

            element.setAttribute('src', media.url);
            if (
                element instanceof HTMLAudioElement
                && typeof media.name === 'string'
                && media.name !== ''
            ) {
                element.dataset.title = media.name;
            }
        });
    }

    function insertMediaFiles(state, files, initialRange) {
        const mediaFiles = files.map(file => ({file, kind: mediaKindForFile(file)}));
        const unsupported = mediaFiles.filter(({kind}) => kind === null).map(({file}) => file.name);
        const supported = mediaFiles.filter(({kind}) => kind !== null);
        const reportUnsupported = () => {
            if (unsupported.length > 0) {
                showError(
                    state.form,
                    mediaMessage(
                        editorConfig().mediaUnsupported || '“%s” is not supported. Drop an image or audio file.',
                        unsupported.join(', '),
                    ),
                );
            }
        };
        // A rejected file must not split a paragraph, commit a caption or move
        // the selection. Mixed drops still insert all supported attachments.
        if (supported.length === 0) {
            reportUnsupported();
            return;
        }

        finishInlineMediaCaptions(state);
        finishImageCaptionEditing(state, true, false);
        state.history?.before();
        clearError(state.form);
        clearStatus(state.card);
        const range = prepareMediaInsertionRange(state.body, bodyRange(state, initialRange));
        let lastMedia = null;

        supported.forEach(({file, kind}) => {
            const pending = createMediaUploadPending(state, file, kind);
            state.history?.trackUpload(pending);
            range.insertNode(pending.element);
            range.setStartAfter(pending.element);
            range.collapse(true);
            lastMedia = pending.element;
            startMediaUpload(state, file, kind, pending);
        });

        if (!focusAfterMedia(state.body, lastMedia)) {
            // Use the insertion range when no media caret target is available.
            state.body.focus({preventScroll: true});
            const selection = window.getSelection();
            if (selection) {
                selection.removeAllRanges();
                selection.addRange(range);
                syncBoundaryCaret();
            }
        }

        reportUnsupported();
        state.history?.record();
    }

    function transferHasFiles(transfer) {
        return transfer instanceof DataTransfer
            && (
                Array.from(transfer.types || []).includes('Files')
                || Array.from(transfer.items || []).some((item) => item.kind === 'file')
            );
    }

    function isEditorMediaDrag(transfer) {
        return activeMediaDrag !== null || Array.from(transfer?.types || []).includes(mediaDragType);
    }

    function clearMediaDrag() {
        activeMediaDrag?.state.body.classList.remove('is-media-dragover');
        activeMediaDrag = null;
    }

    function moveDraggedMedia(state, media, range) {
        if (!state.body.contains(media) || media.contains(range.startContainer)) return;
        const move = () => {
            range = prepareMediaInsertionRange(state.body, range);
            // Move the live block, retaining captions, links and pending upload
            // or description callbacks. Native image drops omit the outer block.
            media.remove();
            range.insertNode(media);
            prepareEditableMedia(state.body);
            markBodyChanged(state);
            if (!focusAfterMedia(state.body, media)) {
                range.setStartAfter(media);
                range.collapse(true);
                selectRange(state, range);
            }
        };
        if (state.history) state.history.transact(move);
        else move();
    }

    function deleteMediaClipboardRange(body, range) {
        const first = topLevelBodyChild(body, range.startContainer);
        const last = topLevelBodyChild(body, range.endContainer);
        const empty = fragment => fragment.textContent.trim() === ''
            && !fragment.querySelector('img, video, audio, iframe, table, hr, [data-post-history-upload]');
        // Native Select All often starts/ends *inside* the outer paragraphs.
        // Cutting several blocks must not leave those fully selected shells.
        if (first !== last && !range.collapsed) {
            if (first) {
                const prefix = document.createRange();
                prefix.selectNodeContents(first);
                prefix.setEnd(range.startContainer, range.startOffset);
                if (empty(prefix.cloneContents())) range.setStartBefore(first);
            }
            if (last) {
                const suffix = document.createRange();
                suffix.selectNodeContents(last);
                suffix.setStart(range.endContainer, range.endOffset);
                if (empty(suffix.cloneContents())) range.setEndAfter(last);
            }
        }
        range.deleteContents();
    }

    function htmlBlockClipboardText(root) {
        let result = '';
        let boundary = 0;
        const paragraphs = new Set(['P', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'PRE', 'BLOCKQUOTE']);
        const blocks = new Set(['DIV', 'SECTION', 'ARTICLE', 'HEADER', 'FOOTER', 'ASIDE', 'FIGURE', 'FIGCAPTION', 'LI', 'TR']);
        function append(text) {
            if (text === '') return;
            if (boundary && result !== '') {
                const before = result.match(/\n*$/u)[0].length;
                const after = text.match(/^\n*/u)[0].length;
                result += '\n'.repeat(Math.max(0, boundary - before - after));
            }
            boundary = 0;
            result += text;
        }
        function visit(node) {
            if (node instanceof Text) {
                append(node.data);
                return;
            }
            if (!(node instanceof Element)) return;
            if (node.matches('div[data-post-html-source]')) {
                boundary = Math.max(boundary, 2);
                append(node.dataset.postHtmlSource);
                boundary = Math.max(boundary, 2);
                return;
            }
            if (node.tagName === 'BR') {
                append('\n');
                return;
            }
            const separator = paragraphs.has(node.tagName) ? 2 : blocks.has(node.tagName) ? 1 : 0;
            boundary = Math.max(boundary, separator);
            node.childNodes.forEach(visit);
            boundary = Math.max(boundary, separator);
        }
        root.childNodes.forEach(visit);
        return result;
    }

    function copyEditorBlocks(event) {
        if (event.defaultPrevented || !event.clipboardData) return;
        pendingMediaClipboard = null;
        const state = bodyDropState(event.target);
        const selection = window.getSelection();
        if (!state?.history || selection?.rangeCount !== 1) return;
        const range = selection.getRangeAt(0).cloneRange();
        if (range.collapsed || !rangeIsInside(state.body, range)) return;
        state.body.querySelectorAll('img').forEach((image) => {
            if (!range.intersectsNode(image)) return;
            const picture = image.closest('.post-picture, .post-media-picture, figure');
            if (!picture || !state.body.contains(picture)) return;
            // Selecting the visual and some/all of its caption must copy the
            // complete owning block, not orphan IMG/FIGCAPTION siblings.
            if (picture.contains(range.startContainer)) range.setStartBefore(picture);
            if (picture.contains(range.endContainer)) range.setEndAfter(picture);
        });
        const container = document.createElement('div');
        container.append(range.cloneContents());
        const uploads = state.history.clipboardUploads(container);
        if (uploads.size === 0 && !container.querySelector('div[data-post-html-source]')
            && !container.querySelector('.post-picture img, .post-media-picture img, figure img')
            && !(event.type === 'cut' && selectedMediaBlock(state.body, range))) return;
        window.RegisterEditorHtmlBlocks.strip(container);
        removeTrailingEditorArtifacts(container);

        // Native clipboard HTML can omit blob images and noneditable audio
        // placeholders. Keep references to the requests until this clipboard is
        // replaced or the editing session ends, including pastes after completion.
        const token = window.crypto?.randomUUID?.() || `${Date.now()}-${Math.random()}`;
        const references = new Map();
        container.querySelectorAll('[data-post-history-upload]').forEach(node => {
            const pending = uploads.get(node.dataset.postHistoryUpload);
            if (!pending) return;
            const id = `${token}-${node.dataset.postHistoryUpload}`;
            const placeholder = document.createElement(node.tagName.toLowerCase());
            placeholder.dataset.postClipboardUpload = id;
            placeholder.textContent = node.textContent;
            node.replaceWith(placeholder);
            references.set(id, pending);
        });
        const html = container.innerHTML;
        const hasHtmlBlocks = container.querySelector('div[data-post-html-source]');
        event.clipboardData.setData('text/html', html);
        event.clipboardData.setData('text/plain', hasHtmlBlocks ? htmlBlockClipboardText(container) : range.toString());
        event.preventDefault();
        pendingMediaClipboard = {state, html, root: container, uploads: references};
        if (event.type === 'cut') {
            state.history.transact(() => {
                deleteMediaClipboardRange(state.body, range);
                selectRange(state, range);
                markBodyChanged(state);
            });
        }
    }

    function pasteEditorBlocks(event) {
        if (event.defaultPrevented) return;
        const state = bodyDropState(event.target);
        const html = event.clipboardData?.getData('text/html') || '';
        if (state?.isTag && /data-post-(?:clipboard|history|html)/u.test(html)) {
            event.preventDefault();
            document.execCommand('insertText', false, event.clipboardData.getData('text/plain'));
            return;
        }
        const clipboard = pendingMediaClipboard;
        const cachedMedia = state && clipboard?.state === state && clipboard.html === html
            && Boolean(clipboard.root.querySelector('.post-picture img, .post-media-picture img, figure img'));
        if (!state || (!cachedMedia && !/data-post-(?:(?:clipboard|history)-upload|html-source)/u.test(html))) return;
        const template = document.createElement('template');
        template.innerHTML = html;
        const hasUploads = Boolean(template.content.querySelector('[data-post-clipboard-upload], [data-post-history-upload]'));
        if (!hasUploads && !cachedMedia && !template.content.querySelector('div[data-post-html-source]')) return;
        event.preventDefault();
        if (hasUploads && (!clipboard || clipboard.state !== state || clipboard.html !== html
            || Array.from(clipboard.uploads.values()).some(pending => pending.settled && !pending.completed))) {
            showEditorStatus(state, editorConfig().mediaClipboardUnavailable
                || 'Copy the attachment again after it finishes uploading.', true);
            return;
        }
        // Preserve our copied media DOM instead of letting native paste strip
        // its wrapper/caption. Only an exact copy from this session is trusted.
        // Pending slots also need their live requests; HTML blocks are portable.
        const completedImages = [];
        state.history.transact(() => {
            protectSelectedMediaBoundary(state.body);
            const selection = window.getSelection();
            let range = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
            if (!range || !rangeIsInside(state.body, range)) return;
            // Native insertHTML can retain a selected noneditable audio slot or
            // manufacture nested paragraphs around upload placeholders. Insert
            // our own cached DOM at a block boundary instead of reparsing it.
            deleteMediaClipboardRange(state.body, range);
            range = prepareMediaInsertionRange(state.body, range);
            const fragment = document.createDocumentFragment();
            fragment.append(...(hasUploads || cachedMedia ? clipboard.root : template.content).cloneNode(true).childNodes);
            // HTML source is inert until its isolated preview is rebuilt. Never
            // paste copied iframe names, controls or active author styles here.
            window.RegisterEditorHtmlBlocks.strip(fragment);
            let last = fragment.lastChild;
            range.insertNode(fragment);
            state.body.querySelectorAll('[data-post-clipboard-upload]').forEach(slot => {
                const pending = clipboard.uploads.get(slot.dataset.postClipboardUpload);
                if (!pending) return;
                let media;
                if (pending.completed) {
                    media = pending.completed.cloneNode(true);
                    completedImages.push(...media.querySelectorAll('img'));
                } else {
                    media = state.body.contains(pending.element)
                        ? state.history.cloneUpload(pending) : pending.element;
                }
                slot.replaceWith(media);
                if (slot === last) last = media;
            });
            prepareEditableMedia(state.body);
            state.htmlBlocks?.prepare();
            markBodyChanged(state);
            if (!focusAfterMedia(state.body, last)) {
                if (last) range.setStartAfter(last);
                range.collapse(true);
                selectRange(state, range);
            }
        });
        // A cut image can finish uploading while absent from the body, where
        // automatic description generation correctly skips it until this paste.
        completedImages.forEach(image => queueImageAlt(state, image));
    }

    function clipboardMediaFiles(transfer) {
        const files = Array.from(transfer?.files || []);
        if (files.length === 0) {
            Array.from(transfer?.items || []).forEach((item) => {
                const file = item.kind === 'file' ? item.getAsFile() : null;
                if (file) {
                    files.push(file);
                }
            });
        }
        // Screenshots and copied images may have a MIME type but no filename.
        const extensions = {
            'image/avif': 'avif',
            'image/bmp': 'bmp',
            'image/gif': 'gif',
            'image/jpeg': 'jpg',
            'image/png': 'png',
            'image/svg+xml': 'svg',
            'image/webp': 'webp',
            'image/x-icon': 'ico',
            'image/vnd.microsoft.icon': 'ico',
        };
        return files.map((file, index) => {
            const extension = extensions[file.type.toLowerCase()];
            if (!extension || mediaKindForFile(file) === 'image') {
                return file;
            }
            return new File([file], `clipboard-image-${index + 1}.${extension}`, {
                type: file.type,
                lastModified: file.lastModified,
            });
        });
    }

    function pasteMediaFiles(event) {
        if (event.defaultPrevented) {
            return;
        }
        const state = bodyDropState(event.target);
        if (!state) {
            return;
        }
        const files = clipboardMediaFiles(event.clipboardData);
        if (files.length === 0) {
            return;
        }
        // Prevent the browser from inserting a second, unprocessed data: image.
        event.preventDefault();
        if (state.isTag) return;
        const selection = window.getSelection();
        const selectedRange = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
        const range = selectedRange && rangeIsInside(state.body, selectedRange)
            ? selectedRange.cloneRange()
            : null;
        const insert = () => {
            if (range && files.some((file) => mediaKindForFile(file) !== null)) {
                range.deleteContents();
            }
            insertMediaFiles(state, files, range);
        };
        if (state.history) {
            state.history.transact(insert);
        } else {
            insert();
        }
    }

    function pasteMultilineText(event) {
        if (event.defaultPrevented) {
            return;
        }
        const state = bodyDropState(event.target);
        if (!state || typeof event.clipboardData?.getData !== 'function') {
            return;
        }
        const text = event.clipboardData.getData('text/plain');
        if (!/[\r\n]/u.test(text)) {
            return;
        }
        const selection = window.getSelection();
        const range = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
        if (!range || !rangeIsInside(state.body, range)) {
            return;
        }
        const isCode = contextBlockStyle(state.body, range) === 'code';
        if (!isCode && event.clipboardData.getData('text/html').trim() !== '') {
            return;
        }

        // A blank line in prose separates paragraphs. Saving it as <br><br> keeps
        // the whole article in one giant paragraph; later block-media insertion
        // then creates invalid nested HTML. Keep single newlines as explicit soft
        // breaks, but turn blank-line-separated prose into semantic paragraphs.
        event.preventDefault();
        const normalized = text.replace(/\r\n?/gu, '\n');
        if (isCode) {
            runFormattingCommand(state, 'insertText', normalized);
            return;
        }
        const escape = (value) => value
            .replace(/&/gu, '&amp;')
            .replace(/</gu, '&lt;')
            .replace(/>/gu, '&gt;');
        const chunks = normalized.split(/\n(?:[\t ]*\n)+/u);
        const html = chunks.length === 1
            ? escape(normalized).replace(/\n/gu, '<br>')
            : chunks.map((chunk) => (
                `<p>${escape(chunk).replace(/\n/gu, '<br>') || '<br>'}</p>`
            )).join('');
        runFormattingCommand(state, 'insertHTML', html);
    }

    function bodyDropState(target) {
        const card = cardFor(target);
        const state = card ? editorStates.get(card) : null;
        return state && state.body.contains(target) ? state : null;
    }

    function parseBody(html) {
        const template = document.createElement('template');
        template.innerHTML = html;
        return template.content.querySelector('[data-post-inplace-body]');
    }

    function updateScheduledPreview(card, time, payload) {
        card.classList.toggle('is-draft-preview', payload.draft === true);
        card.dataset.postDateMode = payload.date_mode || 'fixed';
        let draftNotice = card.querySelector(':scope > .post-draft-notice');
        if (payload.draft === true) {
            if (!draftNotice) {
                draftNotice = document.createElement('p');
                draftNotice.className = 'post-draft-notice';
                draftNotice.setAttribute('role', 'status');
                card.querySelector(':scope > .post.author, :scope > .post.head')?.before(draftNotice);
            }
            draftNotice.textContent = editorConfig().draftNotice || 'Private draft preview';
        } else draftNotice?.remove();
        card.classList.toggle('is-scheduled-preview', payload.scheduled);
        let notice = card.querySelector(':scope > .post-scheduled-notice');
        if (!payload.scheduled) {
            notice?.remove();
            return;
        }

        if (!(notice instanceof HTMLElement)) {
            notice = document.createElement('p');
            notice.className = 'post-scheduled-notice';
            notice.setAttribute('role', 'status');
        }
        const firstPostElement = card.querySelector(':scope > .post.author, :scope > .post.head');
        if (firstPostElement) {
            firstPostElement.before(notice);
        } else {
            card.prepend(notice);
        }
        notice.textContent = payload.schedule_message;
    }

    function acceptDraftSave(state, payload, replacementFooter) {
        state.recovery?.stop(true);
        const wasCreating = state.creating;
        state.creating = false;
        state.floatingDate = true;
        state.autoDate = payload.date_mode === 'now';
        state.originalPublishedAt = payload.published_at;
        state.dateInput.value = localDateTimeValue(payload.published_at);
        state.originalDateInputValue = state.dateInput.value;
        state.originalTimeDateTime = payload.datetime;
        state.originalTimeText = payload.time;
        state.originalTitle = payload.title;
        state.originalTitleHtml = state.title.innerHTML;
        state.originalTitleText = state.title.textContent || '';
        state.originalBody = typeof payload.body === 'string' ? payload.body : state.bodyField.value;
        state.originalEditableBodyHtml = editableBodyHtml(state);
        state.originalTags = payload.tags.map(tag => tag.name).join(', ');
        const links = document.createElement('span');
        payload.tags.forEach(tag => {
            const link = document.createElement('a');
            link.className = 'post-tag-link';
            link.href = tag.url;
            link.textContent = tag.name;
            links.append(link);
        });
        state.originalTagsHtml = links.innerHTML;
        state.tagEditor.markSaved?.();
        state.titleDirty = state.bodyDirty = state.tagsDirty = state.dateDirty = false;
        for (const [name, value] of [['title', state.originalTitle], ['body', state.originalBody],
            ['tags', state.originalTags], ['published_at', String(payload.published_at)], ['uploaded_media_ids', '']]) {
            const field = state.form.elements.namedItem(name);
            if (field) field.value = field.defaultValue = value;
        }
        if (typeof payload.slug === 'string') {
            if (!state.slugField) {
                state.slugField = document.createElement('input');
                state.slugField.type = 'hidden';
                state.slugField.name = 'slug';
                state.form.append(state.slugField);
            }
            state.slugField.value = state.slugField.defaultValue = state.originalSlug = payload.slug;
        }
        state.card.querySelectorAll('input[name="revision"]').forEach(field => {
            field.value = field.defaultValue = String(payload.revision);
        });
        if (payload.url) state.titleLinkHref = payload.url;
        if (replacementFooter) {
            replacementFooter.querySelector('.post-foot-tags')?.replaceWith(state.tagsHost);
            state.foot.replaceWith(replacementFooter);
            state.foot = replacementFooter;
            state.foot.append(state.footSpacer);
        } else if (wasCreating) state.foot.append(state.footSpacer);
        state.uploadedMediaIds.clear();
        state.recoveryMediaIds.clear();
        updateScheduledPreview(state.card, state.time, payload);
        updateDateClock(state);
        toggleEditingTools(state.card, true);
        startPostRecovery(state);
        acknowledgeLiveMutation(payload);
        refreshPostRecoveryOffers();
    }

    function updateEditedCard(card, form, payload, forceLiveRefresh = false, keepEditing = false) {
        const state = editorStates.get(card);
        const wasDraft = card.classList.contains('is-draft-preview');
        const feedChanged = card.closest('.live-post-feed') && (forceLiveRefresh || wasDraft
            || state?.originalPublishedAt !== payload.published_at
            || card.classList.contains('is-scheduled-preview') !== payload.scheduled);
        const publishingPreview = (wasDraft || card.classList.contains('is-scheduled-preview'))
            && payload.draft === false && payload.scheduled === false && !card.closest('.live-post-feed');
        const title = state?.title || card.querySelector(':scope > .post.head [data-post-inplace-title]');
        const currentBody = state?.body || card.querySelector(':scope > .post.body[data-post-inplace-body]');
        const tagValues = state?.tags || card.querySelector(':scope > .post.foot [data-post-inplace-tags-values]');
        const tagsHost = state?.tagsHost || tagValues?.closest('.post-foot-tags');
        const time = state?.time || card.querySelector(':scope > .post.time > time');
        const dateInput = state?.dateInput || card.querySelector(':scope > .post.time > .post-inplace-datetime');
        const replacementBody = typeof payload.body_html === 'string' ? parseBody(payload.body_html) : null;
        const currentFooter = card.querySelector(':scope > .post.foot');
        const footerTemplate = document.createElement('template');
        if (typeof payload.foot_html === 'string') footerTemplate.innerHTML = payload.foot_html;
        const replacementFooter = footerTemplate.content.querySelector('.post.foot');
        if (
            !title
            || !currentBody
            || !replacementBody
            || (payload.foot_html !== undefined && (
                !currentFooter || !replacementFooter
                || !replacementFooter.querySelector('.post-foot-tags [data-post-inplace-tags-values]')
            ))
            || !(tagValues instanceof HTMLElement)
            || !(tagsHost instanceof HTMLElement)
            || !(time instanceof HTMLTimeElement)
            || !(dateInput instanceof HTMLInputElement)
            || typeof payload.title !== 'string'
            || !Number.isInteger(payload.published_at)
            || typeof payload.datetime !== 'string'
            || typeof payload.time !== 'string'
            || typeof payload.scheduled !== 'boolean'
            || (payload.scheduled && typeof payload.schedule_message !== 'string')
            || !Array.isArray(payload.tags)
            || payload.tags.some((tag) => !tag || typeof tag.name !== 'string' || typeof tag.url !== 'string')
        ) {
            throw new Error(editorConfig().applyError || 'Unable to apply the updated post.');
        }
        if (state && keepEditing && payload.draft === true) {
            acceptDraftSave(state, payload, replacementFooter);
            return;
        }

        // Fragment insertion leaves scripts inert, and the current document's
        // CSP may not authorize newly added inline scripts or styles. A full
        // load lets the server grant its nonce and the browser initialize the
        // author's program normally, rather than leaving a non-working block.
        const previousBody = document.createElement('template');
        previousBody.innerHTML = state?.originalBody || '';
        // Removing a program's DOM does not remove its global listeners/timers.
        const requiresDocumentLoad = publishingPreview || replacementBody.querySelector('script, style') !== null
            || previousBody.content.querySelector('script, style') !== null;

        if (state) {
            state.recovery?.stop(true);
            stopEditing(state);
        }
        title.textContent = payload.title;
        time.dateTime = payload.datetime;
        time.textContent = payload.time;
        delete time.dataset.localTimeReady;
        window.RegisterLocalTime?.enhance(time);
        dateInput.value = localDateTimeValue(payload.published_at);
        updateScheduledPreview(card, time, payload);

        const tagFragment = document.createDocumentFragment();
        payload.tags.forEach((tag) => {
            const link = document.createElement('a');
            link.className = 'post-tag-link';
            link.href = tag.url;
            link.textContent = tag.name;
            tagFragment.append(link);
        });
        tagValues.replaceChildren(tagFragment);
        tagsHost.classList.toggle('is-empty', payload.tags.length === 0);

        const confirmation = card.querySelector(':scope > .post-delete-confirmation');
        const warningTemplate = editorConfig().deleteWarning;
        if (confirmation && typeof warningTemplate === 'string') {
            const warning = warningTemplate.replace('%s', payload.title);
            const warningText = confirmation.querySelector(':scope > p');
            if (warningText) {
                warningText.textContent = warning;
            }
        }

        destroyWidgets(currentBody);
        currentBody.replaceWith(replacementBody);
        enhanceWidgets(replacementBody);
        if (currentFooter && replacementFooter) {
            destroyWidgets(currentFooter);
            currentFooter.replaceWith(replacementFooter);
            enhanceWidgets(replacementFooter);
        }

        const titleField = form.elements.namedItem('title');
        const bodyField = form.elements.namedItem('body');
        const tagsField = form.elements.namedItem('tags');
        const publishedAtField = form.elements.namedItem('published_at');
        const uploadedMediaField = form.elements.namedItem('uploaded_media_ids');
        if (titleField instanceof HTMLInputElement) {
            titleField.value = payload.title;
            titleField.defaultValue = payload.title;
        }
        if (bodyField instanceof HTMLTextAreaElement) {
            // A replay can return a newer saved revision than the submitted draft.
            // Keep its raw source for the next edit; rendered HTML contains widgets.
            if (typeof payload.body === 'string') bodyField.value = payload.body;
            bodyField.defaultValue = bodyField.value;
        }
        if (tagsField instanceof HTMLInputElement) {
            tagsField.value = payload.tags.map((tag) => tag.name).join(', ');
            tagsField.defaultValue = tagsField.value;
        }
        if (publishedAtField instanceof HTMLInputElement) {
            publishedAtField.value = String(payload.published_at);
            publishedAtField.defaultValue = publishedAtField.value;
        }
        let slugField = form.elements.namedItem('slug');
        if (!slugField && state?.creating && typeof payload.slug === 'string') {
            slugField = document.createElement('input');
            slugField.name = 'slug';
            slugField.type = 'hidden';
            form.append(slugField);
        }
        if (slugField instanceof HTMLInputElement && typeof payload.slug === 'string') {
            slugField.value = payload.slug;
            slugField.defaultValue = payload.slug;
        }
        const permalink = title.closest('a');
        if (permalink && typeof payload.url === 'string') permalink.href = payload.url;
        if (uploadedMediaField instanceof HTMLInputElement) {
            uploadedMediaField.value = '';
            uploadedMediaField.defaultValue = '';
        }
        card.querySelectorAll('input[name="revision"]').forEach((field) => {
            field.value = String(payload.revision);
            field.defaultValue = String(payload.revision);
        });

        clearError(form);
        const status = card.querySelector(':scope > .post-inplace-status');
        if (status && !payload.scheduled && typeof payload.message === 'string') {
            status.textContent = payload.message;
            status.hidden = false;
        }
        if (requiresDocumentLoad) {
            // Stop pending fragment requests before leaving this document;
            // there is no need to request a live patch before a full load.
            dispatch('register:navigation-will-update', card);
            const load = () => {
                if (payload.url_changed === true && typeof payload.url === 'string') window.location.assign(payload.url);
                else window.location.reload();
            };
            if (publishingPreview) setTimeout(load, 700);
            else load();
            return;
        }
        const focusTarget = postToolsFocusTarget(card, '.post-edit-start');
        if (feedChanged) {
            refreshFeed(focusTarget);
        } else {
            if (forceLiveRefresh || wasDraft || !acknowledgeLiveMutation(payload)) refresh();
            focusTarget?.focus();
        }
        unlock();
        if (payload.url_changed === true && typeof payload.url === 'string') {
            window.location.assign(payload.url);
        }
    }

    function updateCreatedCard(card, form, payload, keepEditing = false) {
        if (
            !Number.isInteger(payload.id)
            || payload.id <= 0
            || typeof payload.url !== 'string'
            || typeof payload.action_url !== 'string'
            || typeof payload.token !== 'string'
        ) {
            throw new Error(editorConfig().applyError || 'Unable to apply the created post.');
        }

        card.dataset.postId = String(payload.id);
        if (form.id.startsWith('post-inplace-edit-')) form.id = 'post-inplace-edit-' + payload.id;
        const menu = card.querySelector('.post-tools-overflow');
        if (menu?.id.startsWith('post-tools-menu-')) {
            menu.id = 'post-tools-menu-' + payload.id;
            card.querySelector('.post-tools-menu-toggle')?.setAttribute('aria-controls', menu.id);
        }
        const dialog = card.querySelector(':scope > .post-delete-confirmation');
        for (const [attribute, prefix] of [['aria-labelledby', 'post-delete-title-'], ['aria-describedby', 'post-delete-description-']]) {
            const element = dialog?.querySelector(`[id^="${prefix}"]`);
            if (element) {
                element.id = prefix + payload.id;
                dialog.setAttribute(attribute, element.id);
            }
        }
        card.removeAttribute('data-post-creating');
        card.classList.remove('is-creating');
        form.action = payload.action_url;
        const action = form.elements.namedItem('inplace_action');
        const token = form.elements.namedItem('inplace_token');
        if (action instanceof HTMLInputElement) {
            action.value = 'edit';
            action.defaultValue = 'edit';
        }
        if (token instanceof HTMLInputElement) {
            token.value = payload.token;
            token.defaultValue = payload.token;
        }

        const deleteForm = card.querySelector(':scope > .post-delete-confirmation .post-inplace-delete-form');
        if (deleteForm instanceof HTMLFormElement) {
            deleteForm.action = payload.action_url;
            const deleteToken = deleteForm.elements.namedItem('inplace_token');
            if (deleteToken instanceof HTMLInputElement) {
                deleteToken.value = payload.token;
                deleteToken.defaultValue = payload.token;
            }
        }
        updateEditedCard(card, form, payload, true, keepEditing);
        const titleLink = card.querySelector(':scope > .post.head > a');
        if (titleLink instanceof HTMLAnchorElement && !editorStates.has(card)) {
            titleLink.href = payload.url;
        }
    }

    function removeDeletedCard(card, payload) {
        const feed = card.closest('.live-post-feed');
        const acknowledged = !feed && acknowledgeLiveMutation(payload);
        const recoveryStore = postRecoveryStore();
        recoveryStore?.list(card.dataset.postId).forEach(record => recoveryStore.remove(record));
        closeConfirmation(card, false);
        destroyWidgets(card);
        if (feed) {
            const focusTarget = postToolsFocusTarget(card.nextElementSibling, '.post-edit-start')
                || postToolsFocusTarget(card.previousElementSibling, '.post-edit-start')
                || feed;
            card.remove();
            if (focusTarget === feed) feed.tabIndex = -1;
            refreshFeed(focusTarget);
            unlock();
            return;
        }

        const notice = document.createElement('div');
        notice.className = 'post-deleted-notice';
        notice.setAttribute('role', 'status');
        notice.tabIndex = -1;
        notice.textContent = typeof payload.message === 'string'
            ? payload.message
            : (editorConfig().deletedMessage || 'Post deleted');
        if (typeof payload.redirect === 'string' && payload.redirect !== '') {
            const link = document.createElement('a');
            link.href = payload.redirect;
            link.textContent = editorConfig().listLabel || 'Back to posts';
            notice.append(' — ', link);
        }
        card.replaceWith(notice);
        document.querySelectorAll('.comments-section, .comment-form-block').forEach((section) => section.remove());
        if (!acknowledged) {
            refresh();
        }
        notice.focus();
    }

    async function submit(form, publication = null) {
        const card = cardFor(form);
        if (!card) {
            return;
        }

        const state = form.matches('.post-inplace-edit-form') ? editorStates.get(card) : null;
        if (form.matches('.post-inplace-edit-form') && !state) {
            return;
        }
        if (state?.submitting) {
            return;
        }
        if (state) {
            state.submitting = true;
            showAiFeedback(state);
            state.aiController?.abort();
            state.aiController = null;
            state.card.classList.remove('is-ai-working');
            finishImageCaptionEditing(state, true, false);
            finishInlineMediaCaptions(state);
            closeContextMenu(state, false);
        }

        const focusBeforeSave = document.activeElement;
        let saved = false;
        let saveStarted = false;
        const buttons = card.querySelectorAll('.post-inplace-tools button, .post-delete-confirmation button');
        let lockedFields = null;
        const lockEditing = (locked) => {
            if (!state || locked === (lockedFields !== null)) return;
            if (locked) {
                // Firefox can retain an editing host after its ancestor becomes
                // inert. Explicitly end editing on each surface as well.
                const editable = Array.from(card.querySelectorAll('[contenteditable="true"]'));
                const inputs = state.isTag ? [] : [state.dateInput, ...state.tags.querySelectorAll('input, button'),
                    ...state.body.querySelectorAll('.post-html-block-code, .post-html-block-tools button')];
                lockedFields = {editable, inputs: inputs.map(input => [input, input.disabled])};
                editable.forEach(element => element.setAttribute('contenteditable', 'false'));
                inputs.forEach(input => { input.disabled = true; });
            } else {
                lockedFields.editable.forEach(element => element.setAttribute('contenteditable', 'true'));
                lockedFields.inputs.forEach(([input, disabled]) => { input.disabled = disabled; });
                lockedFields = null;
            }
            card.inert = locked;
        };
        const setBusy = (busy) => {
            if (busy) card.setAttribute('aria-busy', 'true');
            else card.removeAttribute('aria-busy');
            // Lock every editing surface, including nested captions and tag/date
            // controls, without excluding their values from FormData.
            lockEditing(busy);
            buttons.forEach((button) => {
                button.disabled = busy;
            });
        };

        try {
            // Keep the draft durable even if processing an attachment never
            // reaches its upload request or a save's preparation times out.
            state?.recovery?.persist();
            const changingSchedule = state && card.classList.contains('is-scheduled-preview') && editorHasUnsavedChanges(state)
                && (editorPublishedAt(state) !== state.originalPublishedAt
                    || editorPublishedAt(state) <= Math.floor(Date.now() / 1000));
            if (state && publication !== 'draft' && (state.creating || card.classList.contains('is-draft-preview') || changingSchedule)) {
                if (!syncEditor(state) || !await requestPublicationConfirmation(state)) return;
                if (editorStates.get(card) !== state) return;
            }
            saveStarted = true;
            setBusy(true);
            if (state) showPostSaveFeedback(card, 'saving');
            if (state) {
                const preparationOptions = {timeoutMs: editorConfig().saveTimeoutMs, timeoutMessage: editorConfig().saveTimeout};
                if (state.mediaUploads.size > 0) {
                    const uploads = await window.RegisterEditorRequest.withDeadline(Promise.all(Array.from(state.mediaUploads)), preparationOptions);
                    const failure = uploads.find((result) => result instanceof Error);
                    if (failure) throw failure;
                }
                if (state.aiAltTasks.size > 0) {
                    await window.RegisterEditorRequest.withDeadline(Promise.all(Array.from(state.aiAltTasks)), preparationOptions);
                }
                if (!state.isTag) await redatePendingMedia(state);
                // Validation may focus an invalid field. This synchronous section
                // relocks the card before yielding to the save request.
                lockEditing(false);
                if (editorStates.get(card) !== state || !syncEditor(state)) {
                    return;
                }
                const slugChanged = state.slugField && state.slugField.value !== state.originalSlug;
                if (!state.creating && !state.titleDirty && !state.bodyDirty && !state.tagsDirty && !state.dateDirty && !slugChanged
                    && !card.classList.contains('is-draft-preview')) {
                    // Synchronization restores raw source text over typography.
                    // This is a clean close, so do not persist it as a new edit.
                    closeEditor(card, true, true);
                    return;
                }
                lockEditing(true);
            }

            clearError(form);
            state?.recovery?.persist();
            const formData = new FormData(form);
            if (state && !state.isTag) {
                if (!state.creating) {
                    if (state.tagEditor.hasChanges()) formData.set('original_tags', state.originalTags);
                    else {
                        formData.delete('tags');
                        formData.delete('original_tags');
                    }
                }
                formData.set('date_mode', state.autoDate ? 'now' : 'fixed');
                if (state.floatingDate) formData.set('publication', publication || 'publish');
                const body = parseBody('<div data-post-inplace-body>' + state.bodyField.value + '</div>');
                formData.set('legacy_media_ids', legacyMediaIds(body).join(','));
            }
            const {response, data: payload} = await window.RegisterEditorRequest.requestJson(form.action, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            }, {timeoutMs: editorConfig().saveTimeoutMs,
                retries: state ? 1 : 0, timeoutMessage: editorConfig().saveTimeout});
            if (!response.ok || !payload || payload.success !== true) {
                throw new Error(payload?.message || editorConfig().editError || 'Unable to change the post.');
            }

            setBusy(false);
            if (state?.isTag && payload.action === 'tag') {
                // Refresh the breadcrumbs, the new-post defaults and all post footers together.
                saved = true;
                stopEditing(state);
                window.location.reload();
            } else if (payload.action === 'edit') {
                updateEditedCard(card, form, payload, false, publication === 'draft');
                saved = true;
            } else if (payload.action === 'create') {
                const laterDraft = payload.replayed && payload.request_matched === false && state
                    ? recoverySnapshot(state) : null;
                // If both sides changed, let the author explicitly restore the
                // local copy. Never put it under the newer revision silently.
                const conflict = laterDraft && payload.revision > 1;
                if (conflict && !postRecoveryStore()?.save({
                    version: 1, id: window.RegisterEditorStorage.recordId(), target: String(payload.id),
                    revision: 1, savedAt: Date.now(), snapshot: laterDraft,
                })) {
                    throw new Error(editorConfig().recoveryUnavailable || 'Unable to save a local copy. Keep this tab open.');
                }
                // A matched creation request can replay a later server revision.
                // Reopen from its raw fields so history and the visible document
                // start at the same revision as the next save.
                const replayDraft = payload.replayed && payload.draft && publication === 'draft';
                updateCreatedCard(card, form, payload, publication === 'draft' && !payload.replayed);
                saved = true;
                if (laterDraft || replayDraft) {
                    beginEdit(card.querySelector('.post-edit-start'));
                    const next = editorStates.get(card);
                    if (conflict) {
                        refreshPostRecoveryOffers();
                    } else if (next && laterDraft) {
                        restorePostRecovery(next, {snapshot: laterDraft});
                        showEditorStatus(next, editorConfig().creationRecovered || 'The post was already created. Review and save your later changes.');
                    }
                }
            } else if (payload.action === 'delete') {
                removeDeletedCard(card, payload);
            } else {
                throw new Error('Unable to process the server response.');
            }
        } catch (error) {
            if (state) closePublicationConfirmation(state, false, false);
            showError(
                form,
                error instanceof Error ? error.message : (editorConfig().editError || 'Unable to change the post.'),
            );
        } finally {
            if (state) {
                state.submitting = false;
            }
            if (saveStarted && card.isConnected) {
                setBusy(false);
                if (state) showPostSaveFeedback(card, saved ? 'saved' : null);
                if (editorStates.get(card) === state && document.activeElement === document.body
                    && focusBeforeSave instanceof HTMLElement && focusBeforeSave.isConnected) {
                    focusBeforeSave.focus({preventScroll: true});
                }
            } else if (saveStarted && state) {
                showPostSaveFeedback(card);
            }
        }
    }

    // Native input and DOM-based tools must share ONE undo timeline. Native undo
    // cannot see wrapping a <tt>, unlinking a node, or finishing an async upload.
    // Keep DOM clones (not reparsed HTML) and both selection endpoints; reparsing
    // browser-generated editing HTML can change its structure and caret offsets.
    function selectionIsInside(element) {
        const selection = window.getSelection();
        if (!selection || selection.rangeCount === 0) {
            return false;
        }
        const range = selection.getRangeAt(0);
        return element.contains(range.commonAncestorContainer);
    }

    const inlineFormatting = 'a, abbr, b, cite, code, del, em, i, ins, kbd, mark, nobr, s, small, span, strong, sub, sup, tt, u';
    const headingTags = 'h1, h2, h3, h4, h5, h6';
    const textBlocks = 'li, p, pre, blockquote, ' + headingTags;

    function normalizeListBreaks(body) {
        // WebKit can insert an orphan LI for a soft break after a block,
        // repeating the surrounding inline formatting around the BR.
        body.querySelectorAll('li li:not(ul > li, ol > li, menu > li)').forEach(item => {
            let parent = item.parentElement;
            while (parent.matches(inlineFormatting)) parent = parent.parentElement;
            if (parent.tagName !== 'LI' || item.closest('[contenteditable="false"]')) return;
            let line = item;
            while (line.childNodes.length === 1 && line.firstElementChild?.matches(inlineFormatting)) {
                line = line.firstElementChild;
            }
            if (line.childNodes.length === 1 && line.firstChild.nodeName === 'BR') {
                item.replaceWith(line.firstChild);
            }
        });
    }

    // Chromium can split the LI instead of its paragraph or heading and
    // move the suffix past the item's following blocks, including nested lists.
    function splitListTextBlock(event, state) {
        if (event.target !== state.body || !event.cancelable || event.defaultPrevented) return false;
        const selection = window.getSelection();
        const range = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
        if (!range || !rangeIsInside(state.body, range)) return false;
        const node = range.commonAncestorContainer;
        const block = (node instanceof Element ? node : node.parentElement).closest('p, h1, h2, h3, h4, h5, h6, blockquote');
        // A pasted quote may contain inline text directly, without a paragraph.
        if (block?.tagName === 'BLOCKQUOTE' && block.querySelector('p, div, blockquote, ul, ol, table, pre, h1, h2, h3, h4, h5, h6')) return false;
        const item = block?.closest('li, td, th, [contenteditable="false"]');
        if (item?.tagName !== 'LI' || !state.body.contains(item) || block.closest(formattingAttachment)
            || block.querySelector('img, video, audio, [contenteditable="false"]')) return false;
        let branch = block;
        // A quote can be followed by bare text directly inside the LI.
        while (branch !== item) {
            let next = branch.nextSibling;
            while (next && (next instanceof Comment || (next instanceof Text && next.data.trim() === ''))) {
                next = next.nextSibling;
            }
            if (next) break;
            branch = branch.parentElement;
        }
        if (branch === item) return false;

        const tail = range.cloneRange();
        tail.collapse(false);
        tail.setEnd(block, block.childNodes.length);
        if (!inlineFragmentHasContent(tail.cloneContents())) return false;
        event.preventDefault();
        state.history?.before('insertParagraph');
        const next = block.cloneNode(false);
        next.removeAttribute('id');
        next.append(tail.extractContents());
        range.deleteContents();
        // extractContents clones the ancestors of a partial text selection.
        // Keep each anchor on only one side of the split.
        const anchors = new Set(Array.from(block.querySelectorAll('[id]'), element => element.id));
        next.querySelectorAll('[id]').forEach(element => {
            if (anchors.has(element.id)) element.removeAttribute('id');
        });
        if (!inlineFragmentHasContent(block)) block.append(document.createElement('br'));
        block.after(next);
        let first = next;
        while (first.firstChild instanceof Text || first.firstChild?.matches?.(inlineFormatting)) first = first.firstChild;
        range.setStart(first, 0);
        range.collapse(true);
        selectRange(state, range);
        state.body.dispatchEvent(new InputEvent('input', {bubbles: true, inputType: 'insertParagraph'}));
        return true;
    }

    // WebKit can skip beforeinput altogether if the last selected node
    // is a non-editable block. Handle the editor's exact Select All range.
    function deleteWholeBody(state, event, inputType) {
        if (event.target !== state.body || event.defaultPrevented || !event.cancelable) return false;
        const selection = window.getSelection();
        const range = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
        if (!range || range.collapsed || range.startContainer !== state.body || range.startOffset !== 0
            || range.endContainer !== state.body || range.endOffset !== state.body.childNodes.length) return false;
        event.preventDefault();
        const clear = () => {
            state.body.replaceChildren();
            selection.collapse(state.body, 0);
            state.body.dispatchEvent(new InputEvent('input', {bubbles: true, inputType}));
        };
        if (state.history) state.history.transact(clear);
        else clear();
        return true;
    }

    function protectSelectionDeletion(event, state) {
        const selection = window.getSelection();
        const range = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
        if (!range || range.collapsed || !rangeIsInside(state.body, range)) return;
        const first = range.startContainer instanceof Element ? range.startContainer : range.startContainer.parentElement;
        const last = range.endContainer instanceof Element ? range.endContainer : range.endContainer.parentElement;
        if (first.closest(formattingAttachment) || last.closest(formattingAttachment)) return;
        // The end of a paragraph and the position just outside it can be
        // the same visible caret. WebKit also backspaces into the preceding
        // text when only a trailing BR is selected.
        const block = textBlocks + ', div, td, th';
        const start = first.closest(block);
        const end = last.closest(block);
        if (!start || !end || !state.body.contains(start) || !state.body.contains(end)) return;
        if ((start.contains(end) || end.contains(start)) && range.toString() === '') {
            const content = range.cloneContents();
            if (!content.querySelector('hr, img, audio, video, table, [contenteditable="false"]')) {
                if (!content.querySelector('br')) {
                    event.preventDefault();
                    selection.collapseToStart();
                    return;
                }
                if (start === end && start.matches(textBlocks) && !content.querySelector(formattingBlock)) {
                    event.preventDefault();
                    range.deleteContents();
                    if (!inlineFragmentHasContent(start)) start.append(document.createElement('br'));
                    selectRange(state, range);
                    state.body.dispatchEvent(new InputEvent('input', {bubbles: true, inputType: event.inputType}));
                    return;
                }
            }
        }
        const item = first.closest('li');
        const outer = last.closest('li');
        const intoParent = item && outer !== item && outer?.contains(item) && state.body.contains(outer);
        const fromList = item && state.body.contains(item) && end.matches('p, pre, blockquote, ' + headingTags)
            && !item.contains(end) && !end.contains(item);
        // Firefox's native join can drop every inline sibling after the
        // first remaining text node in a heading, quote or paragraph.
        const join = start.matches(textBlocks) && end.matches(textBlocks)
            && !start.contains(end) && !end.contains(start)
            && (start.matches(headingTags) || end.matches('blockquote, pre, ' + headingTags));
        if (!intoParent && !fromList && !join) return;

        event.preventDefault();
        const caret = range.cloneRange();
        caret.collapse(true);
        const suffix = range.cloneRange();
        suffix.collapse(false);
        range.deleteContents();
        if (intoParent || fromList) {
            if (item.textContent === '' && !item.querySelector('img, audio, video, table, hr, [data-post-html-source]')) {
                const list = item.parentElement;
                item.remove();
                if (!list.children.length) list.remove();
                caret.setStart(suffix.startContainer, suffix.startOffset);
                caret.collapse(true);
            }
        } else {
            joinSelectionSuffix(state.body, start, end);
        }
        selectRange(state, caret);
        state.body.dispatchEvent(new InputEvent('input', {bubbles: true, inputType: event.inputType}));
    }

    // Move inline text only. Keep nested lists, media and other cells intact.
    function joinSelectionSuffix(body, from, to) {
        if (from.closest('td, th') !== to.closest('td, th')
            || to.querySelector(formattingBlock + ', img, video, audio, [contenteditable="false"]')) return;
        if (to.tagName === 'LI' || from.tagName === 'PRE'
            || (from.tagName !== 'LI' && from.parentElement === to.parentElement)) {
            from.append(...to.childNodes);
        } else if (inlineFragmentHasContent(to)) return;

        // The last selected item may have been the only child of a nested list.
        let empty = to.parentElement;
        to.remove();
        while (empty !== body && empty.matches('li, ul, ol, blockquote')
            && !empty.children.length && !empty.textContent.trim()) {
            const parent = empty.parentElement;
            empty.remove();
            empty = parent;
        }
    }

    // Native block joins can drop inline siblings in Firefox or move an
    // unselected suffix past a nested list in Chromium.
    function replaceBlockSelection(event, state, softBreak = false) {
        if (event.defaultPrevented || event.target !== state.body) return;
        const lineBreak = softBreak || event.inputType === 'insertLineBreak';
        const paragraph = event.inputType === 'insertParagraph';
        const composition = event.inputType === 'insertCompositionText';
        const typing = (event.inputType === 'insertText' || composition) && Boolean(event.data);
        if (!lineBreak && !paragraph && !typing) return;
        if (!composition && !event.cancelable) return;
        const selection = window.getSelection();
        if (!selection || (!softBreak && selection.isCollapsed) || selection.rangeCount !== 1) return;
        const range = selection.getRangeAt(0);
        if (!rangeIsInside(state.body, range)) return;
        const first = range.startContainer instanceof Element ? range.startContainer : range.startContainer.parentElement;
        const last = range.endContainer instanceof Element ? range.endContainer : range.endContainer.parentElement;
        const from = first.closest(textBlocks + ', td, th');
        const to = last.closest(textBlocks);
        if (!from || !state.body.contains(from) || first.closest(formattingAttachment) || last.closest(formattingAttachment)) return;
        const startItem = first.closest('li');
        const endItem = last.closest('li');
        const separate = to && state.body.contains(to) && !from.contains(to) && !to.contains(from);
        const acrossLists = endItem && state.body.contains(endItem) && startItem?.parentElement !== endItem.parentElement;
        const intoQuote = startItem && to?.tagName === 'BLOCKQUOTE' && state.body.contains(to) && to.contains(startItem);
        const intoParagraph = separate && to.tagName === 'P' && from.matches('li, pre, blockquote, ' + headingTags);
        const inside = softBreak && from.matches('pre, ' + headingTags) && from.contains(last);
        if (paragraph) {
            if (!separate || (!startItem && !endItem && !intoParagraph) || !from.matches(textBlocks)) return;
        } else if (!inside && !acrossLists && !intoQuote && !intoParagraph) return;

        // Composition must continue natively. For cancelable input WebKit
        // would apply the original target range a second time after deletion.
        if (!composition) event.preventDefault();
        if (softBreak) state.history?.before('insertLineBreak');
        const caret = range.cloneRange();
        // Enter already has a paragraph boundary. Continue in the surviving
        // end block instead of splitting the surrounding list a second time.
        caret.collapse(!paragraph);
        range.deleteContents();
        if (paragraph) {
            for (const block of [from, to]) {
                if (!inlineFragmentHasContent(block)) block.append(document.createElement('br'));
            }
        } else {
            if (separate) joinSelectionSuffix(state.body, from, to);
            if (composition) {
                selectRange(state, caret);
                return;
            }
            const inserted = lineBreak ? document.createElement('br') : document.createTextNode(event.data);
            caret.insertNode(inserted);
            caret.setStartAfter(inserted);
            caret.collapse(true);
            if (inside) {
                const tail = caret.cloneRange();
                tail.setEnd(from, from.childNodes.length);
                if (!inlineFragmentHasContent(tail.cloneContents())) inserted.after(document.createElement('br'));
            }
        }
        selectRange(state, caret);
        state.body.dispatchEvent(new InputEvent('input', {
            bubbles: true, inputType: lineBreak ? 'insertLineBreak' : event.inputType, data: event.data,
        }));
    }

    function nativeFormattingCommand(state, command, value) {
        // An editable image beside a noneditable caption can be pulled into
        // a new paragraph by Firefox's inline formatting. Keep the pair atomic.
        const locked = [];
        const selection = window.getSelection();
        if (['bold', 'italic', 'strikeThrough', 'removeFormat'].includes(command) && !selection.isCollapsed) {
            const range = selection.getRangeAt(0);
            state.body.querySelectorAll(formattingAttachment).forEach(node => {
                if (!node.hasAttribute('contenteditable') && range.intersectsNode(node)) {
                    node.contentEditable = 'false';
                    locked.push(node);
                }
            });
        }
        try {
            return document.execCommand(command, false, value);
        } finally {
            locked.forEach(node => node.removeAttribute('contenteditable'));
        }
    }

    function runFormattingCommand(state, command, value = null) {
        if (state.history && (command === 'undo' || command === 'redo')) {
            return state.history[command]();
        }
        if (!selectionIsInside(state.body)) {
            return false;
        }
        const execute = () => {
            // execCommand (including the context menu's Cut) need not emit
            // beforeinput, so protect its selection here as well.
            protectSelectedMediaBoundary(state.body);
            const bodyBefore = state.body.innerHTML;
            state.body.focus();
            if (command === 'formatBlock' || command === 'insertOrderedList' || command === 'insertUnorderedList') {
                // Native block commands can duplicate cells, split captions or
                // reorder text when the range spans different block types.
                const changed = command === 'formatBlock'
                    ? (value === 'p' && paragraphsFromSelectedLists(state)) || formatTextBlocks(state, value)
                    : formatListWithSelection(state, command);
                if (state.body.innerHTML !== bodyBefore) {
                    normalizeMediaBodyStructure(state.body);
                    markBodyChanged(state);
                }
                return changed;
            }
            const changed = nativeFormattingCommand(state, command, value);
            if (command === 'removeFormat' && selectionIsInside(state.body)) {
                // Firefox's native removeFormat does not remove our <tt> marks.
                const range = window.getSelection().getRangeAt(0);
                const codes = Array.from(new Set(textPortionsInRange(state.body, range)
                    .flatMap(({node}) => inlineCodeAncestors(state.body, node))));
                if (codes.length > 0) removeInlineCode(state, range, codes);
            }
            if (state.body.innerHTML !== bodyBefore) state.bodyDirty = true;
            return changed;
        };
        return state.history ? state.history.transact(execute) : execute();
    }

    function retainFormattingSelection(state, change) {
        const selection = window.getSelection();
        const range = selection.getRangeAt(0).cloneRange();
        const collapsed = range.collapsed;
        const backwards = selection.anchorNode === range.endContainer && selection.anchorOffset === range.endOffset;
        const end = document.createElement('span');
        const start = document.createElement('span');
        const last = range.cloneRange(); last.collapse(false); last.insertNode(end);
        const first = range.cloneRange(); first.collapse(true); first.insertNode(start);
        try {
            change({start, end});
            const selected = document.createRange();
            selected.setStartAfter(start); selected.setEndBefore(end);
            if (collapsed) selected.collapse(true);
            const parents = new Set([start.parentNode, end.parentNode]);
            start.remove(); end.remove();
            parents.forEach(parent => parent.normalize());
            selectRange(state, selected);
            if (backwards && !selected.collapsed) {
                selection.setBaseAndExtent(selected.endContainer, selected.endOffset, selected.startContainer, selected.startOffset);
            }
        } finally { start.remove(); end.remove(); }
    }

    const formattingBlock = 'p, div, table, ul, ol, blockquote, pre, h1, h2, h3, h4, h5, h6, figure, hr';
    const formattingAttachment = '.post-picture, .post-media-picture, figure, [data-post-html-source]';

    function selectedBlockContents(body, range, include) {
        if (range.collapsed) {
            include(range.startContainer);
            return;
        }
        // The extra caret line after PRE or TABLE is not authored content.
        const tail = body.lastElementChild;
        const skipTail = tail?.matches('p.post-editor-body-paragraph') && editorBoundaryParagraphIsEmpty(tail);
        const visit = node => {
            if (!skipTail || !tail.contains(node)) include(node);
        };
        textPortionsInRange(body, range).forEach(({node}) => visit(node));
        body.querySelectorAll('br, img, audio, video, hr, p:empty, li:empty, ' + formattingAttachment).forEach(node => {
            if (range.intersectsNode(node)) visit(node);
        });
    }

    // A list item, quote or table cell can contain both bare text and
    // other blocks. Only wrap contiguous inline content touched by the range.
    function wrapInlineRuns(container, tag, markers) {
        const range = document.createRange();
        range.setStartAfter(markers.start);
        range.setEndBefore(markers.end);
        const blocks = [];
        let run = [];
        function flush() {
            if (!run.length) return;
            const selected = run.some(node => node === markers.start || node === markers.end || range.intersectsNode(node));
            const content = run.some(node => node !== markers.start && node !== markers.end
                && (node instanceof Element || node.textContent.trim() !== ''));
            if (selected && (content || (run.includes(markers.start) && run.includes(markers.end)))) {
                const block = document.createElement(tag);
                run[0].before(block);
                block.append(...run);
                blocks.push(block);
            }
            run = [];
        }
        Array.from(container.childNodes).forEach(node => {
            if (node instanceof Element && node.matches(formattingBlock)) flush();
            else run.push(node);
        });
        flush();
        return blocks;
    }

    function formatTextBlocks(state, tag) {
        const range = window.getSelection().getRangeAt(0);
        const blocks = new Set();
        const include = node => {
            const element = node instanceof Element ? node : node.parentElement;
            if (element?.closest(formattingAttachment)) return;
            const block = element?.closest('p, h1, h2, h3, h4, h5, h6, pre, td, th, li, blockquote, div');
            const quote = tag === 'p' ? element?.closest('blockquote') : null;
            if (quote && state.body.contains(quote)) blocks.add(quote);
            if (block && state.body.contains(block)) blocks.add(block);
        };
        selectedBlockContents(state.body, range, include);
        if (!blocks.size) return false;
        retainFormattingSelection(state, markers => blocks.forEach(block => {
            if (!state.body.contains(block)) return;
            if (block.tagName.toLowerCase() === tag) return;
            if (tag === 'p' && block.tagName === 'BLOCKQUOTE') {
                block.querySelectorAll('div[data-post-html-source]').forEach(node => state.htmlBlocks?.forget(node));
                const fragment = document.createDocumentFragment();
                splitParagraphs(block, fragment, markers);
                block.replaceWith(fragment);
                return;
            }
            if (block.matches('td, th, li, blockquote, div')) {
                wrapInlineRuns(block, tag, markers);
            } else {
                const paragraph = document.createElement(tag);
                Array.from(block.attributes).forEach(({name, value}) => paragraph.setAttribute(name, value));
                if (block.tagName === 'PRE' && tag !== 'pre') preservePreLineBreaks(block);
                paragraph.append(...block.childNodes);
                block.replaceWith(paragraph);
            }
        }));
        return true;
    }

    function preservePreLineBreaks(block) {
        // Literal PRE line feeds stop being visible under prose white-space.
        const walker = document.createTreeWalker(block, NodeFilter.SHOW_TEXT);
        const text = [];
        while (walker.nextNode()) text.push(walker.currentNode);
        text.forEach(node => {
            const lines = node.data.split(/\r\n?|\n/u);
            if (lines.length < 2) return;
            const fragment = document.createDocumentFragment();
            lines.forEach((line, index) => {
                if (index) fragment.append(document.createElement('br'));
                fragment.append(document.createTextNode(line));
            });
            node.replaceWith(fragment);
        });
    }

    function formatListWithSelection(state, command) {
        const range = window.getSelection().getRangeAt(0);
        const ordered = command === 'insertOrderedList';
        if (contextBlockStyle(state.body, range) === (ordered ? 'ordered-list' : 'unordered-list')) {
            return paragraphsFromSelectedLists(state);
        }
        const tag = ordered ? 'ol' : 'ul';
        const items = new Set();
        const blocks = new Set();
        const containers = new Set();
        selectedBlockContents(state.body, range, node => {
            const element = node instanceof Element ? node : node.parentElement;
            const item = element.closest('li');
            if (item && state.body.contains(item)) {
                items.add(item);
                return;
            }
            const block = element.closest(formattingAttachment) || element.closest('p, h1, h2, h3, h4, h5, h6, pre, div, td, th, blockquote, hr');
            if (!block || !state.body.contains(block)) return;
            if (block.matches('div, td, th, blockquote') && !block.matches(formattingAttachment)) containers.add(block);
            else blocks.add(block);
        });
        if (!items.size && !blocks.size && !containers.size) return false;

        retainFormattingSelection(state, markers => {
            containers.forEach(container => {
                wrapInlineRuns(container, 'p', markers).forEach(block => blocks.add(block));
            });
            splitSelectedLists(state, items, tag, markers);
            const parents = new Set(Array.from(blocks, block => block.parentNode));
            parents.forEach(parent => {
                let list = null;
                Array.from(parent.childNodes).forEach(block => {
                    if (!blocks.has(block)) {
                        if (list && block instanceof Text && !block.data.trim()) list.append(block);
                        else list = null;
                        return;
                    }
                    if (!list) {
                        list = document.createElement(tag);
                        block.before(list);
                    }
                    const item = document.createElement('li');
                    list.append(item);
                    if (block.matches(formattingAttachment + ', hr')) {
                        if (block.hasAttribute('data-post-html-source')) state.htmlBlocks?.forget(block);
                        item.append(block);
                    } else {
                        if (block.tagName === 'PRE') preservePreLineBreaks(block);
                        item.append(...block.childNodes);
                        block.remove();
                    }
                });
            });
        });
        return true;
    }

    // Native paste can put paragraphs inside an italic or bold run. Split
    // the run around each block before wrapping the remaining text in P.
    function liftInlineBlocks(source) {
        for (const mark of Array.from(source.children)) {
            if (!mark.matches(inlineFormatting) || mark.matches('[contenteditable="false"]')
                || !mark.querySelector(formattingBlock)) continue;
            liftInlineBlocks(mark);
            let run = null;
            const copy = () => {
                const wrapper = mark.cloneNode(false);
                mark.removeAttribute('id');
                return wrapper;
            };
            for (const child of Array.from(mark.childNodes)) {
                if (child instanceof Element && child.matches(formattingBlock)) {
                    if (child.matches('p, h1, h2, h3, h4, h5, h6, pre')) {
                        const wrapper = copy();
                        wrapper.append(...child.childNodes);
                        child.append(wrapper);
                    }
                    mark.before(child);
                    run = null;
                } else {
                    if (!run) {
                        run = copy();
                        mark.before(run);
                    }
                    run.append(child);
                }
            }
            mark.remove();
        }
    }

    function splitParagraphs(source, target, {start, end} = {}) {
        liftInlineBlocks(source);
        const heading = source.matches(headingTags);
        let paragraph = null;
        Array.from(source.childNodes).forEach(node => {
            if (node instanceof Text && node.length === 0) return;
            // A selection boundary beside a block is not an empty paragraph.
            if ((node === start || node === end) && !paragraph) {
                target.append(node);
            } else if (node instanceof Element && node.matches(formattingBlock)) {
                paragraph = null;
                target.append(node);
            } else {
                if (!paragraph) {
                    paragraph = heading ? source.cloneNode(false) : document.createElement('p');
                    if (heading) source.removeAttribute('id');
                    target.append(paragraph);
                }
                paragraph.append(node);
            }
        });
    }

    function splitSelectedLists(state, items, tag, markers) {
        if (!items.size) return;
        // Work from the innermost list out. Each contiguous group outside
        // the selection retains its original numbering, even in reversed lists.
        Array.from(state.body.querySelectorAll('ol, ul')).reverse().forEach(list => {
            if (list.localName === tag || !Array.from(list.children).some(item => items.has(item))) return;
            list.querySelectorAll('div[data-post-html-source]').forEach(node => state.htmlBlocks?.forget(node));
            const replacement = document.createDocumentFragment();
            let group = null;
            const step = list.hasAttribute('reversed') ? -1 : 1;
            const count = Array.from(list.children).filter(node => node.tagName === 'LI').length;
            let number = Number(list.getAttribute('start') ?? (step < 0 ? count : 1));
            Array.from(list.childNodes).forEach(item => {
                if (!(item instanceof HTMLLIElement)) {
                    (group || replacement).append(item);
                    return;
                }
                if (item.hasAttribute('value')) number = Number(item.getAttribute('value'));
                const type = items.has(item) ? tag : list.localName;
                if (!type) {
                    group = null;
                    if (!item.hasChildNodes()) item.append(document.createElement('br'));
                    splitParagraphs(item, replacement, markers);
                } else {
                    if (group?.localName !== type) {
                        group = type === tag ? document.createElement(type) : list.cloneNode(false);
                        if (replacement.firstElementChild) group.removeAttribute('id');
                        if (type === 'ol' && list.localName === 'ol') group.setAttribute('start', String(number));
                        replacement.append(group);
                    }
                    group.append(item);
                }
                number += step;
            });
            list.replaceWith(replacement);
        });
    }

    function paragraphsFromSelectedLists(state) {
        const range = window.getSelection().getRangeAt(0);
        const items = new Set();
        selectedBlockContents(state.body, range, node => {
            const element = node instanceof Element ? node : node.parentElement;
            const item = element.closest('li');
            if (item && state.body.contains(item)) items.add(item);
        });
        if (!items.size) return false;
        retainFormattingSelection(state, markers => {
            splitSelectedLists(state, items, null, markers);
            // A selection may contain a heading outside or inside a list too.
            // Convert those blocks without native formatBlock merging neighbours.
            const markedRange = document.createRange();
            markedRange.setStartAfter(markers.start);
            markedRange.setEndBefore(markers.end);
            Array.from(state.body.querySelectorAll('h1, h2, h3, h4, h5, h6, pre, blockquote')).reverse().forEach((block) => {
                if (!markedRange.intersectsNode(block)) return;
                const paragraph = document.createElement('p');
                Array.from(block.attributes).forEach(({name, value}) => paragraph.setAttribute(name, value));
                block.querySelectorAll('div[data-post-html-source]').forEach(node => state.htmlBlocks?.forget(node));
                if (block.tagName === 'PRE') preservePreLineBreaks(block);
                paragraph.append(...block.childNodes);
                block.replaceWith(paragraph);
            });
            // Chromium can create <p><ol>…</ol></p> while editing. Do not carry
            // that invalid wrapper into the resulting paragraphs or saved HTML.
            Array.from(state.body.querySelectorAll('p')).reverse().forEach((paragraph) => {
                if (!paragraph.querySelector(formattingBlock)) return;
                const replacement = document.createDocumentFragment();
                splitParagraphs(paragraph, replacement, markers);
                paragraph.replaceWith(replacement);
            });
        });
        return true;
    }

    function rangeIsInside(element, range) {
        return element.contains(range.startContainer)
            && element.contains(range.endContainer)
            && element.contains(range.commonAncestorContainer);
    }

    function contextBoundaryNode(container, offset, backwards) {
        if (!(container instanceof Element) || container.childNodes.length === 0) {
            return container;
        }
        let node;
        if (backwards) {
            node = container.childNodes[Math.max(0, Math.min(offset - 1, container.childNodes.length - 1))];
            while (node instanceof Element && node.lastChild) {
                node = node.lastChild;
            }
        } else {
            node = container.childNodes[Math.min(offset, container.childNodes.length - 1)];
            while (node instanceof Element && node.firstChild) {
                node = node.firstChild;
            }
        }
        return node;
    }

    function contextBlockElement(root, node) {
        let element = node instanceof Element ? node : node.parentElement;
        let fallback = null;
        while (element && element !== root) {
            if (['BLOCKQUOTE', 'PRE', 'OL', 'UL'].includes(element.tagName)) {
                return element;
            }
            if (fallback === null && ['P', 'H2', 'H3', 'H4'].includes(element.tagName)) {
                fallback = element;
            }
            element = element.parentElement;
        }
        return fallback;
    }

    function contextBlockStyle(root, range) {
        const startNode = contextBoundaryNode(range.startContainer, range.startOffset, range.collapsed);
        const endNode = range.collapsed
            ? startNode
            : contextBoundaryNode(range.endContainer, range.endOffset, true);
        const start = contextBlockElement(root, startNode);
        const end = contextBlockElement(root, endNode);
        if (!(start instanceof Element) || !(end instanceof Element) || start.tagName !== end.tagName) {
            return null;
        }
        return {
            'P': 'paragraph',
            'H2': 'h2',
            'H3': 'h3',
            'H4': 'h4',
            'BLOCKQUOTE': 'quote',
            'PRE': 'code',
            'OL': 'ordered-list',
            'UL': 'unordered-list',
        }[start.tagName] || null;
    }

    function styledBlockAtCaretEnd(root, selection) {
        if (!selection || selection.rangeCount === 0) {
            return null;
        }
        const range = selection.getRangeAt(0);
        if (!range.collapsed || !rangeIsInside(root, range)) {
            return null;
        }
        const caretNode = contextBoundaryNode(range.startContainer, range.startOffset, true);
        const block = contextBlockElement(root, caretNode);
        if (!(block instanceof HTMLElement) || !['BLOCKQUOTE', 'PRE'].includes(block.tagName)) {
            return null;
        }
        const tail = range.cloneRange();
        tail.setEnd(block, block.childNodes.length);
        const remaining = tail.cloneContents();
        if (
            (block.tagName === 'PRE' ? remaining.textContent !== '' : remaining.textContent.trim() !== '')
            || remaining.querySelector('img, audio, video, figure, hr')
        ) {
            return null;
        }
        return block;
    }

    function quoteAtCaret(root, selection) {
        const block = styledBlockAtCaretEnd(root, selection);
        return block?.tagName === 'BLOCKQUOTE' ? block : null;
    }

    function navigationInlineCodeAtNode(root, node) {
        let code = null;
        let element = node instanceof Element ? node : node?.parentElement;
        while (element && element !== root) {
            if (isInlineCodeElement(element)) code = element;
            element = element.parentElement;
        }
        return code;
    }

    function inlineCodeAtCaretBoundary(root, selection, atEnd) {
        if (!selection || selection.rangeCount !== 1) {
            return null;
        }
        const range = selection.getRangeAt(0);
        if (!range.collapsed || !rangeIsInside(root, range)) {
            return null;
        }

        const candidate = range.startContainer instanceof HTMLElement
            ? range.startContainer.childNodes[range.startOffset] : null;
        const inlineCode = navigationInlineCodeAtNode(root, range.startContainer)
            || (!atEnd && isInlineCodeElement(candidate) ? candidate : null);
        if (!(inlineCode instanceof HTMLElement)) {
            return null;
        }

        const edge = range.cloneRange();
        if (atEnd) edge.setEnd(inlineCode, inlineCode.childNodes.length);
        else edge.setStart(inlineCode, 0);
        return edge.cloneContents().textContent === '' ? inlineCode : null;
    }

    function focusAtInlineCodeBoundary(state, inlineCode, after) {
        const parent = inlineCode.parentNode;
        if (!parent) return false;
        const sibling = after ? inlineCode.nextSibling : inlineCode.previousSibling;
        const range = document.createRange();
        const marker = sibling instanceof HTMLElement && sibling.hasAttribute('data-post-inline-code-exit')
            ? sibling : document.createElement('span');
        if (!marker.hasAttribute('data-post-inline-code-exit')) {
            marker.setAttribute('data-post-inline-code-exit', '');
            marker.setAttribute('contenteditable', 'false');
            marker.setAttribute('aria-hidden', 'true');
            parent.insertBefore(marker, after ? inlineCode.nextSibling : inlineCode);
        }
        const neighbour = after ? marker.nextSibling : marker.previousSibling;
        if (isInlineCodeElement(neighbour)) {
            const shield = marker.cloneNode(false);
            shield.removeAttribute('class');
            parent.insertBefore(shield, after ? neighbour : marker);
        }
        // Keep a noneditable separator on the code side of the insertion
        // point. Bare DOM/text edges can inherit the neighbouring code style.
        if (after) range.setStartAfter(marker);
        else range.setStartBefore(marker);
        range.collapse(true);
        return selectRange(state, range);
    }

    function moveBeforeInlineCode(event, state) {
        if (event.target !== state.body || event.key !== 'ArrowLeft' || event.isComposing || event.shiftKey
            || event.altKey || event.ctrlKey || event.metaKey) return false;
        const inlineCode = inlineCodeAtCaretBoundary(state.body, window.getSelection(), false);
        if (!inlineCode || inlineCode.closest('pre')) return false;
        event.preventDefault();
        event.stopPropagation();
        return focusAtInlineCodeBoundary(state, inlineCode, false);
    }

    function moveToInlineCodeBoundaryClick(event, state) {
        if (event.button !== 0 || event.detail > 1 || event.shiftKey || event.altKey
            || event.ctrlKey || event.metaKey || state.imageCaptionEditor || state.mediaCaptionEditors.size > 0) return false;
        if (!(event.target instanceof Element) || !state.body.contains(event.target)) return false;
        const selection = window.getSelection();
        const range = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
        const previous = range?.startContainer.nodeType === Node.TEXT_NODE
            ? (range.startOffset === 0 ? range.startContainer.previousSibling : null)
            : range?.startContainer.childNodes[range.startOffset - 1];
        const inlineCode = navigationInlineCodeAtNode(state.body, event.target)
            || inlineCodeAtCaretBoundary(state.body, selection, true)
            || (isInlineCodeElement(previous) ? previous : null);
        if (!inlineCode || !state.body.contains(inlineCode) || inlineCode.closest('pre, [contenteditable="false"]')
            || !selection?.isCollapsed) return false;
        const rects = inlineCode.getClientRects();
        const first = rects[0];
        const last = rects[rects.length - 1];
        const computedStyle = getComputedStyle(inlineCode);
        const before = first && event.clientY >= first.top && event.clientY <= first.bottom
            && event.clientX >= first.left && event.clientX < first.left + (parseFloat(computedStyle.paddingLeft) || 0);
        const after = last && event.clientY >= last.top && event.clientY <= last.bottom
            && event.clientX >= last.right - (parseFloat(computedStyle.paddingRight) || 0);
        // Padding at either outer edge and the empty space after the last
        // fragment belong outside inline code. Glyphs, intermediate wrapped lines,
        // drags and multi-click selections keep their native behaviour.
        if (!before && !after) return false;
        event.preventDefault();
        return focusAtInlineCodeBoundary(state, inlineCode, Boolean(after));
    }

    function restoreInlineCodeBoundary(state) {
        const selection = window.getSelection();
        const range = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
        const parent = range?.startContainer;
        if (!range?.collapsed || !(parent instanceof HTMLElement) || !state.body.contains(parent)) return;
        const next = parent.childNodes[range.startOffset];
        const previous = parent.childNodes[range.startOffset - 1];
        const code = isInlineCodeElement(next) ? next : isInlineCodeElement(previous) ? previous : null;
        if (code && !code.closest('pre, [contenteditable="false"]')) {
            focusAtInlineCodeBoundary(state, code, code === previous);
        }
    }

    function moveIntoInlineCode(event, state) {
        if (event.target !== state.body || !['ArrowLeft', 'ArrowRight'].includes(event.key)
            || event.isComposing || event.shiftKey || event.altKey || event.ctrlKey || event.metaKey) return false;
        const selection = window.getSelection();
        const range = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
        if (!range?.collapsed) return false;
        const parent = range.startContainer;
        const next = parent.nodeType === Node.TEXT_NODE
            ? (range.startOffset === parent.data.length ? parent.nextSibling : null)
            : parent.childNodes[range.startOffset];
        const previous = parent.nodeType === Node.TEXT_NODE
            ? (range.startOffset === 0 ? parent.previousSibling : null)
            : parent.childNodes[range.startOffset - 1];
        const marker = event.key === 'ArrowRight' ? next : previous;
        if (!(marker instanceof HTMLElement) || !marker.hasAttribute('data-post-inline-code-exit')) return false;
        const code = event.key === 'ArrowRight' ? marker.nextSibling : marker.previousSibling;
        if (!isInlineCodeElement(code)) return false;
        event.preventDefault();
        event.stopPropagation();
        const inside = document.createRange();
        inside.selectNodeContents(code);
        inside.collapse(event.key === 'ArrowRight');
        return selectRange(state, inside);
    }

    function moveAfterInlineCode(event, state) {
        if (
            event.key !== 'ArrowRight'
            || event.isComposing
            || event.shiftKey
            || event.altKey
            || event.ctrlKey
            || event.metaKey
        ) {
            return false;
        }
        const inlineCode = inlineCodeAtCaretBoundary(state.body, window.getSelection(), true);
        if (!inlineCode) {
            return false;
        }

        event.preventDefault();
        event.stopPropagation();
        return focusAtInlineCodeBoundary(state, inlineCode, true);
    }

    function exitStyledBlockOnEnter(event, state) {
        if (
            event.key !== 'Enter'
            || event.isComposing
            || event.shiftKey
            || event.altKey
            || event.ctrlKey
            || event.metaKey
        ) {
            return false;
        }
        const block = styledBlockAtCaretEnd(state.body, window.getSelection());
        if (!block) return splitListTextBlock(event, state);
        event.preventDefault();
        const empty = (block.tagName === 'PRE' ? block.textContent === '' : block.textContent.trim() === '')
            && !block.querySelector('img, audio, video, figure, hr, table, ul, ol, [data-post-html-source]');
        const following = block.tagName === 'PRE' ? block.nextElementSibling : null;
        if (!empty && following?.classList.contains('post-editor-body-paragraph')
            && editorBoundaryParagraphIsEmpty(following)) {
            // Reuse the editor's trailing caret line instead of inserting a
            // second blank paragraph. This changes only the selection.
            const range = document.createRange();
            range.selectNodeContents(following);
            range.collapse(true);
            return selectRange(state, range);
        }
        if (empty) {
            // An empty quote has no run of text to unwrap. Keep one editable
            // line at its position, including when it sits inside a list.
            const replaceEmptyBlock = () => {
                const paragraph = document.createElement('p');
                paragraph.append(document.createElement('br'));
                block.parentNode.insertBefore(paragraph, block);
                block.remove();
                const range = document.createRange();
                range.selectNodeContents(paragraph);
                range.collapse(true);
                selectRange(state, range);
            };
            if (state.history) state.history.transact(replaceEmptyBlock);
            else replaceEmptyBlock();
        } else {
            const range = document.createRange();
            range.setStartAfter(block);
            range.collapse(true);
            selectRange(state, range);
            // Use the browser's edit transaction so Undo also removes this paragraph.
            runFormattingCommand(state, 'insertHTML', '<p><br></p>');
        }
        markBodyChanged(state);
        return true;
    }

    function exitQuoteOnEnter(event, state) {
        const block = styledBlockAtCaretEnd(state.body, window.getSelection());
        return block?.tagName === 'BLOCKQUOTE' && exitStyledBlockOnEnter(event, state);
    }

    function selectRange(state, range) {
        if (!rangeIsInside(state.body, range)) {
            return false;
        }
        state.body.focus({preventScroll: true});
        const selection = window.getSelection();
        if (!selection) {
            return false;
        }
        selection.removeAllRanges();
        selection.addRange(range);
        syncBoundaryCaret();
        return true;
    }

    function closeContextMenu(state, restoreSelection) {
        const context = state.contextMenu;
        if (!context) {
            return;
        }

        const range = context.range.cloneRange();
        context.imageEvents?.abort();
        context.imageResizeObserver?.disconnect();
        context.anchor.remove();
        state.contextMenu = null;
        state.card.querySelector('.post-edit-menu')?.setAttribute('aria-expanded', 'false');
        if (restoreSelection) {
            selectRange(state, range);
        }
    }

    function detachContextMenu(state) {
        const context = state.contextMenu;
        if (!context) {
            return null;
        }
        const snapshot = {
            range: context.range.cloneRange(),
            selected: context.selected,
            targetLink: context.targetLink,
            targetImage: context.targetImage,
        };
        closeContextMenu(state, false);
        return snapshot;
    }

    function contextLink(context) {
        if (context.targetLink instanceof HTMLAnchorElement && context.targetLink.isConnected) {
            return context.targetLink;
        }

        const node = context.range.startContainer;
        const element = node instanceof Element ? node : node.parentElement;
        const link = element?.closest('a');
        return link instanceof HTMLAnchorElement ? link : null;
    }

    function createContextMenuAnchor() {
        const namespace = 'http://www.w3.org/2000/svg';
        const anchor = document.createElementNS(namespace, 'svg');
        anchor.classList.add('post-editor-context-anchor');
        anchor.setAttribute('focusable', 'false');
        anchor.setAttribute('role', 'presentation');
        const viewport = document.createElementNS(namespace, 'foreignObject');
        anchor.append(viewport);
        // Keep menu controls out of the editable HTML and its live selection.
        // SVG geometry positions the overlay without CSP-blocked inline CSS.
        document.body.append(anchor);
        return {anchor, viewport};
    }

    function contextMenuPoint(state, range, event, targetImage) {
        if (Number.isFinite(event?.clientX) && Number.isFinite(event?.clientY)) {
            return {x: event.clientX, y: event.clientY};
        }
        if (targetImage) {
            const rect = targetImage.getBoundingClientRect();
            return {x: rect.left, y: rect.top};
        }
        const visible = Array.from(range.getClientRects()).filter((rect) => {
            return rect.height > 0 && rect.bottom > 12 && rect.top < window.innerHeight - 12;
        });
        let rect = visible.at(-1) || range.getBoundingClientRect();
        if (rect.height === 0) {
            rect = state.body.getBoundingClientRect();
        }
        return {x: rect.left, y: rect.bottom};
    }

    function contextMenuPosition(point, size, viewport) {
        const margin = 12;
        const gap = 4;
        const x = point.x + gap + size.width <= viewport.width - margin
            ? point.x + gap
            : point.x - gap - size.width;
        const y = point.y + gap + size.height <= viewport.height - margin
            ? point.y + gap
            : point.y - gap - size.height;
        return {
            x: Math.max(margin, Math.min(x, viewport.width - size.width - margin)),
            y: Math.max(margin, Math.min(y, viewport.height - size.height - margin)),
        };
    }

    function positionContextMenu(context) {
        const {menu, viewport, point} = context;
        viewport.setAttribute('x', '0');
        viewport.setAttribute('y', '0');
        viewport.setAttribute('width', String(window.innerWidth));
        viewport.setAttribute('height', String(window.innerHeight));
        // On narrow screens the existing bottom sheet occupies the viewport.
        if (getComputedStyle(menu).position === 'fixed') {
            return;
        }
        const rect = menu.getBoundingClientRect();
        const position = contextMenuPosition(point, rect, {
            width: window.innerWidth,
            height: window.innerHeight,
        });
        viewport.setAttribute('x', String(position.x));
        viewport.setAttribute('y', String(position.y));
        viewport.setAttribute('width', String(rect.width));
        viewport.setAttribute('height', String(rect.height));
    }

    function visibleContextButtons(menu) {
        return Array.from(menu.querySelectorAll('button:not(:disabled)')).filter((button) => {
            return button.getClientRects().length > 0;
        });
    }

    function applyContextBlockState(menu, blockStyle) {
        ['paragraph', 'h2', 'h3', 'h4', 'quote', 'code', 'ordered-list', 'unordered-list'].forEach((action) => {
            const button = menu.querySelector(`[data-context-action="${action}"]`);
            if (!(button instanceof HTMLButtonElement)) {
                return;
            }
            const active = action === blockStyle;
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-pressed', String(active));
        });
    }

    function showContextMain(state) {
        const context = state.contextMenu;
        if (!context) {
            return;
        }
        const imageMode = context.targetImage instanceof HTMLImageElement;
        context.main.hidden = imageMode;
        context.linkPanel.hidden = true;
        context.imagePanel.hidden = !imageMode;
        context.linkError.hidden = true;
        context.linkError.textContent = '';
        if (imageMode) {
            context.imagePanel.querySelector('button, input')?.focus({preventScroll: true});
        } else {
            visibleContextButtons(context.main)[0]?.focus({preventScroll: true});
        }
        positionContextMenu(context);
    }

    function showLinkPanel(state) {
        const context = state.contextMenu;
        if (!context) {
            return;
        }
        const link = contextLink(context);
        context.main.hidden = true;
        context.linkPanel.hidden = false;
        context.imagePanel.hidden = true;
        context.linkError.hidden = true;
        context.linkError.textContent = '';
        context.linkInput.value = link?.getAttribute('href') || '';
        context.removeLink.hidden = !link;
        context.linkInput.focus({preventScroll: true});
        context.linkInput.select();
        positionContextMenu(context);
    }

    function normalizeLinkUrl(value) {
        const url = String(value).trim();
        if (url === '') {
            return '';
        }
        if (
            /[\u0000-\u001f\u007f\s]/u.test(url)
            || /^(?:data|file|javascript|vbscript):/iu.test(url)
        ) {
            return null;
        }
        return url;
    }

    function markBodyChanged(state) {
        clearAiChangeMarks(state.body);
        state.bodyDirty = true;
        state.htmlBlocks?.prepare();
        clearError(state.form);
        clearStatus(state.card);
        state.history?.schedule();
    }

    function imageNeedsGeneratedAlt(image) {
        return !image.hasAttribute('alt') || (image.getAttribute('alt') || '').trim() === '';
    }

    function aiAltEnabled() {
        return editorConfig().aiAltEnabled === true;
    }

    function aiAltContext(state) {
        return textFromHtml(editableBodyHtml(state))
            .replace(/\s+/gu, ' ')
            .trim()
            .slice(0, 50000);
    }

    function hasFailedMissingImageAlt(state) {
        return Array.from(state.body.querySelectorAll('img')).some((image) => (
            imageNeedsGeneratedAlt(image) && state.aiAltFailures.has(image)
        ));
    }

    function updateAiAltStatus(state, applied = false) {
        if (editorStates.get(state.card) !== state) {
            return;
        }
        if (state.aiAltStatusPending > 0) {
            showAiFeedback(
                state, 'working',
                editorConfig().aiAltWorking || 'AI is creating alt text…',
            );
            return;
        }
        if (hasFailedMissingImageAlt(state)) {
            showAiFeedback(state);
            showEditorStatus(
                state,
                editorConfig().aiAltFailed || 'Unable to create alt text. Add it manually or try again.',
                true,
            );
            return;
        }
        if (applied) {
            showAiFeedback(
                state, 'applied',
                editorConfig().aiAltApplied || 'AI added alt text.',
            );
        }
    }

    function cancelImageAlt(state, image) {
        const record = state.aiAltImages.get(image);
        if (record) {
            record.cancelled = true;
            record.controller?.abort();
        }
        state.aiAltFailures.delete(image);
    }

    async function requestImageAlt(state, image, source, record) {
        if (
            record.cancelled
            || editorStates.get(state.card) !== state
            || !state.body.contains(image)
        ) {
            return 'cancelled';
        }

        const controller = new AbortController();
        record.controller = controller;
        record.status = 'generating';
        state.aiAltControllers.add(controller);
        const expectedAlt = image.getAttribute('alt') || '';
        const expectedSrc = image.getAttribute('src') || '';
        try {
            const preview = await prepareAiAltPreview(source || image, controller.signal);
            throwIfAiAltAborted(controller.signal);

            const token = state.form.elements.namedItem('inplace_token');
            const data = new FormData();
            data.set('inplace_action', 'ai_alt');
            data.set('inplace_token', token instanceof HTMLInputElement ? token.value : '');
            data.set('title', state.title.textContent || '');
            data.set('text', aiAltContext(state));
            data.set(
                'image_alt_source',
                preview.blob,
                `image-alt.${preview.extension}`,
            );

            const {response, data: payload} = await window.RegisterEditorRequest.requestJson(state.form.action, {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: controller.signal,
            }, {timeoutMs: editorConfig().saveTimeoutMs, timeoutMessage: editorConfig().saveTimeout});

            if (
                !response.ok
                || !payload
                || payload.success !== true
                || payload.action !== 'ai_alt'
                || typeof payload.result !== 'string'
                || payload.result.trim() === ''
            ) {
                throw new Error(payload?.message || editorConfig().aiAltFailed || 'Unable to create alt text.');
            }

            if (
                record.cancelled
                || editorStates.get(state.card) !== state
                || !state.body.contains(image)
                || image.getAttribute('src') !== expectedSrc
                || (image.getAttribute('alt') || '') !== expectedAlt
            ) {
                return 'cancelled';
            }

            image.setAttribute('alt', payload.result.trim());
            state.aiAltFailures.delete(image);
            markBodyChanged(state);
            return 'applied';
        } catch (error) {
            if (error instanceof DOMException && error.name === 'AbortError') {
                return 'cancelled';
            }
            state.aiAltFailures.add(image);
            return 'failed';
        } finally {
            state.aiAltControllers.delete(controller);
            record.controller = null;
        }
    }

    function queueImageAlt(state, image, source = null, force = false, showStatus = true) {
        if (
            !aiAltEnabled()
            || !(image instanceof HTMLImageElement)
            || !state.body.contains(image)
            || (!force && !imageNeedsGeneratedAlt(image))
        ) {
            return Promise.resolve('skipped');
        }

        const current = state.aiAltImages.get(image);
        if (current && !force && !current.cancelled) {
            return current.promise;
        }
        if (current) {
            current.cancelled = true;
            current.controller?.abort();
        }

        const record = {
            status: 'queued',
            cancelled: false,
            controller: null,
            promise: null,
        };
        ++state.aiAltPending;
        if (showStatus) {
            ++state.aiAltStatusPending;
            updateAiAltStatus(state);
        }
        const task = state.aiAltTail
            .catch(() => 'cancelled')
            .then(() => requestImageAlt(state, image, source, record));
        record.promise = task;
        state.aiAltImages.set(image, record);
        state.aiAltTasks.add(task);
        state.aiAltTail = task;
        task.then((outcome) => {
            --state.aiAltPending;
            if (showStatus) {
                --state.aiAltStatusPending;
            }
            if (state.aiAltImages.get(image) === record) {
                state.aiAltImages.delete(image);
            }
            updateAiAltStatus(state, showStatus && outcome === 'applied');
        }).finally(() => {
            state.aiAltTasks.delete(task);
        });
        return task;
    }

    function generateMissingImageAlts(state) {
        if (!aiAltEnabled()) {
            return;
        }
        state.body.querySelectorAll('img').forEach((image) => {
            if (imageNeedsGeneratedAlt(image)) {
                queueImageAlt(state, image);
            }
        });
    }

    function imageTargetLink(state, image) {
        const link = image.closest('a');
        return link instanceof HTMLAnchorElement && state.body.contains(link) ? link : null;
    }

    function linkableImageNode(state, image) {
        const proportional = image.closest('.post-proportional-wrapper');
        if (proportional instanceof HTMLElement && state.body.contains(proportional)) {
            return proportional;
        }

        const picture = image.closest('picture');
        if (picture instanceof HTMLPictureElement && state.body.contains(picture)) {
            return picture;
        }

        return image;
    }

    function imageCaptionContext(state, image) {
        const legacyHost = image.closest('.post-picture, figure');
        if (legacyHost instanceof HTMLElement && state.body.contains(legacyHost)) {
            const legacyCaption = legacyHost.matches('.post-picture')
                ? legacyHost.querySelector(':scope > .post-caption.post-media-overlay-caption')
                : legacyHost.querySelector(':scope > figcaption.post-media-overlay-caption');
            if (legacyCaption instanceof HTMLElement) {
                legacyCaption.classList.remove('post-media-overlay-caption', 'is-editing-caption');
                legacyCaption.removeAttribute('data-caption-font');
                legacyCaption.removeAttribute('data-caption-background');
                legacyCaption.removeAttribute('contenteditable');
                legacyCaption.removeAttribute('role');
                legacyCaption.removeAttribute('aria-label');
                legacyCaption.removeAttribute('aria-multiline');
                legacyCaption.removeAttribute('spellcheck');
                legacyCaption.removeAttribute('data-placeholder');
                legacyCaption.removeAttribute('tabindex');
                legacyHost.classList.remove('post-media-overlay');
                state.bodyDirty = true;
            }
        }

        const generated = image.closest('[data-post-media-overlay]');
        if (generated instanceof HTMLElement && state.body.contains(generated)) {
            return {
                wrapper: generated,
                caption: generated.querySelector(':scope > .post-media-overlay-caption'),
                generated: true,
            };
        }

        return {wrapper: null, caption: null, generated: false};
    }

    function imageCaptionText(state, image) {
        return imageCaptionContext(state, image).caption?.textContent || '';
    }

    function setImageLink(state, image, url) {
        const existing = imageTargetLink(state, image);
        if (existing) {
            existing.setAttribute('href', url);
            return;
        }

        const node = linkableImageNode(state, image);
        const link = document.createElement('a');
        link.className = 'post-media-image-link';
        link.setAttribute('href', url);
        node.replaceWith(link);
        link.append(node);
    }

    function removeImageLink(state, image) {
        const link = imageTargetLink(state, image);
        if (!link) {
            return false;
        }

        const fragment = document.createDocumentFragment();
        while (link.firstChild) {
            fragment.append(link.firstChild);
        }
        link.replaceWith(fragment);
        return true;
    }

    function ensureImageCaption(state, image) {
        let context = imageCaptionContext(state, image);
        if (!(context.wrapper instanceof HTMLElement)) {
            const link = imageTargetLink(state, image);
            const visual = linkableImageNode(state, image);
            const media = link && link.contains(visual) ? link : visual;
            const wrapper = document.createElement('span');
            wrapper.className = 'post-media-overlay';
            wrapper.dataset.postMediaOverlay = '';
            wrapper.setAttribute('role', 'figure');
            media.replaceWith(wrapper);
            wrapper.append(media);
            context = {wrapper, caption: null, generated: true};
        }

        let caption = context.caption;
        if (!(caption instanceof HTMLElement)) {
            caption = document.createElement('span');
            context.wrapper.append(caption);
        }

        context.wrapper.classList.add('post-media-overlay');
        caption.classList.add('post-media-overlay-caption');
        if (!caption.hasAttribute('data-caption-font')) {
            caption.dataset.captionFont = 'sans';
        }
        if (!caption.hasAttribute('data-caption-background')) {
            caption.dataset.captionBackground = 'dark';
        }
        return {...context, caption};
    }

    function applyImageCaption(state, image, value) {
        const text = String(value).replace(/\r\n?/gu, '\n').trim();
        const context = imageCaptionContext(state, image);

        if (text === '') {
            context.caption?.remove();
            context.wrapper?.classList.remove('post-media-overlay');
            if (context.generated && context.wrapper instanceof HTMLElement) {
                const fragment = document.createDocumentFragment();
                while (context.wrapper.firstChild) {
                    fragment.append(context.wrapper.firstChild);
                }
                context.wrapper.replaceWith(fragment);
            }
            return;
        }

        const captionContext = ensureImageCaption(state, image);
        captionContext.caption.textContent = text;
    }

    function imageCaptionEditorText(caption) {
        const text = typeof caption.innerText === 'string' ? caption.innerText : caption.textContent;
        return String(text || '').replace(/\r\n?/gu, '\n').trim();
    }

    function finishImageCaptionEditing(state, commit, restoreFocus = false) {
        const editor = state.imageCaptionEditor;
        if (!editor) {
            return;
        }
        // Read the rendered text while the caption is still editable. WebKit
        // can omit it from innerText once the overlay's clipping is restored.
        const text = commit ? imageCaptionEditorText(editor.caption) : editor.original;
        state.imageCaptionEditor = null;
        editor.controller.abort();
        editor.history?.destroy();
        if (document.activeElement === editor.caption) {
            editor.caption.blur();
        }
        window.getSelection()?.removeAllRanges();
        editor.caption.classList.remove('is-editing-caption');
        editor.caption.removeAttribute('contenteditable');
        editor.caption.removeAttribute('role');
        editor.caption.removeAttribute('aria-label');
        editor.caption.removeAttribute('aria-multiline');
        editor.caption.removeAttribute('spellcheck');
        editor.caption.removeAttribute('data-placeholder');
        editor.caption.removeAttribute('tabindex');
        editor.toolbar.remove();
        if (editor.bodyContentEditable === null) {
            state.body.removeAttribute('contenteditable');
        } else {
            state.body.setAttribute('contenteditable', editor.bodyContentEditable);
        }

        const styleChanged = text !== '' && (
            editor.caption.dataset.captionFont !== editor.originalFont
            || editor.caption.dataset.captionBackground !== editor.originalBackground
        );
        applyImageCaption(state, editor.image, text);
        if (!commit) {
            if (editor.originalFontAttribute === null) {
                editor.caption.removeAttribute('data-caption-font');
            } else {
                editor.caption.setAttribute('data-caption-font', editor.originalFontAttribute);
            }
            if (editor.originalBackgroundAttribute === null) {
                editor.caption.removeAttribute('data-caption-background');
            } else {
                editor.caption.setAttribute('data-caption-background', editor.originalBackgroundAttribute);
            }
        }

        if (commit && (text !== editor.original || styleChanged)) {
            markBodyChanged(state);
        } else if (!commit) {
            // Cancelling the caption must retain unrelated changes (for example,
            // an AI image description that completed during this session).
            state.bodyDirty = editor.bodyDirtyBefore || editableBodyHtml(state) !== editor.bodyHtmlBefore;
        }
        if (restoreFocus) {
            // Focusing an editing host without a Range leaves WebKit's Select
            // All/Backspace acting on the page instead of the post.
            focusEdge(state.body, true);
        }
        state.history?.record();
    }

    function beginImageCaptionEditing(state, image, placeholder) {
        finishInlineMediaCaptions(state);
        finishImageCaptionEditing(state, true, false);
        state.history?.before();
        const originalContext = imageCaptionContext(state, image);
        const original = (originalContext.caption?.textContent || '').replace(/\r\n?/gu, '\n').trim();
        const originalFontAttribute = originalContext.caption?.getAttribute('data-caption-font') ?? null;
        const originalBackgroundAttribute = originalContext.caption?.getAttribute('data-caption-background') ?? null;
        const bodyHtmlBefore = editableBodyHtml(state);
        const context = ensureImageCaption(state, image);
        const caption = context.caption;
        const toolbarTemplate = editorTemplate('.post-image-caption-toolbar-template');
        const toolbarFragment = toolbarTemplate instanceof HTMLTemplateElement
            ? toolbarTemplate.content.cloneNode(true)
            : null;
        const toolbar = toolbarFragment?.querySelector('.post-media-caption-toolbar');
        if (!(toolbar instanceof HTMLElement)) {
            applyImageCaption(state, image, original);
            return;
        }
        context.wrapper.append(toolbar);
        const controller = new AbortController();
        state.imageCaptionEditor = {
            image,
            caption,
            toolbar,
            controller,
            original,
            originalFontAttribute,
            originalBackgroundAttribute,
            originalFont: originalFontAttribute || 'sans',
            originalBackground: originalBackgroundAttribute || 'dark',
            bodyDirtyBefore: state.bodyDirty,
            bodyHtmlBefore,
            bodyContentEditable: state.body.getAttribute('contenteditable'),
        };

        state.body.setAttribute('contenteditable', 'false');
        caption.classList.add('is-editing-caption');
        caption.setAttribute('contenteditable', 'true');
        caption.setAttribute('role', 'textbox');
        caption.setAttribute('aria-label', placeholder);
        caption.setAttribute('aria-multiline', 'true');
        caption.setAttribute('spellcheck', 'true');
        caption.tabIndex = 0;
        caption.dataset.placeholder = placeholder;
        state.imageCaptionEditor.history = createFieldHistory(state, caption, controller);
        caption.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                finishImageCaptionEditing(state, false, true);
                return;
            }
            if (event.key === 'Enter') {
                event.preventDefault();
                event.stopPropagation();
                if (event.ctrlKey || event.metaKey) {
                    finishImageCaptionEditing(state, true, true);
                    return;
                }
                document.execCommand('insertText', false, '\n');
            }
        }, {signal: controller.signal});
        caption.addEventListener('paste', (event) => {
            event.preventDefault();
            document.execCommand('insertText', false, event.clipboardData?.getData('text/plain') || '');
        }, {signal: controller.signal});
        caption.addEventListener('blur', () => {
            window.setTimeout(() => {
                if (state.imageCaptionEditor?.caption === caption && document.activeElement !== caption) {
                    finishImageCaptionEditing(state, true, false);
                }
            }, 0);
        }, {signal: controller.signal});
        toolbar.addEventListener('pointerdown', (event) => {
            event.preventDefault();
        }, {signal: controller.signal});
        const commitButton = toolbar.querySelector('[data-caption-action="commit"]');
        if (commitButton instanceof HTMLButtonElement) {
            const shortcutLabel = editorPlatform === 'macos' ? '⌘↵' : 'Ctrl+↵';
            const shortcutAria = editorPlatform === 'macos' ? 'Meta+Enter' : 'Control+Enter';
            commitButton.title = `${commitButton.title} — ${shortcutLabel}`;
            commitButton.setAttribute('aria-keyshortcuts', shortcutAria);
        }
        toolbar.addEventListener('click', (event) => {
            const button = event.target instanceof Element ? event.target.closest('button') : null;
            if (!(button instanceof HTMLButtonElement)) {
                return;
            }
            if (button.dataset.captionAction === 'commit') {
                finishImageCaptionEditing(state, true, true);
                return;
            }
            if (button.dataset.captionAction === 'cancel') {
                finishImageCaptionEditing(state, false, true);
                return;
            }
            if (button.dataset.captionFont) {
                caption.dataset.captionFont = button.dataset.captionFont;
            }
            if (button.dataset.captionBackground) {
                caption.dataset.captionBackground = button.dataset.captionBackground;
            }
            toolbar.querySelectorAll('[data-caption-font]').forEach((fontButton) => {
                fontButton.setAttribute('aria-pressed', String(
                    fontButton.getAttribute('data-caption-font') === caption.dataset.captionFont,
                ));
            });
            toolbar.querySelectorAll('[data-caption-background]').forEach((backgroundButton) => {
                backgroundButton.setAttribute('aria-pressed', String(
                    backgroundButton.getAttribute('data-caption-background') === caption.dataset.captionBackground,
                ));
            });
            caption.focus();
        }, {signal: controller.signal});
        toolbar.querySelectorAll('[data-caption-font]').forEach((fontButton) => {
            fontButton.setAttribute('aria-pressed', String(
                fontButton.getAttribute('data-caption-font') === caption.dataset.captionFont,
            ));
        });
        toolbar.querySelectorAll('[data-caption-background]').forEach((backgroundButton) => {
            backgroundButton.setAttribute('aria-pressed', String(
                backgroundButton.getAttribute('data-caption-background') === caption.dataset.captionBackground,
            ));
        });
        window.requestAnimationFrame(() => {
            if (state.imageCaptionEditor?.caption === caption) {
                focusEdge(caption, true);
            }
        });
    }

    function editImageCaption(state) {
        const context = state.contextMenu;
        if (!context?.targetImage?.isConnected) {
            return;
        }

        const image = context.targetImage;
        const placeholder = context.imageCaptionButton.dataset.captionPlaceholder || 'Type a caption';
        closeContextMenu(state, false);
        beginImageCaptionEditing(state, image, placeholder);
    }

    function applyContextLink(state) {
        const context = state.contextMenu;
        if (!context) {
            return;
        }
        state.history?.before();
        const url = normalizeLinkUrl(context.linkInput.value);
        if (url === null) {
            context.linkError.textContent = editorConfig().invalidLink || 'Enter a safe link address.';
            context.linkError.hidden = false;
            context.linkInput.focus();
            return;
        }
        if (url === '') {
            removeContextLink(state);
            return;
        }

        if (context.targetImage instanceof HTMLImageElement && context.targetImage.isConnected) {
            const image = context.targetImage;
            detachContextMenu(state);
            setImageLink(state, image, url);
            markBodyChanged(state);
            state.body.focus();
            return;
        }

        const link = contextLink(context);
        const snapshot = detachContextMenu(state);
        if (!snapshot) {
            return;
        }
        if (link) {
            link.setAttribute('href', url);
            markBodyChanged(state);
            state.body.focus();
            return;
        }
        if (!selectRange(state, snapshot.range)) {
            return;
        }
        if (snapshot.range.collapsed) {
            const insertedLink = document.createElement('a');
            insertedLink.setAttribute('href', url);
            insertedLink.textContent = url;
            snapshot.range.insertNode(insertedLink);
            const afterLink = document.createRange();
            afterLink.setStartAfter(insertedLink);
            afterLink.collapse(true);
            selectRange(state, afterLink);
            markBodyChanged(state);
            return;
        }
        runFormattingCommand(state, 'createLink', url);
    }

    function removeContextLink(state) {
        const context = state.contextMenu;
        if (!context) {
            return;
        }
        state.history?.before();
        if (context.targetImage instanceof HTMLImageElement && context.targetImage.isConnected) {
            const image = context.targetImage;
            detachContextMenu(state);
            if (removeImageLink(state, image)) {
                markBodyChanged(state);
            }
            state.body.focus();
            return;
        }
        const link = contextLink(context);
        const snapshot = detachContextMenu(state);
        if (!snapshot) {
            return;
        }
        if (link) {
            const fragment = document.createDocumentFragment();
            while (link.firstChild) {
                fragment.append(link.firstChild);
            }
            link.replaceWith(fragment);
            markBodyChanged(state);
            state.body.focus();
            return;
        }
        if (selectRange(state, snapshot.range)) {
            runFormattingCommand(state, 'unlink');
        }
    }

    function chooseContextMedia(state) {
        const context = detachContextMenu(state);
        if (!context) {
            return;
        }
        const input = document.createElement('input');
        input.type = 'file';
        input.accept = 'image/*,audio/*,.mkv';
        input.multiple = true;
        input.addEventListener('change', () => {
            const files = Array.from(input.files || []);
            if (files.length > 0 && editorStates.get(state.card) === state) {
                insertMediaFiles(state, files, context.range);
            }
        }, {once: true});
        input.click();
    }

    function contextFormat(state, command, value = null) {
        const context = detachContextMenu(state);
        if (!context || !selectRange(state, context.range)) {
            return;
        }
        runFormattingCommand(state, command, value);
    }

    function textPortionsInRange(root, range) {
        const portions = [];
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
        let node;
        while ((node = walker.nextNode()) !== null) {
            if (node.parentElement?.closest('[data-post-html-source]')) continue;
            if (!range.intersectsNode(node)) {
                continue;
            }
            const start = node === range.startContainer ? range.startOffset : 0;
            const end = node === range.endContainer ? range.endOffset : node.data.length;
            if (start < end) {
                portions.push({node, start, end});
            }
        }
        return portions;
    }

    function inlineCodeAncestors(root, node) {
        const result = [];
        let element = node.parentElement;
        while (element && element !== root) {
            if (element instanceof HTMLElement && element.tagName === 'TT') {
                result.push(element);
            }
            element = element.parentElement;
        }
        return result;
    }

    function addInlineCode(state, portions) {
        const selectedPortions = new Array(portions.length);
        for (let index = portions.length - 1; index >= 0; index--) {
            const portion = portions[index];
            if (inlineCodeAncestors(state.body, portion.node).length > 0) {
                selectedPortions[index] = portion;
                continue;
            }

            let selectedText = portion.node;
            if (portion.end < selectedText.data.length) {
                selectedText.splitText(portion.end);
            }
            if (portion.start > 0) {
                selectedText = selectedText.splitText(portion.start);
            }
            const inlineCode = document.createElement('tt');
            selectedText.replaceWith(inlineCode);
            inlineCode.append(selectedText);
            selectedPortions[index] = {
                node: selectedText,
                start: 0,
                end: selectedText.data.length,
            };
        }

        mergeAdjacentInlineCode(state.body);
        markBodyChanged(state);
        const selectedRange = document.createRange();
        const first = selectedPortions[0];
        const last = selectedPortions[selectedPortions.length - 1];
        selectedRange.setStart(first.node, first.start);
        selectedRange.setEnd(last.node, last.end);
        selectRange(state, selectedRange);
    }

    function mergeAdjacentInlineCode(root) {
        root.querySelectorAll('tt').forEach((inlineCode) => {
            if (!inlineCode.parentNode) {
                return;
            }

            let next = inlineCode.nextSibling;
            while (next) {
                if (next.nodeType === Node.TEXT_NODE && next.data === '') {
                    const following = next.nextSibling;
                    next.remove();
                    next = following;
                    continue;
                }
                if (!(next instanceof HTMLElement) || next.tagName !== 'TT') {
                    break;
                }

                const following = next.nextSibling;
                while (next.firstChild) {
                    inlineCode.append(next.firstChild);
                }
                next.remove();
                next = following;
            }
        });
    }

    function inlineCodeBoundary(state, token, edge) {
        return state.body.querySelector(
            `[data-post-inline-code-boundary="${token}-${edge}"]`,
        );
    }

    function inlineFragmentHasContent(fragment) {
        return fragment.textContent !== ''
            || fragment.querySelector('br, img, audio, video, svg, math') !== null;
    }

    function splitInlineCodeAtSelection(state, inlineCode, token) {
        const startMarker = inlineCodeBoundary(state, token, 'start');
        const endMarker = inlineCodeBoundary(state, token, 'end');
        if (!startMarker || !endMarker || !inlineCode.isConnected) {
            return;
        }

        const selectionRange = document.createRange();
        selectionRange.setStartAfter(startMarker);
        selectionRange.setEndBefore(endMarker);
        if (!selectionRange.intersectsNode(inlineCode)) {
            return;
        }

        const startInside = inlineCode.contains(startMarker);
        const endInside = inlineCode.contains(endMarker);
        const replacement = document.createDocumentFragment();

        if (startInside) {
            const beforeRange = document.createRange();
            beforeRange.setStart(inlineCode, 0);
            beforeRange.setEndBefore(startMarker);
            const before = beforeRange.cloneContents();
            if (inlineFragmentHasContent(before)) {
                const beforeCode = inlineCode.cloneNode(false);
                beforeCode.append(before);
                replacement.append(beforeCode);
            }
        }

        const selectedCodeRange = document.createRange();
        selectedCodeRange.selectNodeContents(inlineCode);
        if (startInside) {
            selectedCodeRange.setStartBefore(startMarker);
        }
        if (endInside) {
            selectedCodeRange.setEndAfter(endMarker);
        }
        replacement.append(selectedCodeRange.cloneContents());

        if (endInside) {
            const afterRange = document.createRange();
            afterRange.setStartAfter(endMarker);
            afterRange.setEnd(inlineCode, inlineCode.childNodes.length);
            const after = afterRange.cloneContents();
            if (inlineFragmentHasContent(after)) {
                const afterCode = inlineCode.cloneNode(false);
                afterCode.append(after);
                replacement.append(afterCode);
            }
        }

        inlineCode.replaceWith(replacement);
    }

    function removeInlineCode(state, range, inlineCodes) {
        const token = String(++inlineCodeBoundarySequence);
        const startMarker = document.createElement('span');
        const endMarker = document.createElement('span');
        startMarker.dataset.postInlineCodeBoundary = `${token}-start`;
        endMarker.dataset.postInlineCodeBoundary = `${token}-end`;

        const startRange = range.cloneRange();
        const endRange = range.cloneRange();
        startRange.collapse(true);
        endRange.collapse(false);
        endRange.insertNode(endMarker);
        startRange.insertNode(startMarker);

        const elementDepth = (element) => {
            let depth = 0;
            for (let parent = element.parentElement; parent; parent = parent.parentElement) {
                depth++;
            }
            return depth;
        };
        inlineCodes.sort((left, right) => elementDepth(right) - elementDepth(left));

        try {
            inlineCodes.forEach((inlineCode) => {
                splitInlineCodeAtSelection(state, inlineCode, token);
            });

            const currentStart = inlineCodeBoundary(state, token, 'start');
            const currentEnd = inlineCodeBoundary(state, token, 'end');
            if (!currentStart || !currentEnd) {
                return;
            }
            const selectedRange = document.createRange();
            selectedRange.setStartAfter(currentStart);
            selectedRange.setEndBefore(currentEnd);
            currentStart.remove();
            currentEnd.remove();
            markBodyChanged(state);
            selectRange(state, selectedRange);
        } finally {
            state.body.querySelectorAll(
                `[data-post-inline-code-boundary^="${token}-"]`,
            ).forEach((marker) => marker.remove());
        }
    }

    function contextInlineCode(state) {
        const context = detachContextMenu(state);
        if (
            !context
            || context.range.collapsed
            || !selectRange(state, context.range)
        ) {
            return;
        }
        state.history?.before();

        const portions = textPortionsInRange(state.body, context.range);
        if (portions.length === 0) {
            return;
        }
        const ancestors = portions.map((portion) => (
            inlineCodeAncestors(state.body, portion.node)
        ));
        if (ancestors.every((items) => items.length > 0)) {
            removeInlineCode(
                state,
                context.range,
                Array.from(new Set(ancestors.flat())),
            );
            return;
        }
        addInlineCode(state, portions);
    }

    function selectWholeBody(state) {
        closeContextMenu(state, false);
        const range = document.createRange();
        range.selectNodeContents(state.body);
        selectRange(state, range);
    }

    function htmlForRange(range) {
        const container = document.createElement('div');
        container.append(range.cloneContents());
        window.RegisterEditorHtmlBlocks.strip(container);
        removeInlineCodeExitMarkers(container);
        clearAiChangeMarks(container);
        container.querySelectorAll('[data-register-audio-native]').forEach((audio) => {
            audio.removeAttribute('data-register-audio-native');
        });
        container.querySelectorAll('.post-editor-context-anchor').forEach((anchor) => anchor.remove());
        container.querySelectorAll('.post-media-caption-toolbar').forEach((toolbar) => toolbar.remove());
        return window.RegisterEditorHtmlBlocks.serialize(container);
    }

    function replaceRangeHtml(state, range, html) {
        if (!rangeIsInside(state.body, range)) {
            return null;
        }
        const fragment = range.createContextualFragment(html);
        window.RegisterEditorHtmlBlocks.strip(fragment);
        const insertedNodes = Array.from(fragment.childNodes);
        const lastNode = fragment.lastChild;
        range.deleteContents();
        range.insertNode(fragment);
        if (lastNode) {
            const after = document.createRange();
            after.setStartAfter(lastNode);
            after.collapse(true);
            selectRange(state, after);
        }
        prepareEditableMedia(state.body);
        state.htmlBlocks?.prepare();
        markBodyChanged(state);
        return insertedNodes;
    }

    async function runContextAi(state, action) {
        const context = state.contextMenu;
        if (!context) {
            return;
        }

        const usesSelection = context.selected && !['tags', 'title'].includes(action);
        const sourceRange = usesSelection ? context.range.cloneRange() : null;
        // Upload placeholders belong to live requests. Sending their HTML to AI
        // and then replacing it would detach those requests from the editor.
        // A selection outside the uploads can still be processed independently.
        if (
            state.mediaUploads.size > 0
            && Array.from(state.body.querySelectorAll('[data-post-history-upload]'))
                .some((pending) => !sourceRange || sourceRange.intersectsNode(pending))
        ) {
            closeContextMenu(state, false);
            showEditorStatus(state, editorConfig().aiMediaPending || 'Wait for images and audio to finish uploading.', true);
            return;
        }
        const source = sourceRange ? htmlForRange(sourceRange) : editableBodyHtml(state);
        const protectedSource = window.RegisterEditorHtmlBlocks.protectForAi(source);
        const sourceText = textFromHtml(protectedSource.prose);
        const wholeSource = editableBodyHtml(state);
        const targetValue = action === 'title' ? state.title.textContent
            : action === 'tags' ? state.tagEditor.snapshot() : null;
        closeContextMenu(state, false);
        if (source.trim() === '') {
            showEditorStatus(state, editorConfig().aiFailed || 'Unable to get a response from AI.', true);
            return;
        }

        state.aiController?.abort();
        const controller = new AbortController();
        state.aiController = controller;
        state.card.classList.add('is-ai-working');
        showAiFeedback(state, 'working', editorConfig().aiWorking || 'AI is processing the text…');

        const token = state.form.elements.namedItem('inplace_token');
        const data = new FormData();
        data.set('inplace_action', 'ai');
        data.set('inplace_token', token instanceof HTMLInputElement ? token.value : '');
        data.set('ai_action', action);
        data.set('title', state.title.textContent || '');
        data.set('text', protectedSource.text);

        try {
            const {response, data: payload} = await window.RegisterEditorRequest.requestJson(state.form.action, {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: controller.signal,
            }, {
                timeoutMs: editorConfig().saveTimeoutMs,
                timeoutMessage: editorConfig().aiTimeout || editorConfig().aiFailed,
                networkMessage: editorConfig().aiNetworkError || 'Unable to get a response from the site. Your text is unchanged; retry the AI request.',
            });

            if (
                !response.ok
                || !payload
                || payload.success !== true
                || payload.action !== 'ai'
                || payload.ai_action !== action
                || typeof payload.result !== 'string'
            ) {
                throw new Error(payload?.message || editorConfig().aiFailed || 'Unable to get a response from AI.');
            }
            if (editorStates.get(state.card) !== state || state.aiController !== controller) {
                return;
            }

            if (!['tags', 'title'].includes(action)) {
                const restored = protectedSource.restore(payload.result);
                if (restored === null) throw new Error(editorConfig().aiSourceChanged || 'The source text has changed.');
                payload.result = restored;
            }

            if ((action === 'title' && state.title.textContent !== targetValue)
                || (action === 'tags' && state.tagEditor.snapshot() !== targetValue)) {
                showEditorStatus(state, editorConfig().aiSourceChanged || 'The source text has changed.', true);
                return;
            }

            if (sourceRange) {
                if (!rangeIsInside(state.body, sourceRange) || htmlForRange(sourceRange) !== source) {
                    showEditorStatus(state, editorConfig().aiSourceChanged || 'The source text has changed.', true);
                    return;
                }
            } else if (editableBodyHtml(state) !== wholeSource) {
                showEditorStatus(state, editorConfig().aiSourceChanged || 'The source text has changed.', true);
                return;
            }

            if (payload.result === source && !['tags', 'title'].includes(action)) {
                showAiFeedback(
                    state, 'clean',
                    action === 'proofread'
                        ? (editorConfig().aiProofreadClean || 'No errors found.')
                        : (editorConfig().aiUnchanged || 'AI did not change the text.'),
                );
                return;
            }

            if (!['tags', 'title'].includes(action)) {
                // Removing a focused caption does not fire blur in every browser.
                // Restore body editing and flush caption history before replacing
                // any nodes, including when the reply only replaces a selection.
                finishImageCaptionEditing(state, true, false);
                finishInlineMediaCaptions(state);
                if (sourceRange && (!rangeIsInside(state.body, sourceRange) || htmlForRange(sourceRange) !== source)) {
                    showEditorStatus(state, editorConfig().aiSourceChanged || 'The source text has changed.', true);
                    return;
                }
                state.history?.before();
            }

            if (action === 'title') {
                const title = payload.result.replace(/\s+/gu, ' ').trim();
                if (title === '' || Array.from(title).length > 255) {
                    throw new Error(editorConfig().invalidContent || 'Invalid post content.');
                }
                state.titleHistory?.before();
                state.title.textContent = title;
                state.titleDirty = true;
                focusEdge(state.title, true);
                state.titleHistory?.record();
            } else if (action === 'tags') {
                if (!state.tagEditor.replace(payload.result)) {
                    throw new Error(editorConfig().invalidTags || 'Invalid post tags.');
                }
                state.tagsDirty = true;
                state.tagEditor.focus();
            } else if (sourceRange) {
                const insertedNodes = replaceRangeHtml(state, sourceRange, payload.result);
                if (insertedNodes === null) {
                    throw new Error(editorConfig().aiSourceChanged || 'The source text has changed.');
                }
                markAiChanges(insertedNodes, sourceText);
            } else {
                state.body.innerHTML = window.RegisterEditorHtmlBlocks.editableHtml(payload.result);
                prepareEditableMedia(state.body);
                state.htmlBlocks?.prepare();
                markBodyChanged(state);
                markAiChanges(Array.from(state.body.childNodes), sourceText);
                focusEdge(state.body, false);
            }

            clearError(state.form);
            showAiFeedback(state, 'applied', editorConfig().aiApplied || 'AI changes applied.');
            generateMissingImageAlts(state);
        } catch (error) {
            if (!(error instanceof DOMException && error.name === 'AbortError')) {
                showAiFeedback(state);
                showEditorStatus(
                    state,
                    error instanceof Error
                        ? error.message
                        : (editorConfig().aiFailed || 'Unable to get a response from AI.'),
                    true,
                );
            }
        } finally {
            if (state.aiController === controller) {
                state.aiController = null;
                state.card.classList.remove('is-ai-working');
                if (state.aiAltStatusPending === 0
                    && postAiFeedback.get(state.card)?.element.dataset.aiState === 'working') showAiFeedback(state);
            }
        }
    }

    function focusAfterHtmlBlock(state, block) {
        let paragraph = block.nextElementSibling;
        if (!(paragraph instanceof HTMLParagraphElement)) {
            paragraph = document.createElement('p');
            paragraph.append(document.createElement('br'));
            block.after(paragraph);
        }
        focusEdge(paragraph, false);
    }

    function insertHtmlBlock(state, source = '', suppliedRange = null) {
        finishImageCaptionEditing(state, true, false);
        state.history?.before();
        const range = prepareMediaInsertionRange(state.body, bodyRange(state, suppliedRange));
        const block = window.RegisterEditorHtmlBlocks.block(source);
        range.insertNode(block);
        focusAfterHtmlBlock(state, block);
        state.bodyDirty = true;
        state.htmlBlocks.prepare();
        state.history?.record();
        state.htmlBlocks.edit(block);
        return block;
    }

    function handleContextAction(state, action) {
        if (action === 'discard-changes' || action === 'save-draft') {
            closeContextMenu(state, false);
            if (action === 'discard-changes') requestCloseEditor(state.card, true);
            else if (state.floatingDate) submit(state.form, 'draft');
            return;
        }
        if (action === 'close-menu') {
            closeContextMenu(state, true);
            return;
        }
        if (action === 'html') {
            const context = detachContextMenu(state);
            insertHtmlBlock(state, '', context?.range);
            return;
        }
        const formats = {
            'bold': ['bold'],
            'italic': ['italic'],
            'strike': ['strikeThrough'],
            'clear-format': ['removeFormat'],
            'paragraph': ['formatBlock', 'p'],
            'h2': ['formatBlock', 'h2'],
            'h3': ['formatBlock', 'h3'],
            'h4': ['formatBlock', 'h4'],
            'quote': ['formatBlock', 'blockquote'],
            'code': ['formatBlock', 'pre'],
            'unordered-list': ['insertUnorderedList'],
            'ordered-list': ['insertOrderedList'],
            'divider': ['insertHorizontalRule'],
            'undo': ['undo'],
            'redo': ['redo'],
            'cut': ['cut'],
        };
        if (formats[action]) {
            const format = action === 'quote' && state.contextMenu?.blockStyle === 'quote'
                ? ['formatBlock', 'p']
                : formats[action];
            contextFormat(state, ...format);
            return;
        }
        if (action === 'inline-code') {
            contextInlineCode(state);
            return;
        }
        if (action === 'copy') {
            const context = detachContextMenu(state);
            if (context && selectRange(state, context.range)) {
                document.execCommand('copy');
            }
            return;
        }
        if (action === 'select-all') {
            selectWholeBody(state);
            return;
        }
        if (action === 'media') {
            chooseContextMedia(state);
            return;
        }
        if (action === 'open-link') {
            showLinkPanel(state);
            return;
        }
        if (action === 'link-back') {
            showContextMain(state);
            return;
        }
        if (action === 'apply-link') {
            applyContextLink(state);
            return;
        }
        if (action === 'remove-link') {
            removeContextLink(state);
            return;
        }
        if (action === 'edit-image-caption') {
            editImageCaption(state);
            return;
        }
        if (action === 'generate-image-alt') {
            const context = detachContextMenu(state);
            if (context?.targetImage instanceof HTMLImageElement) {
                queueImageAlt(state, context.targetImage, null, true);
            }
        }
    }

    function imageFileSize(image, retina = false) {
        if (image.naturalWidth <= 0 || image.naturalHeight <= 0) return null;
        const scale = retina ? 2 : 1;
        return {
            width: Math.max(1, Math.floor(image.naturalWidth / scale)),
            height: Math.max(1, Math.floor(image.naturalHeight / scale)),
        };
    }

    function imageAuthoredDimension(image, name) {
        const inline = image.style.getPropertyValue(name).trim();
        const value = inline.endsWith('px') ? Number(inline.slice(0, -2)) : Number(image.getAttribute(name));
        return Number.isFinite(value) && value > 0 ? value : 0;
    }

    function updateImageSizeControls(context) {
        const {targetImage: image, imageRetina, imageDimensions} = context;
        if (image.matches('.post-media-picture .post-media-image.post-media-vector')) {
            imageRetina.disabled = true;
            imageRetina.checked = false;
            imageDimensions.textContent = `${image.width} × ${image.height}`;
            return;
        }
        const full = imageFileSize(image);
        imageRetina.disabled = full === null;
        if (!full) {
            imageRetina.checked = false;
            imageDimensions.textContent = imageDimensions.dataset.unavailable || '';
            return;
        }
        const attributeWidth = imageAuthoredDimension(image, 'width');
        const attributeHeight = imageAuthoredDimension(image, 'height');
        const width = attributeWidth > 0 ? attributeWidth
            : attributeHeight > 0 ? Math.max(1, Math.round(full.width * attributeHeight / full.height)) : full.width;
        const height = attributeHeight > 0 ? attributeHeight : Math.max(1, Math.round(full.height * width / full.width));
        // Older HTML can use fractional halves or round odd pixel dimensions either way.
        imageRetina.checked = (full.width > 1 || full.height > 1)
            && Math.abs(width * 2 - full.width) <= 1
            && Math.abs(height * 2 - full.height) <= 1;
        imageDimensions.textContent = `${width} × ${height}`;
    }

    function applyImageRetina(state, context) {
        const image = context.targetImage;
        if (state.contextMenu !== context || !state.body.contains(image)) return;
        // Always use the file's dimensions, never halve already scaled attributes.
        const size = imageFileSize(image, context.imageRetina.checked);
        if (!size) return;
        state.history?.before();
        image.setAttribute('width', String(size.width));
        image.setAttribute('height', String(size.height));
        image.style.removeProperty('width');
        image.style.removeProperty('height');
        if (image.getAttribute('style') === '') image.removeAttribute('style');
        markBodyChanged(state);
        state.history?.record();
        updateImageSizeControls(context);
    }

    function openContextMenu(state, event = null, targetOverride = null, rangeOverride = null) {
        const template = editorTemplate('.post-editor-context-menu-template');
        if (!(template instanceof HTMLTemplateElement)) {
            return false;
        }
        const selection = window.getSelection();
        let range = rangeOverride instanceof Range
            ? rangeOverride.cloneRange()
            : (selection && selection.rangeCount > 0 ? selection.getRangeAt(0).cloneRange() : null);
        const selected = range instanceof Range
            && rangeIsInside(state.body, range)
            && !range.collapsed
            && range.toString().trim() !== '';
        const target = targetOverride instanceof Element
            ? targetOverride
            : (event?.target instanceof Element ? event.target : null);
        const image = target?.matches('img')
            ? target
            : target?.closest('[data-post-media-overlay], .post-picture, figure')?.querySelector('img');
        // A live text selection is the user's current editing target. Some
        // Chromium touch/drag paths still report the preceding image as the
        // contextmenu event target after selecting the paragraph below it.
        // Prefer the selection; a plain image click collapses it first.
        const targetImage = !selected
            && image instanceof HTMLImageElement
            && state.body.contains(image)
            ? image
            : null;
        finishImageCaptionEditing(state, true, false);
        closeContextMenu(state, false);

        if (targetImage) {
            range = document.createRange();
            range.selectNode(targetImage);
        } else if (!selected) {
            range = event
                ? bodyRangeFromPoint(state, event.clientX, event.clientY)
                : bodyRange(state, range);
        }
        if (!(range instanceof Range) || !rangeIsInside(state.body, range)) {
            range = bodyRange(state);
        }

        const point = contextMenuPoint(state, range, event, targetImage);
        const fragment = template.content.cloneNode(true);
        const menu = fragment.querySelector('.post-editor-context-menu');
        if (!(menu instanceof HTMLElement)) {
            return false;
        }
        const {anchor, viewport} = createContextMenuAnchor();
        menu.classList.toggle('is-image-menu', targetImage !== null);
        menu.classList.toggle('from-tools-button', Boolean(target?.closest('.post-edit-menu')));
        viewport.append(fragment);
        menu.querySelector('[data-context-action="save-draft"]')?.toggleAttribute('hidden', !state.floatingDate);
        menu.querySelectorAll('[data-context-selection-only]').forEach((element) => {
            element.hidden = targetImage !== null || !selected;
        });
        menu.querySelectorAll('[data-context-caret-only]').forEach((element) => {
            element.hidden = targetImage !== null || selected;
        });
        menu.querySelectorAll('[data-context-image-only]').forEach((element) => {
            element.hidden = targetImage === null;
        });
        if (state.isTag) {
            menu.querySelectorAll('[data-context-ai-action]').forEach(button => button.closest('section')?.remove());
            menu.querySelectorAll('[data-context-action="media"], [data-context-action="html"]').forEach(button => button.remove());
        }
        const blockStyle = targetImage === null ? contextBlockStyle(state.body, range) : null;
        applyContextBlockState(menu, blockStyle);
        applyShortcutHints(menu);

        const main = menu.querySelector('.post-editor-context-main');
        const linkPanel = menu.querySelector('.post-editor-link-panel');
        const linkInput = menu.querySelector('[data-context-link-input]');
        const linkError = menu.querySelector('.post-editor-link-error');
        const removeLink = menu.querySelector('[data-context-action="remove-link"]');
        const imagePanel = menu.querySelector('.post-editor-image-panel');
        const imageAltInput = menu.querySelector('[data-context-image-alt-input]');
        const imageRetina = menu.querySelector('[data-context-image-retina]');
        const imageDimensions = menu.querySelector('[data-context-image-dimensions]');
        const imageLinkButton = imagePanel?.querySelector('[data-context-action="open-link"]');
        const imageCaptionButton = imagePanel?.querySelector('[data-context-action="edit-image-caption"]');
        const imageAiAltButton = imagePanel?.querySelector('[data-context-action="generate-image-alt"]');
        if (
            !(main instanceof HTMLElement)
            || !(linkPanel instanceof HTMLElement)
            || !(linkInput instanceof HTMLInputElement)
            || !(linkError instanceof HTMLElement)
            || !(removeLink instanceof HTMLButtonElement)
            || !(imagePanel instanceof HTMLElement)
            || !(imageAltInput instanceof HTMLTextAreaElement)
            || !(imageRetina instanceof HTMLInputElement)
            || !(imageDimensions instanceof HTMLOutputElement)
            || !(imageLinkButton instanceof HTMLButtonElement)
            || !(imageCaptionButton instanceof HTMLButtonElement)
        ) {
            anchor.remove();
            return false;
        }

        const targetLink = targetImage ? imageTargetLink(state, targetImage) : target?.closest('a');
        main.hidden = targetImage !== null;
        linkPanel.hidden = true;
        imagePanel.hidden = targetImage === null;
        if (targetImage) {
            const targetImageLink = imageTargetLink(state, targetImage);
            imageAltInput.value = targetImage.getAttribute('alt') || '';
            imageLinkButton.classList.toggle('is-active', targetImageLink !== null);
            imageLinkButton.setAttribute('aria-pressed', String(targetImageLink !== null));
            imageCaptionButton.classList.toggle('is-active', imageCaptionText(state, targetImage).trim() !== '');
            if (imageAiAltButton instanceof HTMLButtonElement) {
                const aiAltState = state.aiAltImages.get(targetImage);
                imageAiAltButton.disabled = Boolean(
                    aiAltState && !aiAltState.cancelled,
                );
            }
        }
        state.contextMenu = {
            anchor,
            viewport,
            point,
            menu,
            main,
            linkPanel,
            linkInput,
            linkError,
            removeLink,
            imagePanel,
            imageAltInput,
            imageRetina,
            imageDimensions,
            imageLinkButton,
            imageCaptionButton,
            imageAiAltButton,
            range,
            selected,
            blockStyle,
            targetImage,
            targetLink: targetLink instanceof HTMLAnchorElement && state.body.contains(targetLink)
                ? targetLink
                : null,
        };
        state.card.querySelector('.post-edit-menu')?.setAttribute('aria-expanded', 'true');

        if (targetImage) {
            const context = state.contextMenu;
            updateImageSizeControls(context);
            context.imageEvents = new AbortController();
            targetImage.addEventListener('load', () => updateImageSizeControls(context), {signal: context.imageEvents.signal});
            targetImage.addEventListener('error', () => updateImageSizeControls(context), {signal: context.imageEvents.signal});
            imageRetina.addEventListener('change', () => applyImageRetina(state, context));
            if (window.ResizeObserver) {
                context.imageResizeObserver = new ResizeObserver(() => positionContextMenu(context));
                context.imageResizeObserver.observe(menu);
            }
            imageAltInput.addEventListener('input', () => {
                cancelImageAlt(state, targetImage);
                targetImage.setAttribute('alt', imageAltInput.value);
                markBodyChanged(state);
            });
        }

        menu.addEventListener('pointerdown', (pointerEvent) => {
            if (
                pointerEvent.pointerType === 'mouse'
                && !(pointerEvent.target instanceof HTMLInputElement)
                && !(pointerEvent.target instanceof HTMLTextAreaElement)
            ) {
                pointerEvent.preventDefault();
            }
        });
        menu.addEventListener('contextmenu', (contextEvent) => {
            contextEvent.preventDefault();
            contextEvent.stopPropagation();
        });
        menu.addEventListener('click', (clickEvent) => {
            const button = clickEvent.target instanceof Element
                ? clickEvent.target.closest('button')
                : null;
            if (!(button instanceof HTMLButtonElement) || button.disabled) {
                return;
            }
            const aiAction = button.dataset.contextAiAction;
            if (aiAction) {
                runContextAi(state, aiAction);
                return;
            }
            const action = button.dataset.contextAction;
            if (action) {
                handleContextAction(state, action);
            }
        });
        menu.addEventListener('keydown', (keyEvent) => {
            if (handleEditingSaveShortcut(keyEvent, state)) {
                keyEvent.stopPropagation();
                return;
            }
            if (keyEvent.key === 'Escape') {
                keyEvent.preventDefault();
                keyEvent.stopPropagation();
                if (!linkPanel.hidden) {
                    showContextMain(state);
                } else {
                    closeContextMenu(state, targetImage === null);
                }
                return;
            }
            if (keyEvent.target === linkInput && keyEvent.key === 'Enter') {
                keyEvent.preventDefault();
                keyEvent.stopPropagation();
                applyContextLink(state);
                return;
            }
            if (keyEvent.target === imageAltInput && keyEvent.key === 'Enter' && !keyEvent.shiftKey && !keyEvent.isComposing) {
                keyEvent.preventDefault();
                keyEvent.stopPropagation();
                closeContextMenu(state, false);
                state.body.focus();
                return;
            }
            if (keyEvent.target instanceof HTMLInputElement || keyEvent.target instanceof HTMLTextAreaElement) {
                return;
            }
            if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(keyEvent.key)) {
                return;
            }
            const buttons = visibleContextButtons(menu);
            if (buttons.length === 0) {
                return;
            }
            keyEvent.preventDefault();
            keyEvent.stopPropagation();
            const current = buttons.indexOf(document.activeElement);
            let next = 0;
            if (keyEvent.key === 'End') {
                next = buttons.length - 1;
            } else if (keyEvent.key === 'ArrowUp') {
                next = current <= 0 ? buttons.length - 1 : current - 1;
            } else if (keyEvent.key === 'ArrowDown') {
                next = current < 0 || current === buttons.length - 1 ? 0 : current + 1;
            }
            buttons[next].focus();
        });

        positionContextMenu(state.contextMenu);
        if (targetImage) {
            imageLinkButton.focus({preventScroll: true});
        } else {
            visibleContextButtons(main)[0]?.focus({preventScroll: true});
        }
        return true;
    }

    function handleEditingSaveShortcut(event, state) {
        const modifier = event.ctrlKey || event.metaKey;
        const key = String(event.key || '').toLowerCase();
        if (!modifier || event.altKey || (event.code !== 'KeyS' && key !== 's')) {
            return false;
        }
        event.preventDefault();
        submit(state.form);
        return true;
    }

    function handleEditingShortcut(event, state) {
        if (handleEditingSaveShortcut(event, state)) {
            return true;
        }
        // Caption sessions handle their own typing history until commit adds
        // a single operation to the post's history.
        if (event.target instanceof Element && event.target.closest('.is-editing-caption, .is-editing-inline-caption, .post-html-block-code')) {
            return false;
        }
        if (event.isComposing) {
            return false;
        }

        if ((event.key === 'Backspace' || event.key === 'Delete') && !event.shiftKey
            && deleteWholeBody(state, event, event.key === 'Backspace' ? 'deleteContentBackward' : 'deleteContentForward')) {
            return true;
        }

        const modifier = event.ctrlKey || event.metaKey;
        const matchesKey = (code, key) => event.code === code || event.key.toLowerCase() === key;

        if (event.target instanceof Element && event.target.closest('.post-editor-context-menu')) {
            return false;
        }

        if (
            state.body.contains(event.target)
            && (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10'))
        ) {
            event.preventDefault();
            openContextMenu(
                state,
                null,
                event.target instanceof Element ? event.target : null,
            );
            return true;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            requestCloseEditor(state.card, true);
            return true;
        }

        if (state.title.contains(event.target) && event.key === 'Enter') {
            event.preventDefault();
            focusEdge(state.body, false);
            return true;
        }

        if (state.body.contains(event.target) && (moveIntoInlineCode(event, state)
            || moveBeforeInlineCode(event, state) || moveAfterInlineCode(event, state))) {
            return true;
        }

        // WebKit can report Shift+Enter as insertParagraph. Preserve the
        // heading or code block before the native command splits it in two.
        if (event.key === 'Enter' && event.shiftKey && !modifier && !event.altKey && event.target === state.body) {
            replaceBlockSelection(event, state, true);
            if (event.defaultPrevented) return true;
        }
        if (state.body.contains(event.target) && exitStyledBlockOnEnter(event, state)) {
            return true;
        }

        if (!state.body.contains(event.target) || !modifier) {
            return false;
        }

        if (!event.shiftKey && !event.altKey && matchesKey('KeyA', 'a')) {
            event.preventDefault();
            selectWholeBody(state);
            return true;
        }

        let command = null;
        let value = null;
        if (!event.shiftKey && !event.altKey && matchesKey('KeyZ', 'z')) {
            command = 'undo';
        } else if (
            !event.altKey
            && (
                (editorPlatform === 'windows' && !event.shiftKey && matchesKey('KeyY', 'y'))
                || (editorPlatform !== 'windows' && event.shiftKey && matchesKey('KeyZ', 'z'))
            )
        ) {
            command = 'redo';
        } else if (!event.shiftKey && !event.altKey && matchesKey('KeyB', 'b')) {
            command = 'bold';
        } else if (!event.shiftKey && !event.altKey && matchesKey('KeyI', 'i')) {
            command = 'italic';
        } else if (event.shiftKey && !event.altKey && matchesKey('KeyX', 'x')) {
            command = 'strikeThrough';
        } else if (event.shiftKey && !event.altKey && matchesKey('Digit7', '7')) {
            command = 'insertOrderedList';
        } else if (event.shiftKey && !event.altKey && matchesKey('Digit8', '8')) {
            command = 'insertUnorderedList';
        } else if (event.shiftKey && !event.altKey && matchesKey('Digit9', '9')) {
            command = 'formatBlock';
            const selection = window.getSelection();
            const range = selection && selection.rangeCount > 0 ? selection.getRangeAt(0) : null;
            value = range && contextBlockStyle(state.body, range) === 'quote' ? 'p' : 'blockquote';
        } else if (event.altKey && !event.shiftKey && ['Digit2', 'Digit3', 'Digit4'].includes(event.code)) {
            command = 'formatBlock';
            value = 'h' + event.code.slice(-1);
        } else if (!event.shiftKey && !event.altKey && matchesKey('KeyK', 'k')) {
            event.preventDefault();
            if (openContextMenu(state)) {
                showLinkPanel(state);
            }
            return true;
        }

        if (!command) {
            return false;
        }
        event.preventDefault();
        runFormattingCommand(state, command, value);
        return true;
    }

    document.addEventListener('dragstart', (event) => {
        clearMediaDrag();
        const state = bodyDropState(event.target);
        if (!state || !(event.target instanceof HTMLImageElement) || !event.dataTransfer) return;
        if (state.submitting) {
            event.preventDefault();
            return;
        }
        finishInlineMediaCaptions(state);
        finishImageCaptionEditing(state, true, false);
        let media = event.target;
        for (let parent = media.parentElement; parent && parent !== state.body; parent = parent.parentElement) {
            if (parent.matches('a, picture, figure, .post-picture, .post-media-picture, .post-media-overlay, .post-proportional-wrapper')) {
                media = parent;
            }
        }
        activeMediaDrag = {state, media};
        event.dataTransfer.setData(mediaDragType, 'move');
        event.dataTransfer.effectAllowed = 'move';
    }, false);

    document.addEventListener('dragend', clearMediaDrag, false);

    document.addEventListener('dragenter', (event) => {
        const state = bodyDropState(event.target);
        if (state && (isEditorMediaDrag(event.dataTransfer)
            ? activeMediaDrag?.state === state : transferHasFiles(event.dataTransfer))) {
            state.body.classList.add('is-media-dragover');
        }
    }, false);

    document.addEventListener('dragover', (event) => {
        const state = bodyDropState(event.target);
        if (isEditorMediaDrag(event.dataTransfer)) {
            event.preventDefault();
            event.stopPropagation();
            const allowed = state && activeMediaDrag?.state === state && !state.submitting;
            event.dataTransfer.dropEffect = allowed ? 'move' : 'none';
            if (allowed) state.body.classList.add('is-media-dragover');
            return;
        }
        if (!state || !transferHasFiles(event.dataTransfer)) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        event.dataTransfer.dropEffect = 'copy';
        state.body.classList.add('is-media-dragover');
    }, false);

    document.addEventListener('dragleave', (event) => {
        const state = bodyDropState(event.target);
        if (!state) {
            return;
        }
        const relatedTarget = event.relatedTarget;
        if (!(relatedTarget instanceof Node) || !state.body.contains(relatedTarget)) {
            state.body.classList.remove('is-media-dragover');
        }
    }, false);

    document.addEventListener('drop', (event) => {
        const state = bodyDropState(event.target);
        if (isEditorMediaDrag(event.dataTransfer)) {
            event.preventDefault();
            event.stopPropagation();
            const drag = activeMediaDrag;
            clearMediaDrag();
            if (state && drag?.state === state && !state.submitting) {
                moveDraggedMedia(state, drag.media, bodyRangeFromPoint(state, event.clientX, event.clientY));
            }
            return;
        }
        if (!state || !transferHasFiles(event.dataTransfer)) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        state.body.classList.remove('is-media-dragover');
        if (state.isTag) return;
        insertMediaFiles(
            state,
            Array.from(event.dataTransfer.files || []),
            bodyRangeFromPoint(state, event.clientX, event.clientY),
        );
    }, false);

    document.addEventListener('contextmenu', (event) => {
        if (event.shiftKey) {
            return;
        }
        const target = event.target instanceof Element ? event.target : null;
        // Plain-text captions keep the native clipboard menu and their own
        // editing session. Focusing the post menu would commit the caption and
        // invalidate its selection before Copy or Cut can use it.
        if (target?.closest('.post-editor-context-menu, .is-editing-caption, .is-editing-inline-caption')) {
            return;
        }
        const card = cardFor(target);
        const state = card ? editorStates.get(card) : null;
        if (!state || !state.body.contains(target)) {
            return;
        }
        event.preventDefault();
        openContextMenu(state, event);
    }, false);

    document.addEventListener('pointerdown', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const clickedCard = cardFor(target);
        const clickedEditorState = clickedCard ? editorStates.get(clickedCard) : null;
        if (clickedEditorState && target?.closest('.post-edit-menu')) {
            // Snapshot before native button focus can clear a touch selection.
            // Do not cancel pointerdown: WebKit would suppress the tap's click.
            const selection = window.getSelection();
            const range = selection?.rangeCount ? selection.getRangeAt(0) : null;
            clickedEditorState.menuButtonRange = range && rangeIsInside(clickedEditorState.body, range)
                ? range.cloneRange()
                : null;
            return;
        }
        document.querySelectorAll('.post-card.is-editing').forEach((card) => {
            const state = editorStates.get(card);
            if (state) state.menuButtonRange = null;
            state?.mediaCaptionEditors.forEach((_controller, caption) => {
                if (!caption.contains(target)) {
                    finishInlineMediaCaption(state, caption, false);
                }
            });
            const caption = state?.imageCaptionEditor?.caption;
            const toolbar = state?.imageCaptionEditor?.toolbar;
            if (state && caption && toolbar && !caption.contains(target) && !toolbar.contains(target)) {
                finishImageCaptionEditing(state, true, false);
            }
        });
        if (clickedEditorState) {
            moveFromMediaSideClick(event, clickedEditorState);
        }
    }, true);

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const create = target?.closest('.post-create-start');
        if (!create) {
            return;
        }
        event.preventDefault();
        beginCreate(create);
    }, true);

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const card = cardFor(target);
        if (target instanceof HTMLDialogElement && target.matches('.post-delete-confirmation')) {
            const bounds = target.getBoundingClientRect();
            const clickedBackdrop = event.clientX < bounds.left
                || event.clientX > bounds.right
                || event.clientY < bounds.top
                || event.clientY > bounds.bottom;
            if (clickedBackdrop && card) {
                event.preventDefault();
                closeConfirmation(card, true);
            }
            return;
        }
        const inlineCaption = target?.closest('.is-inline-caption-entry');
        const inlineCaptionState = card ? editorStates.get(card) : null;
        if (
            inlineCaption instanceof HTMLElement
            && inlineCaptionState
            && inlineCaptionState.body.contains(inlineCaption)
        ) {
            event.preventDefault();
            beginInlineMediaCaption(inlineCaptionState, inlineCaption);
            focusInlineMediaCaption(inlineCaptionState, inlineCaption);
            return;
        }
        const toolsToggle = target?.closest('.post-tools-menu-toggle');
        const editorMenu = target?.closest('.post-edit-menu');
        if (editorMenu && inlineCaptionState) {
            event.preventDefault();
            const range = inlineCaptionState.menuButtonRange;
            inlineCaptionState.menuButtonRange = null;
            if (inlineCaptionState.contextMenu) {
                closeContextMenu(inlineCaptionState, true);
            } else {
                openContextMenu(inlineCaptionState, null, editorMenu, range);
            }
            return;
        }
        if (toolsToggle) {
            const tools = toolsToggle.closest('.post-inplace-tools');
            if (tools instanceof HTMLElement) {
                const opening = !tools.classList.contains('is-menu-open');
                closeOtherPostToolsMenus(tools);
                tools.classList.toggle('is-menu-open', opening);
                toolsToggle.setAttribute('aria-expanded', String(opening));
                event.preventDefault();
            }
            return;
        }
        document.querySelectorAll('.post-inplace-tools.is-menu-open').forEach((tools) => {
            if (!(target instanceof Node) || !tools.contains(target)) {
                closePostToolsMenu(tools, false);
            }
        });
        document.querySelectorAll('.post-card.is-editing').forEach((editingCard) => {
            const editingState = editorStates.get(editingCard);
            if (editingState?.contextMenu && !editingState.contextMenu.menu.contains(target)) {
                closeContextMenu(editingState, false);
            }
        });
        if (card?.classList.contains('is-editing')) {
            const state = editorStates.get(card);
            if (state && moveToInlineCodeBoundaryClick(event, state)) return;
            const editableLink = target?.closest('a');
            if (editableLink && (
                card.querySelector('[data-post-inplace-title]')?.contains(editableLink)
                || card.querySelector('[data-post-inplace-body]')?.contains(editableLink)
                || card.querySelector('[data-post-inplace-tags-values]')?.contains(editableLink)
            )) {
                event.preventDefault();
            }
        }

        const edit = target?.closest('.post-edit-start');
        if (edit && beginEdit(edit)) {
            event.preventDefault();
            return;
        }

        const dateButton = target?.closest('.post-inplace-date-button');
        if (dateButton) {
            const dateCard = cardFor(dateButton);
            const state = dateCard ? editorStates.get(dateCard) : null;
            if (state) {
                event.preventDefault();
                state.dateInput.focus({preventScroll: true});
                try {
                    state.dateInput.showPicker();
                } catch (_error) {
                    state.dateInput.focus({preventScroll: true});
                    state.dateInput.click();
                }
            }
            return;
        }

        const dateNow = target?.closest('.post-inplace-date-now');
        if (dateNow) {
            const state = editorStates.get(cardFor(dateNow));
            if (state?.floatingDate) {
                state.autoDate = true;
                state.dateDirty = true;
                updateDateClock(state);
                state.card.dispatchEvent(new Event('change', {bubbles: true}));
            }
            return;
        }

        const editSave = target?.closest('.post-edit-save');
        if (editSave) {
            const editCard = cardFor(editSave);
            const state = editCard ? editorStates.get(editCard) : null;
            if (state) {
                submit(state.form);
            }
            return;
        }

        const draftSave = target?.closest('.post-edit-draft');
        if (draftSave) {
            const state = editorStates.get(cardFor(draftSave));
            if (state?.floatingDate) submit(state.form, 'draft');
            return;
        }

        const editCancel = target?.closest('.post-edit-cancel');
        if (editCancel) {
            const editCard = cardFor(editCancel);
            if (editCard) {
                requestCloseEditor(editCard, true);
            }
            return;
        }

        const deleteStart = target?.closest('.post-delete-start');
        if (deleteStart) {
            beginDelete(deleteStart);
            return;
        }

        const deleteCancel = target?.closest('.post-delete-cancel');
        if (deleteCancel) {
            const deleteCard = cardFor(deleteCancel);
            if (deleteCard) {
                closeConfirmation(deleteCard, true);
            }
        }
    }, false);

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        if (!form.matches('.post-inplace-edit-form, .post-inplace-delete-form')) {
            return;
        }
        event.preventDefault();
        submit(form);
    }, false);

    document.addEventListener('cancel', (event) => {
        const confirmation = event.target;
        if (!(confirmation instanceof HTMLDialogElement) || !confirmation.matches('.post-delete-confirmation')) {
            return;
        }
        const card = cardFor(confirmation);
        if (!card) {
            return;
        }
        event.preventDefault();
        closeConfirmation(card, true);
    }, true);

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            const tools = document.querySelector('.post-inplace-tools.is-menu-open');
            if (tools instanceof HTMLElement) {
                event.preventDefault();
                closePostToolsMenu(tools, true);
                return;
            }
        }
        const createModifier = editorPlatform === 'macos'
            ? event.metaKey && !event.ctrlKey
            : event.ctrlKey && !event.metaKey;
        if (
            !event.isComposing
            && !event.repeat
            && createModifier
            && event.altKey
            && !event.shiftKey
            && event.code === 'KeyN'
        ) {
            const editingCard = document.querySelector('.post-card.is-editing');
            const createButton = Array.from(document.querySelectorAll('.post-create-start'))
                .find((button) => button.getClientRects().length > 0);
            if (!editingCard && createButton instanceof HTMLButtonElement) {
                event.preventDefault();
                beginCreate(createButton);
                return;
            }
            if (editingCard?.hasAttribute('data-post-creating')) {
                event.preventDefault();
                editorStates.get(editingCard)?.title.focus();
                return;
            }
        }

        const card = cardFor(event.target);
        const state = card ? editorStates.get(card) : null;
        const inlineCaption = event.target instanceof Element
            ? event.target.closest('.is-inline-caption-entry')
            : null;
        if (
            state
            && inlineCaption instanceof HTMLElement
            && (event.key === 'Enter' || event.key === ' ')
        ) {
            event.preventDefault();
            beginInlineMediaCaption(state, inlineCaption);
            focusInlineMediaCaption(state, inlineCaption);
            return;
        }
        if (state && keepCaretInTrailingEmptyParagraph(event, state)) {
            return;
        }
        if (state && moveFromBodyMediaBoundary(event, state)) {
            return;
        }
        if (state && handleEditingShortcut(event, state)) {
            return;
        }

        if (event.key !== 'Escape' || !card?.classList.contains('is-confirming')) {
            return;
        }
        event.preventDefault();
        closeConfirmation(card, true);
    }, false);

    document.addEventListener('copy', copyEditorBlocks, false);
    document.addEventListener('cut', copyEditorBlocks, false);
    document.addEventListener('paste', pasteEditorBlocks, false);
    document.addEventListener('paste', pasteMediaFiles, false);

    document.addEventListener('paste', pasteMultilineText, false);

    document.addEventListener('paste', (event) => {
        if (event.defaultPrevented) {
            return;
        }
        const target = event.target instanceof Element ? event.target : null;
        const title = target?.closest('[data-post-inplace-title][contenteditable="true"]');
        if (!title) {
            return;
        }
        event.preventDefault();
        const clipboardText = event.clipboardData?.getData('text/plain') || '';
        const text = clipboardText.replace(/\s+/gu, ' ');
        document.execCommand('insertText', false, text);
    }, false);

    document.addEventListener('beforeinput', (event) => {
        const state = editorStates.get(cardFor(event.target));
        if (!state?.body.contains(event.target) || state.imageCaptionEditor || state.mediaCaptionEditors.size > 0) return;
        if (event.inputType === 'historyUndo' || event.inputType === 'historyRedo') {
            if (!state.history) return;
            event.preventDefault();
            state.history[event.inputType === 'historyUndo' ? 'undo' : 'redo']();
        } else {
            if (!event.isComposing && /^deleteContent/u.test(event.inputType)
                && deleteWholeBody(state, event, event.inputType)) return;
            if (/^(insert|delete)/u.test(event.inputType)) protectSelectedMediaBoundary(state.body);
            state.history?.before(event.inputType);
            if (event.cancelable && !event.isComposing && /^delete/u.test(event.inputType)) {
                protectSelectionDeletion(event, state);
            } else {
                replaceBlockSelection(event, state);
            }
        }
    }, false);

    document.addEventListener('beforeinput', moveInsertionBeforeMediaBoundary, false);

    document.addEventListener('beforeinput', (event) => {
        const state = editorStates.get(cardFor(event.target));
        if (!state || event.target !== state.body || event.defaultPrevented || event.isComposing
            || event.inputType !== 'insertText' || typeof event.data !== 'string' || event.data === '') return;
        const selection = window.getSelection();
        const range = selection?.rangeCount === 1 ? selection.getRangeAt(0) : null;
        const marker = range && inlineCodeBoundaryMarkerAtRange(state.body, range);
        if (!marker) return;
        // WebKit can retain the adjacent TT as its cached native input target,
        // especially in a body mixing block and bare inline nodes. Insert the
        // first character at the actual outside-code Range, never in the chip.
        event.preventDefault();
        const offset = range.startOffset;
        const existing = range.startContainer.nodeType === Node.TEXT_NODE;
        // Like native typing at a trailing edge, keep the first space visible.
        // A plain collapsible space can be discarded by the next native key.
        const data = event.data === ' ' && isInlineCodeElement(marker.previousSibling) ? '\u00a0' : event.data;
        const text = existing ? range.startContainer : document.createTextNode(data);
        if (existing) text.insertData(offset, data);
        else range.insertNode(text);
        const caret = document.createRange();
        caret.setStart(text, existing ? offset + data.length : text.data.length);
        caret.collapse(true);
        selectRange(state, caret);
        state.body.dispatchEvent(new InputEvent('input', {bubbles: true,
            inputType: event.inputType, data: event.data}));
    }, false);

    document.addEventListener('beforeinput', collapseEmptyParagraphBesideMedia, false);

    document.addEventListener('beforeinput', protectMediaParagraphDeletion, false);

    document.addEventListener('beforeinput', expandCollapsedBoundaryParagraph, false);

    document.addEventListener('input', (event) => {
        const card = cardFor(event.target);
        const state = card ? editorStates.get(card) : null;
        if (!state) {
            return;
        }
        if (state.title.contains(event.target)) {
            state.titleDirty = true;
        }
        if (state.body.contains(event.target)) {
            state.bodyDirty = true;
            clearAiChangeMarks(state.body);
            if (event.inputType === 'insertParagraph' || event.inputType === 'insertLineBreak') normalizeListBreaks(state.body);
            if (normalizeMediaBodyStructure(state.body)) prepareInlineMediaCaptionEntries(state.body);
            state.htmlBlocks?.prepare();
            state.body.querySelectorAll('p.post-editor-collapsed-boundary-paragraph').forEach((paragraph) => {
                if (!editorBoundaryParagraphIsEmpty(paragraph)) {
                    paragraph.classList.remove('post-editor-collapsed-boundary-paragraph');
                }
            });
            collapseEmptyLeadingParagraphAfterDelete(event, state.body);
            state.history?.record(event.inputType);
        }
        if (event.target === state.dateInput) {
            // Firefox can emit input when committing an unchanged picker value.
            if (state.autoDate && state.dateInput.value === state.lastClockValue) return;
            state.dateDirty = true;
            state.autoDate = false;
            updateDatePreview(state);
            updateDateClock(state);
        }
        clearError(card.querySelector(':scope > .post-inplace-edit-form'));
        clearStatus(card);
        syncBoundaryCaret();
    }, false);

    document.addEventListener('selectionchange', syncBoundaryCaret, false);
    document.addEventListener('focusin', (event) => {
        document.querySelectorAll('.post-inplace-tools.is-menu-open').forEach((tools) => {
            if (!(event.target instanceof Node) || !tools.contains(event.target)) {
                closePostToolsMenu(tools, false);
            }
        });
    }, false);
    document.addEventListener('focusin', syncBoundaryCaret, false);
    document.addEventListener('focusout', () => window.setTimeout(syncBoundaryCaret, 0), false);

    window.visualViewport?.addEventListener('resize', fitMobileEditorViewport);
    window.visualViewport?.addEventListener('scroll', fitMobileEditorViewport);
    window.addEventListener('resize', () => {
        fitMobileEditorViewport();
        document.querySelectorAll('.post-card.is-editing').forEach((card) => {
            const state = editorStates.get(card);
            if (state?.contextMenu) {
                // Mobile keyboards and rotation resize the viewport. Keep
                // the tools open and inside the new available space.
                positionContextMenu(state.contextMenu);
            }
        });
        syncBoundaryCaret();
    }, false);

    window.addEventListener('beforeunload', (event) => {
        document.querySelectorAll('.post-card.is-editing').forEach((card) => {
            const state = editorStates.get(card);
            if (state && editorHasUnsavedChanges(state) && !state.recovery?.persist()) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
    });

    window.addEventListener('pagehide', (event) => {
        recoverySessions.forEach(state => state.recovery?.persist());
        if (event.persisted) {
            return;
        }
        document.querySelectorAll('.post-card.is-editing').forEach((card) => {
            const state = editorStates.get(card);
            if (state) {
                if (!state.recovery?.hasStored()) releasePendingMedia(state);
            }
        });
    }, false);

    document.addEventListener('register:fragment-updated', (event) => {
        applyShortcutHints(event.detail?.root || document);
        openEditorFromUrl();
        refreshPostRecoveryOffers();
    }, false);

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') recoverySessions.forEach(state => state.recovery?.persist());
    });
    document.addEventListener('register:navigation-will-update', () => {
        recoverySessions.forEach(state => {
            closePublicationConfirmation(state, false, false);
            if (state.recovery?.stop()) state.uploadedMediaIds.clear();
        });
    });
    document.addEventListener('register:navigation-requested', event => {
        document.querySelectorAll('.post-card.is-editing').forEach(card => {
            const state = editorStates.get(card);
            if (state?.isTag && editorHasUnsavedChanges(state)) {
                event.preventDefault();
                requestCloseEditor(card, false);
            } else if (state && editorHasUnsavedChanges(state) && !state.recovery?.persist()) {
                showEditorStatus(state, editorConfig().recoveryUnavailable || 'Unable to save a local copy. Keep this tab open.', true);
                event.preventDefault();
            }
        });
    });
    window.addEventListener('storage', () => refreshPostRecoveryOffers());

    function openEditorFromUrl() {
        if (!window.location?.href) {
            return;
        }
        const url = new URL(window.location.href);
        const action = url.searchParams.get('editor');
        if (action !== 'new' && action !== 'edit') {
            return;
        }
        const button = document.querySelector(action === 'new'
            ? '.post-create-start'
            : '.post-card.is-manageable .post-edit-start');
        if (!button || button.disabled || button.hidden) {
            return;
        }
        // Consume the one-shot request before opening the existing editor.
        // Reload and history navigation must never start a second creation.
        // Keep the original query spelling: some installations route posts
        // through a prefix such as index.php?/post, not through rewrite rules.
        url.search = url.search.slice(1).split('&').filter((part) => {
            try {
                return decodeURIComponent(part.split('=', 1)[0].replace(/\+/gu, ' ')) !== 'editor';
            } catch (_error) {
                return true;
            }
        }).join('&');
        window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
        button.click();
    }

    applyShortcutHints(document);
    openEditorFromUrl();
    refreshPostRecoveryOffers();
})();
