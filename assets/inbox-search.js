(() => {
    'use strict';

    function create(inbox, selected, jumpToMessage) {
        const chat = window.KithChat;
        const panel = inbox.querySelector('[data-message-search]');
        const opener = inbox.querySelector('[data-open-message-search]');
        const form = panel.querySelector('form');
        const input = form.querySelector('input');
        const status = panel.querySelector('[data-message-search-status]');
        const results = panel.querySelector('[data-message-results]');
        const more = panel.querySelector('[data-more-matches]');
        let cursor = 0;
        let timer;
        let request;

        function stop() {
            clearTimeout(timer);
            request?.abort();
        }

        function open() {
            panel.hidden = false;
            opener.setAttribute('aria-expanded', 'true');
            input.focus();
        }

        function close(restore = false, reset = true) {
            stop();
            panel.hidden = true;
            opener.setAttribute('aria-expanded', 'false');
            if (reset) {
                input.value = '';
                results.replaceChildren();
                cursor = 0;
            }
            if (restore) opener.focus();
        }

        function snippet(text, term) {
            const result = document.createElement('span');
            const index = text.toLocaleLowerCase(chat.locale).indexOf(term.toLocaleLowerCase(chat.locale));
            if (index < 0) {
                result.textContent = text;
            } else {
                const match = document.createElement('mark');
                match.textContent = text.slice(index, index + term.length);
                result.append(text.slice(0, index), match, text.slice(index + term.length));
            }
            return result;
        }

        async function search(append = false) {
            stop();
            if (!append) {
                results.replaceChildren();
                cursor = 0;
            }
            more.hidden = true;
            const q = input.value.trim();
            chat.notice(status);
            if (!q || panel.hidden) return;
            request = new AbortController();
            const { signal } = request;
            chat.notice(status, chat.strings.loading);
            try {
                const data = await chat.request('/inbox/search', { query: { selected: selected(), q, before: cursor }, signal });
                if (signal.aborted) return;
                chat.notice(status, results.children.length || data.items.length ? '' : chat.strings.noSearchResults);
                for (const message of data.items) {
                    const li = document.createElement('li');
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.dataset.match = message.id;
                    const meta = document.createElement('span');
                    meta.className = 'kith-search-meta';
                    const author = message.author || (message.source === 'visitor' ? chat.strings.guest : chat.strings.operator);
                    meta.textContent = author + ' · ' + new Date(message.created).toLocaleString(chat.locale, {
                        day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
                    });
                    button.append(meta, snippet(message.body || message.file_name, q));
                    li.append(button);
                    results.append(li);
                    cursor = message.id;
                }
                more.hidden = !data.has_next;
                if (append) results.querySelector('li:last-child button')?.focus({ preventScroll: true });
            } catch (failure) {
                if (!signal.aborted) chat.notice(status, failure.message || chat.strings.network);
            }
        }

        async function reveal(id, term) {
            if (term !== undefined) input.value = term;
            stop();
            request = new AbortController();
            const { signal } = request;
            chat.notice(status, chat.strings.loading);
            try {
                const target = await jumpToMessage(id, signal);
                if (signal.aborted) return;
                chat.notice(status);
                close(false, false);
                target?.focus({ preventScroll: true });
            } catch (failure) {
                if (!signal.aborted) {
                    if (panel.hidden) open();
                    chat.notice(status, failure.message || chat.strings.network);
                }
            }
        }

        opener.addEventListener('click', () => {
            if (panel.hidden) {
                open();
                search();
            } else close(true, false);
        });
        panel.querySelector('[data-close-message-search]').addEventListener('click', () => close(true, false));
        panel.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                close(true, false);
            }
        });
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            search();
        });
        input.addEventListener('input', () => {
            stop();
            timer = setTimeout(search, 300);
        });
        results.addEventListener('click', (event) => {
            const button = event.target.closest('[data-match]');
            if (button) reveal(Number(button.dataset.match));
        });
        more.addEventListener('click', () => search(true));

        return { close, reveal };
    }

    window.KithInboxSearch = { create };
})();
