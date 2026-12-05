(() => {
    'use strict';

    const { strings } = window.KithChat;

    function create(root, attachments) {
        const records = new Map();
        let active = null;
        let dialog;
        let large;
        let sequence = 0;

        const observer = typeof IntersectionObserver === 'undefined' ? null : new IntersectionObserver((entries) => {
            entries.forEach(({ isIntersecting, target }) => {
                if (!isIntersecting) return;
                observer.unobserve(target);
                load(target);
            });
        });

        function release(button, record) {
            observer?.unobserve(button);
            record.controller.abort();
            if (active?.opener === button) dialog.close();
            if (record.url) URL.revokeObjectURL(record.url);
            records.delete(button);
        }

        const removed = new MutationObserver((mutations) => {
            if (!mutations.some((mutation) => mutation.removedNodes.length)) return;
            for (const [button, record] of records) {
                if (!root.contains(button)) release(button, record);
            }
        });
        removed.observe(root, { childList: true, subtree: true });
        window.addEventListener('pagehide', (event) => {
            if (event.persisted) return;
            if (active) active.history = '';
            removed.disconnect();
            for (const [button, record] of records) release(button, record);
        });

        async function load(button) {
            const record = records.get(button);
            if (!record || !root.contains(button)) return;
            const { signal } = record.controller;
            try {
                const file = await attachments.preview(record.message.id, signal);
                if (signal.aborted || !root.contains(button)) return;
                record.url = window.KithChat.fileUrl(file);
                const image = document.createElement('img');
                image.alt = record.message.file_name;
                image.decoding = 'async';
                image.src = record.url;
                await image.decode();
                if (signal.aborted || !root.contains(button)) return;
                button.replaceChildren(image);
                button.disabled = false;
                button.removeAttribute('aria-busy');
            } catch {
                if (signal.aborted || !root.contains(button)) return;
                const fallback = document.createElement('button');
                fallback.type = 'button';
                fallback.className = 'kith-file';
                fallback.textContent = strings.download + ' ' + record.message.file_name;
                fallback.addEventListener('click', () => attachments.download(record.message.id, fallback));
                button.replaceWith(fallback);
            }
        }

        function onBack(event) {
            if (active && event.state?.kithImage !== active.history) dialog.close();
        }

        function createDialog() {
            dialog = document.createElement('dialog');
            dialog.className = 'kith-lightbox';
            dialog.setAttribute('aria-label', strings.openImage);
            const close = document.createElement('button');
            close.type = 'button';
            close.className = 'kith-lightbox-close';
            close.autofocus = true;
            close.setAttribute('aria-label', strings.closeImage);
            close.innerHTML = '<svg width="20" height="20" viewBox="0 0 20 20" aria-hidden="true" fill="none"><path d="m5 5 10 10M15 5 5 15" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>';
            large = document.createElement('img');
            large.className = 'kith-lightbox-image';
            dialog.append(close, large);
            root.append(dialog);

            close.addEventListener('click', () => dialog.close());
            dialog.addEventListener('click', (event) => {
                if (event.target === dialog) dialog.close();
            });
            dialog.addEventListener('close', () => {
                const previous = active;
                active = null;
                large.removeAttribute('src');
                window.removeEventListener('popstate', onBack);
                if (!previous) return;
                if (previous.history && history.state?.kithImage === previous.history) history.back();
                if (previous.opener.isConnected) previous.opener.focus({ preventScroll: true });
            });
        }

        function show(button, record) {
            if (!dialog) createDialog();
            if (dialog.open || active || !record.url) return;
            large.src = record.url;
            large.alt = record.message.file_name;
            dialog.showModal();
            const marker = 'kith-' + (++sequence);
            active = { opener: button, history: '' };
            try {
                history.pushState({ ...history.state, kithImage: marker }, '');
                active.history = marker;
                window.addEventListener('popstate', onBack);
            } catch {
                // The native dialog can still be dismissed when browser history is unavailable.
            }
        }

        function thumbnail(message) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'kith-image-preview';
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            button.setAttribute('aria-label', strings.openImage + ' ' + message.file_name);
            button.textContent = message.file_name;
            const record = { message, controller: new AbortController(), url: '' };
            records.set(button, record);
            button.addEventListener('click', () => show(button, record));
            if (observer) {
                observer.observe(button);
            } else {
                requestAnimationFrame(() => load(button));
            }
            return button;
        }

        return { thumbnail };
    }

    window.KithChatImages = { create };
})();
