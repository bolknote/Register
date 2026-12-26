(() => {
    'use strict';
    const drafts = new Map();
    const prefix = 'register_comment_draft:';
    const intentKey = 'register_comment_send';
    let lastSavedAt = 0;
    const path = form => { const url = new URL(form.action, location.href); return url.pathname + url.search; };
    const source = form => form.querySelector('.comment-editor-source');
    const value = (form, selector) => form.querySelector(selector)?.value || '';
    const authenticated = form => !!form.querySelector('.comment-authenticated-identity');
    const nonce = () => crypto.randomUUID?.()
        || Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
    const deferredForms = new WeakSet();
    const pendingDeferred = new WeakSet();
    const deferredReplies = new WeakMap();
    const observedDeferred = new Set();
    const deferredObserver = typeof IntersectionObserver === 'function'
        ? new IntersectionObserver(entries => {
            for (const entry of entries) {
                if (entry.isIntersecting && entry.target.dataset.commentFormState === 'waiting') void loadDeferred(entry.target);
            }
        }, {rootMargin: '600px 0px'})
        : null;

    async function loadDeferred(placeholder) {
        if (!placeholder.isConnected || pendingDeferred.has(placeholder)) return;
        const link = placeholder.querySelector('[data-comment-form-load]');
        if (!(link instanceof HTMLAnchorElement)) return;
        const url = new URL(link.href, location.href);
        if (url.origin !== location.origin) return;
        placeholder.dataset.commentFormState = 'loading';
        pendingDeferred.add(placeholder);
        placeholder.setAttribute('aria-busy', 'true');
        deferredObserver?.unobserve(placeholder);
        observedDeferred.delete(placeholder);
        try {
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: {'X-Register-Comment-Form': '1', 'Accept': 'text/html'},
            });
            if (!response.ok || response.headers.get('X-Register-Comment-Form') !== '1'
                || !response.headers.get('Content-Type')?.startsWith('text/html')) throw new Error('Comment form unavailable');
            const parsed = new DOMParser().parseFromString(await response.text(), 'text/html');
            const form = parsed.querySelector('form[data-comment-submit-flow]');
            const block = form?.closest('.comment-form-block');
            if (!block || form.querySelector('.comment-form-id')?.value !== placeholder.dataset.commentFormDeferred) {
                throw new Error('Unexpected comment form');
            }
            if (!placeholder.isConnected) return;
            placeholder.dataset.commentFormState = 'loaded';
            placeholder.replaceWith(block);
            const root = block.closest('[data-register-page]') || document.body;
            document.dispatchEvent(new CustomEvent('register:fragment-updated', {detail: {root}}));
            const reply = deferredReplies.get(placeholder);
            if (reply?.isConnected && !reply.hidden && !reply.closest('[aria-busy="true"]')) selectReply(form, reply);
        } catch (_) {
            // No automatic retry loop. The ordinary link remains a working no-JS fallback.
            placeholder.dataset.commentFormState = 'failed';
            placeholder.removeAttribute('aria-busy');
        } finally {
            pendingDeferred.delete(placeholder);
            deferredReplies.delete(placeholder);
        }
    }

    function enhanceDeferred() {
        for (const placeholder of observedDeferred) {
            if (!placeholder.isConnected) {
                deferredObserver?.unobserve(placeholder);
                observedDeferred.delete(placeholder);
            }
        }
        document.querySelectorAll('[data-comment-form-deferred]').forEach(placeholder => {
            if (deferredForms.has(placeholder)) return;
            deferredForms.add(placeholder);
            // History snapshots copy HTML attributes, but never an in-flight request.
            placeholder.dataset.commentFormState = 'waiting';
            placeholder.removeAttribute('aria-busy');
            if (deferredObserver) {
                observedDeferred.add(placeholder);
                deferredObserver.observe(placeholder);
            }
            else void loadDeferred(placeholder);
        });
    }

    document.addEventListener('click', event => {
        const link = event.target.closest?.('[data-comment-form-load]');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const placeholder = link.closest('[data-comment-form-deferred]');
        if (placeholder && new URL(link.href, location.href).origin === location.origin) {
            event.preventDefault();
            void loadDeferred(placeholder);
        }
    });

    function setUrlParameter(url, name, value) {
        // Query-based installations keep their route in the raw first segment.
        const parts = url.search.slice(1).split('&').filter(part => part && !new URLSearchParams(part).has(name));
        if (value !== null) parts.push(new URLSearchParams({[name]: value}).toString());
        url.search = parts.join('&');
        return url;
    }

    function read(key) {
        const stored = kind => {
            try { return JSON.parse(window[kind].getItem(prefix + key) || 'null'); }
            catch (_) { return null; }
        };
        const shared = stored('localStorage');
        let latest = null;
        let tab = null;
        let latestSavedAt = -1;
        for (const data of [drafts.get(key), stored('sessionStorage'), shared]) {
            if (typeof data?.id !== 'string' || typeof data.text !== 'string') continue;
            const savedAt = Number.isSafeInteger(data.savedAt) && data.savedAt >= 0 ? data.savedAt : 0;
            lastSavedAt = Math.max(lastSavedAt, savedAt);
            if (savedAt <= latestSavedAt) continue;
            latest = data;
            latestSavedAt = savedAt;
            if (data !== shared) tab = data;
        }
        // A newer shared copy that also reached sessionStorage belongs to
        // another tab if it is missing here. Still check it before auto-send.
        const current = latest === shared && shared?.inSession && tab?.id === shared.id ? tab : latest;
        return {latest, current};
    }

    function snapshot(form) {
        const text = window.RegisterCommentEditor?.html(form) ?? source(form)?.value ?? '';
        return {text, id: value(form, '.comment-form-id'), name: value(form, '#comment-name'),
            email: value(form, '#comment-email'), parent: value(form, '.comment-parent-id'),
            number: value(form, '.comment-reply-number'), replyName: value(form, '.comment-reply-name'),
            subscribed: !!form.querySelector('#subscribed')?.checked};
    }

    function sameComment(draft, confirmed) {
        // After login the account replaces the guest's name and email.
        return !!draft && !!confirmed && draft.id === confirmed.id && draft.text === confirmed.text
            && draft.parent === confirmed.parent && draft.subscribed === confirmed.subscribed;
    }

    function save(form, submitting = false) {
        // Observe persisted versions before assigning a new one, including after
        // a reload or a backwards clock correction. Failed writes keep old copies.
        const {latest: previous} = read(path(form));
        lastSavedAt = Math.max(Date.now(), lastSavedAt + 1);
        const data = {...snapshot(form), savedAt: lastSavedAt};
        if (submitting) {
            data.version = nonce().replaceAll('-', '');
            let field = form.querySelector('input[name="comment_version"]');
            if (!field) {
                field = document.createElement('input');
                field.type = 'hidden';
                field.name = 'comment_version';
                form.append(field);
            }
            field.value = data.version;
        } else if (sameComment(data, previous) && data.name === previous.name && data.email === previous.email) {
            // Merely restoring the form after navigation is not an edit.
            data.version = previous.version;
        }
        drafts.set(path(form), data);
        let stored = false;
        // A submission assigns a new version, but it isn't an edit. If another
        // tab wrote a different reply while we were signing in, keep that
        // shared copy and the pending submission in their respective tabs.
        // Retain the localStorage fallback when sessionStorage is unavailable.
        for (const kind of ['sessionStorage', 'localStorage']) {
            try {
                // If the tab's storage was full, this is its only fresh copy.
                const copy = kind === 'localStorage' && stored ? {...data, inSession: true} : data;
                window[kind].setItem(prefix + path(form), JSON.stringify(copy));
                stored = true;
            } catch (_) { /* Keep the live draft. */ }
            if (stored && submitting && previous && !sameComment(previous, data)) break;
        }
        return stored;
    }

    function consumeReceipt() {
        const cookies = document.cookie.split('; ');
        const receipt = cookies.find(cookie => cookie.startsWith('comment_form_sent='));
        if (!receipt) return;
        const version = /^comment_form_sent=v1\.([a-f0-9]{32})$/.exec(receipt)?.[1];
        const rawPath = cookies.find(cookie => cookie.startsWith('comment_path_sent='))?.slice('comment_path_sent='.length);
        for (const name of ['comment_form_sent', 'comment_path_sent']) {
            document.cookie = name + '=; Max-Age=0; path=/';
        }
        // Old receipts identify only the form. They cannot safely identify a draft.
        if (!version || !rawPath) return;
        let key;
        try { key = decodeURIComponent(rawPath); } catch (_) { return; }
        const {latest} = read(key);
        if (drafts.get(key)?.version === version) drafts.delete(key);
        for (const kind of ['localStorage', 'sessionStorage']) {
            try {
                const storage = window[kind];
                const copy = JSON.parse(storage.getItem(prefix + key) || 'null');
                if (copy?.version === version) storage.removeItem(prefix + key);
            } catch (_) { /* Storage may be unavailable. */ }
        }
        if (latest?.version === version) {
            try {
                const legacyKey = 'comment_text_' + latest.id;
                if (localStorage.getItem(legacyKey) === latest.text) localStorage.removeItem(legacyKey);
            } catch (_) { /* Storage may be unavailable. */ }
        }
    }

    function showFormatting(form, open) {
        const help = form.querySelector('.comment-formatting');
        help.open = open;
        help.hidden = !open;
        form.querySelector('.comment-formatting-toggle').setAttribute('aria-expanded', String(open));
    }

    function setupFormatting(form, replying) {
        const toggle = form.querySelector('.comment-formatting-toggle');
        const toolbar = toggle.closest('.comment-editor-toolbar');
        const help = form.querySelector('.comment-formatting');
        const inline = replying && !toolbar.hidden;
        toggle.hidden = !inline;
        help.querySelector('summary').hidden = inline;
        if (inline) {
            toolbar.after(help);
            showFormatting(form, false);
        } else if (help.closest('.comment-editor')) {
            showFormatting(form, false);
            help.hidden = false;
            form.querySelector('.input.buttons').before(help);
        }
    }

    function updateReply(form, link) {
        const block = form.closest('.comment-form-block');
        // A standalone server-rendered reply has an addressee but no button on the page.
        if (link !== undefined) {
            form.querySelector('.comment-parent-id').value = link?.dataset.replyComment || '';
            form.querySelector('.comment-reply-number').value = link?.dataset.replyNumber || '0';
            form.querySelector('.comment-reply-name').value = link?.dataset.replyName || '';
        }
        const replying = !!value(form, '.comment-parent-id');
        const context = block.querySelector('.comment-reply-context');
        const target = context.querySelector('.comment-reply-target');
        const surface = form.querySelector('.comment-editor-surface');
        const submit = form.querySelector('.comment-submit');
        const origin = document.querySelector('.comment-form-origin');
        // The marker stays at the original position, including in history snapshots.
        if (block.contains(origin)) block.before(origin);
        const actions = link?.closest('.comment-actions');
        if (replying && actions && actions.nextElementSibling !== block) actions.after(block);
        if (!replying && origin.nextElementSibling !== block) origin.after(block);

        block.toggleAttribute('data-replying', replying);
        block.setAttribute('aria-labelledby', replying ? 'comment-reply-title' : 'comment-form-title');
        block.querySelector('#comment-form-title').hidden = replying;
        context.hidden = !replying;
        if (replying) {
            const number = value(form, '.comment-reply-number');
            const name = value(form, '.comment-reply-name') || '№ ' + number;
            if (target.textContent !== name) target.textContent = name;
            const hash = '#comment-' + encodeURIComponent(value(form, '.comment-parent-id'));
            target.href = link ? hash : form.action + hash;
        }
        const label = replying ? 'comment-reply-title' : 'comment-text-label';
        form.querySelector('#comment-text-label').classList.toggle('visually-hidden', replying);
        surface.setAttribute('aria-labelledby', label);
        surface.dataset.placeholder = replying ? surface.dataset.replyPlaceholder : surface.dataset.commentPlaceholder;
        const textarea = source(form);
        textarea.setAttribute('aria-labelledby', label);
        if (replying) textarea.placeholder = surface.dataset.replyPlaceholder;
        else textarea.removeAttribute('placeholder');
        submit.value = replying ? submit.dataset.replyLabel : submit.dataset.commentLabel;
        setupFormatting(form, replying);
    }

    function selectReply(form, link, interactive = true) {
        updateReply(form, link);
        form.dispatchEvent(new Event('change', {bubbles: true}));
        if (!interactive) return;
        try {
            history.replaceState(history.state, '', document.querySelector('.comment-form-origin').href);
        } catch (_) { /* The form also works without the History API. */ }
        if (!window.RegisterCommentEditor?.focus(form)) source(form).focus();
        if (!link) document.dispatchEvent(new CustomEvent('register:live-unlock'));
    }

    function detachReply(item, includeChildren) {
        const block = item.querySelector(includeChildren ? '.comment-form-block[data-replying]' : ':scope > .comment-form-block[data-replying]');
        if (block) selectReply(block.querySelector('form[data-comment-submit-flow]'), null, false);
    }

    document.addEventListener('click', event => {
        const link = event.target.closest?.('.comment-reply, .comment-reply-cancel');
        if (!link || event.defaultPrevented) return;
        if (link.hidden || link.closest('[aria-busy="true"]')) {
            event.preventDefault();
            return;
        }
        const form = document.querySelector('form[data-comment-submit-flow]');
        if (form) {
            event.preventDefault();
            selectReply(form, link.matches('.comment-reply') ? link : null);
            return;
        }
        const placeholder = document.querySelector('[data-comment-form-deferred]');
        if (placeholder && placeholder.dataset.commentFormState !== 'failed' && link.matches('.comment-reply')) {
            event.preventDefault();
            deferredReplies.set(placeholder, link);
            void loadDeferred(placeholder);
        }
    });

    function restore(form, data, autosave = true) {
        if (!data || data.id !== value(form, '.comment-form-id') || typeof data.text !== 'string') return;
        const restoreText = !source(form).value;
        if (restoreText) {
            source(form).value = data.text;
        }
        const restoreReply = !value(form, '.comment-parent-id') && !!data.parent;
        for (const [selector, key] of [['#comment-name', 'name'], ['#comment-email', 'email'],
            ['.comment-parent-id', 'parent'], ['.comment-reply-number', 'number'], ['.comment-reply-name', 'replyName']]) {
            const field = form.querySelector(selector);
            if (field && (!field.value || (restoreReply && ['parent', 'number', 'replyName'].includes(key))) && typeof data[key] === 'string') field.value = data[key];
        }
        const subscribed = form.querySelector('#subscribed');
        if (subscribed && typeof data.subscribed === 'boolean') subscribed.checked = data.subscribed;
        // Sync the rich editor and autosave only after the complete snapshot is
        // restored; an early input event would persist blank identity/reply fields.
        if (restoreText) source(form).dispatchEvent(new Event('input', {bubbles: autosave}));
    }

    function restoreGuestIdentity(form) {
        const identity = form.querySelector('.comment-identity');
        const wasHidden = !!identity?.hidden;
        if (identity) {
            identity.hidden = false;
            identity.querySelectorAll('input').forEach(input => { input.disabled = false; });
        }
        form.dataset.commentNativeSubmit = '1';
        if (wasHidden) identity.querySelector('input')?.focus();
        return wasHidden;
    }

    function submissionError(form, message) {
        let error = form.querySelector('[data-comment-submit-error]');
        if (!error) {
            error = document.createElement('p');
            error.dataset.commentSubmitError = '';
            error.setAttribute('role', 'alert');
            form.prepend(error);
        }
        error.textContent = message;
    }

    function enhance() {
        consumeReceipt();
        enhanceDeferred();
        const form = document.querySelector('form[data-comment-submit-flow]');
        if (!form || form.dataset.commentSubmitReady) return;
        form.dataset.commentSubmitReady = '1';
        const url = new URL(location.href);
        const marker = url.searchParams.get('comment_send');
        let intent;
        if (marker) {
            try {
                const stored = JSON.parse(sessionStorage.getItem(intentKey) || 'null');
                if (stored?.nonce === marker && stored.path === path(form)) {
                    sessionStorage.removeItem(intentKey);
                    intent = stored;
                }
            } catch (_) { /* Do not send without a matching, single-use intent. */ }
            setUrlParameter(url, 'comment_send', null);
            history.replaceState(history.state, '', url.pathname + url.search + url.hash);
        }
        const {latest, current} = read(path(form));
        const confirmed = intent?.draft;
        // Restoring this tab must not publish its older draft into shared storage.
        restore(form, confirmed ?? current, !confirmed && current === latest);
        const parent = value(form, '.comment-parent-id');
        const link = parent && document.querySelector(`.comment-reply[data-reply-comment="${CSS.escape(parent)}"]`);
        const cancel = form.closest('.comment-form-block').querySelector('.comment-reply-cancel');
        cancel.title = cancel.dataset.keepText;
        const toggle = form.querySelector('.comment-formatting-toggle');
        form.addEventListener('register:comment-editor-ready', () => setupFormatting(form, !!value(form, '.comment-parent-id')));
        toggle.addEventListener('click', () => showFormatting(form, toggle.getAttribute('aria-expanded') !== 'true'));
        form.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !event.defaultPrevented && toggle.getAttribute('aria-expanded') === 'true') {
                event.preventDefault();
                showFormatting(form, false);
            }
        });
        if (link?.hidden) selectReply(form, null, false);
        else updateReply(form, link || undefined);
        if (!authenticated(form) && window.RegisterPublicAuth?.canOpenDialog?.()) {
            const identity = form.querySelector('.comment-identity');
            if (identity) {
                identity.hidden = true;
                identity.querySelectorAll('input').forEach(input => { input.disabled = true; });
            }
        }
        if (!intent || !authenticated(form)) return;
        requestAnimationFrame(() => {
            if (!form.isConnected) return;
            if (authenticated(form) && intent.path === path(form) && source(form).value
                && (!parent || (link?.isConnected && !link.hidden))
                && sameComment(latest, confirmed) && sameComment(read(intent.path).latest, confirmed)
                && sameComment(snapshot(form), confirmed)) {
                form.requestSubmit();
            } else {
                submissionError(form, form.dataset.commentReview);
            }
        });
    }

    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        const body = form.closest('.public-auth-body');
        if (body?.dataset.commentFlow === '1' && form.matches('.public-auth-provider-form, .public-auth-password-form')) {
            const comment = document.querySelector('form[data-comment-submit-flow]');
            if (!comment) return;
            const target = new URL(form.querySelector('[name="return_path"]')?.value || new URL(form.action).searchParams.get('return'), location.href);
            const nonce = target.searchParams.get('comment_send');
            try {
                if (!save(comment) || !nonce) throw new Error('No recoverable draft');
                sessionStorage.setItem(intentKey, JSON.stringify({nonce, path: path(comment), draft: drafts.get(path(comment))}));
            } catch (_) {
                event.preventDefault(); event.stopImmediatePropagation();
                window.RegisterPublicAuth?.error(comment.dataset.commentStorageError);
            }
            return;
        }
        if (!form.matches('[data-comment-submit-flow]')) return;
        const text = window.RegisterCommentEditor?.html(form) ?? source(form)?.value ?? '';
        if (authenticated(form) || form.dataset.commentEmailReady === '1') { save(form, true); return; }
        if (form.dataset.commentNativeSubmit === '1' || !window.RegisterPublicAuth?.canOpenDialog?.()) {
            // If support disappeared after enhancement, first reveal the fields
            // for the author to fill. Otherwise retain the ordinary native POST.
            if (restoreGuestIdentity(form)) event.preventDefault();
            save(form, !event.defaultPrevented);
            return;
        }
        event.preventDefault();
        if (!text.trim()) {
            submissionError(form, form.dataset.commentEmpty);
            window.RegisterCommentEditor?.focus(form) || source(form)?.focus();
            return;
        }
        form.querySelector('[data-comment-submit-error]')?.remove();
        save(form);
        const target = new URL(form.action, location.href);
        setUrlParameter(target, 'comment_send', nonce());
        target.hash = 'add-comment';
        if (!window.RegisterPublicAuth.openComment(form, target.pathname + target.search + target.hash)) {
            restoreGuestIdentity(form);
        }
    }, true);

    document.addEventListener('input', event => {
        const form = event.target.closest?.('form[data-comment-submit-flow]');
        if (form) save(form);
    });
    document.addEventListener('change', event => {
        const form = event.target.closest?.('form[data-comment-submit-flow]');
        if (form) save(form);
    });
    window.RegisterCommentSubmission = {enhance, consumeReceipt, detachReply};
    document.addEventListener('DOMContentLoaded', enhance);
    document.addEventListener('register:fragment-updated', enhance);
    if (document.readyState !== 'loading') enhance();
})();
