(() => {
    'use strict';

    const config = window.KithChatConfig;
    const strings = config.strings;
    const imageExtensions = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/gif': 'gif', 'image/webp': 'webp' };
    let locale;
    try {
        [locale] = Intl.getCanonicalLocales(config.locale);
    } catch {
        locale = undefined;
    }

    function apiUrl(path, query) {
        const url = new URL(config.root);
        if (url.searchParams.has('rest_route')) {
            url.searchParams.set('rest_route', url.searchParams.get('rest_route') + path);
        } else {
            url.pathname = url.pathname.replace(/\/$/, '') + path;
        }
        if (config.nonce) url.searchParams.set('_locale', 'user');
        Object.entries(query || {}).forEach(([name, value]) => {
            if (value) url.searchParams.set(name, value);
        });
        return url;
    }

    async function request(path, { token, query, body, signal } = {}) {
        const headers = new Headers({ Accept: 'application/json' });
        if (config.nonce) headers.set('X-WP-Nonce', config.nonce);
        if (config.testMode) headers.set('X-Kith-Test-Mode', '1');
        if (token) headers.set('X-Kith-Session', token);
        if (body && !(body instanceof FormData)) {
            headers.set('Content-Type', 'application/json');
            body = JSON.stringify(body);
        }
        const response = await fetch(apiUrl(path, query), {
            headers, body, signal, method: body ? 'POST' : 'GET', cache: 'no-store', credentials: 'same-origin',
        });
        const refreshedNonce = response.headers.get('X-WP-Nonce');
        if (refreshedNonce) config.nonce = refreshedNonce;
        const data = await response.json().catch(() => null);
        if (!response.ok || !data) {
            const error = new Error(data?.message || strings.network);
            error.status = response.status;
            error.code = data?.code;
            error.data = data?.data;
            throw error;
        }
        return data;
    }

    function randomHex(size) {
        return Array.from(crypto.getRandomValues(new Uint8Array(size)), (byte) => byte.toString(16).padStart(2, '0')).join('');
    }

    function poll(run, interval, onError) {
        let timer;
        let controller;
        let failures = 0;

        function stop() {
            clearTimeout(timer);
            controller?.abort();
            controller = null;
        }

        async function refresh() {
            stop();
            if (!interval()) return;
            const current = new AbortController();
            controller = current;
            try {
                await run(current.signal);
                failures = 0;
            } catch (error) {
                if (current.signal.aborted) return;
                failures += 1;
                onError(error);
            } finally {
                const delay = interval();
                if (!current.signal.aborted && delay) {
                    const retry = failures ? Math.min(120000, Math.max(delay, 5000) * 2 ** Math.min(failures, 5)) : delay;
                    timer = setTimeout(refresh, retry + Math.random() * 350);
                }
            }
        }

        return { refresh, stop };
    }

    function notice(element, message = '') {
        element.textContent = message;
        element.hidden = !message;
    }

    function composer(form, send, { clearOnSend = false } = {}) {
        const input = form.querySelector('textarea');
        const upload = form.querySelector('input[type=file]');
        const fileName = form.querySelector('.kith-filename');
        const selection = form.querySelector('.kith-attachment-selection');
        const remove = form.querySelector('[data-remove-attachment]');
        const button = form.querySelector('button[type=submit]');
        const status = form.querySelector('.kith-notice');
        let key;
        let file = null;
        let busy = false;

        function selectAttachment(nextFile) {
            key = '';
            if (nextFile?.size > 5 * 1024 * 1024) {
                upload.value = '';
                file = null;
                notice(status, strings.fileSize);
            } else {
                file = nextFile || null;
                notice(status);
            }
            fileName.textContent = file?.name || '';
            selection.hidden = !file;
            input.maxLength = file ? 800 : 3500;
        }

        function reset() {
            form.reset();
            selectAttachment(null);
        }

        input.addEventListener('keydown', (event) => {
            // An IME can use Enter to confirm a character instead of submitting.
            if (event.key !== 'Enter' || event.shiftKey || event.altKey || event.ctrlKey || event.metaKey
                || event.defaultPrevented || event.isComposing || event.keyCode === 229) {
                return;
            }

            event.preventDefault();
            if (!event.repeat && !busy) {
                form.requestSubmit(button);
            }
        });
        input.addEventListener('input', () => { key = ''; });
        upload.addEventListener('change', () => selectAttachment(upload.files[0]));
        remove.addEventListener('click', () => {
            if (busy) return;
            upload.value = '';
            selectAttachment(null);
            input.focus({ preventScroll: true });
        });
        input.addEventListener('paste', (event) => {
            const clipboard = event.clipboardData;
            const image = Array.from(clipboard?.files || []).find(({ type }) => Object.hasOwn(imageExtensions, type))
                || Array.from(clipboard?.items || []).find(({ kind, type }) => kind === 'file' && Object.hasOwn(imageExtensions, type))?.getAsFile();
            if (!image) return;
            event.preventDefault();
            if (busy) return;
            const filename = /\.(jpe?g|png|gif|webp)$/i.test(image.name)
                ? image.name
                : 'image.' + imageExtensions[image.type];
            upload.value = '';
            selectAttachment(new File([image], filename, { type: image.type }));
        });

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const message = input.value.trim();
            if (busy || (!message && !file)) return;
            if (file && input.value.length > input.maxLength) {
                notice(status, strings.captionTooLong);
                return;
            }

            const body = new FormData();
            body.set('body', message);
            body.set('key', key ||= randomHex(16));
            if (file) body.set('attachment', file);
            const draft = input.value;
            const attachment = file;
            busy = true;
            button.disabled = true;
            input.readOnly = true;
            upload.disabled = true;
            notice(status);
            if (clearOnSend) reset();
            try {
                await send(body);
                if (!clearOnSend) reset();
            } catch (error) {
                if (clearOnSend) {
                    input.value = draft;
                    selectAttachment(attachment);
                    key = body.get('key');
                }
                notice(status, error.message || strings.network);
            } finally {
                busy = false;
                button.disabled = false;
                input.readOnly = false;
                upload.disabled = false;
            }
        });
        return { reset, isBusy: () => busy };
    }

    function linkParts(value) {
        let url = value.replace(/[.,;!?…]+$/u, '');
        const unbalanced = (opener, closer) => url.split(closer).length > url.split(opener).length;
        while ((url.endsWith(')') && unbalanced('(', ')')) || (url.endsWith(']') && unbalanced('[', ']'))) {
            url = url.slice(0, -1).replace(/[.,;!?…]+$/u, '');
        }
        return [url, value.slice(url.length)];
    }

    function messageLink(value, label, action = false) {
        let url;
        try {
            url = new URL(value);
        } catch {
            return null;
        }
        if (!['https:', 'http:'].includes(url.protocol) || url.username || url.password) return null;
        const link = document.createElement('a');
        link.className = action ? 'kith-message-action' : 'kith-message-link';
        link.href = url.href;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.textContent = label || (url.pathname.split('/').includes('product') ? strings.openProduct : strings.openLink) || url.hostname;
        return link;
    }

    function appendInline(parent, text, formatted = false) {
        const pattern = formatted
            ? /\[([^\]\n]+)\]\((https?:\/\/[^\s<>()]+(?:\([^\s<>()]*\)[^\s<>()]*)*)\)|\*\*([^*\n]+)\*\*|(https?:\/\/[^\s<>"\x27]+)/gi
            : /(https?:\/\/[^\s<>"\x27]+)/gi;
        let end = 0;
        for (const match of text.matchAll(pattern)) {
            const [token, label, destination, bold, raw] = match;
            parent.append(text.slice(end, match.index));
            if (bold) {
                const strong = document.createElement('strong');
                appendInline(strong, bold);
                parent.append(strong);
            } else if (destination) {
                parent.append(messageLink(destination, label) || token);
            } else {
                const [url, punctuation] = linkParts(formatted ? raw : label);
                parent.append(messageLink(url, url) || url, punctuation);
            }
            end = match.index + token.length;
        }
        parent.append(text.slice(end));
    }

    function standaloneLink(line) {
        const source = line.match(/^(?:джерело|посилання|источник|ссылка|source|link|surs[ăa])\s*:\s*/iu);
        const text = source ? line.slice(source[0].length) : line;
        const named = text.match(/^\[([^\]\n]+)\]\((https?:\/\/[^\s<>()]+(?:\([^\s<>()]*\)[^\s<>()]*)*)\)$/i);
        if (named) return messageLink(named[2], named[1], true);
        if (/^https?:\/\/[^\s<>"\x27]+$/i.test(text)) {
            return messageLink(linkParts(text)[0], source ? strings.openSource : '', true);
        }
        return null;
    }

    function formatMessage(body, formatted) {
        const content = document.createElement(formatted ? 'div' : 'p');
        content.className = formatted ? 'kith-message-text kith-message-formatted' : 'kith-message-text';
        if (!formatted) {
            appendInline(content, body);
            return content;
        }

        const lines = body.replace(/\r\n?/g, '\n')
            .replace(/([.!?])[ \t]+(?=https?:\/\/[^\s]+\s*$)/i, '$1\n').split('\n');
        let paragraph;
        let list;
        for (const line of lines) {
            const text = line.trim();
            if (text === '') {
                paragraph = list = null;
                continue;
            }
            const action = standaloneLink(text);
            if (action) {
                content.append(action);
                paragraph = list = null;
                continue;
            }
            const item = text.match(/^(?:[-*+]|(\d{1,3})[.)])\s+(.+)$/u);
            if (item) {
                const type = item[1] ? 'ol' : 'ul';
                if (list?.localName !== type) {
                    list = document.createElement(type);
                    if (item[1] && Number(item[1]) > 1) list.start = Number(item[1]);
                    content.append(list);
                }
                const entry = document.createElement('li');
                appendInline(entry, item[2], true);
                list.append(entry);
                paragraph = null;
                continue;
            }
            list = null;
            if (paragraph) {
                paragraph.append('\n');
            } else {
                paragraph = document.createElement('p');
                content.append(paragraph);
            }
            appendInline(paragraph, text, true);
        }
        return content;
    }

    function makeMessage(message, own, attachments, visitorView = false) {
        const node = document.createElement('article');
        node.className = own ? 'kith-message kith-message-own' : 'kith-message';
        node.dataset.message = message.id || '';
        let time;
        if (message.created) {
            const date = new Date(message.created);
            time = document.createElement('time');
            time.dateTime = message.created;
            time.textContent = date.toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' });
            time.title = date.toLocaleString(locale);
        }
        const author = document.createElement('span');
        const fromVisitor = message.source === 'visitor' || message.source === 'contact';
        author.textContent = message.author || (message.source === 'ai' ? strings.assistant : fromVisitor ? strings.guest : strings.operator);
        if (message.source === 'telegram') author.textContent += ' · ' + strings.telegram;
        let content = node;
        if (visitorView) {
            content = document.createElement('div');
            content.className = 'kith-bubble';
            if (message.source === 'ai') {
                author.className = 'kith-assistant-author';
                content.append(author);
                node.append(content);
            } else {
                author.className = 'kith-sr';
                node.append(author, content);
            }
            if (time) {
                time.className = 'kith-time';
                node.append(time);
            }
        } else {
            const byline = document.createElement('div');
            byline.className = 'kith-byline';
            byline.append(author);
            if (time) byline.append(time);
            node.append(byline);
        }
        if (message.quote) {
            const quote = document.createElement('blockquote');
            quote.className = 'kith-message-quote';
            const source = document.createElement('strong');
            source.textContent = message.quote.author || (message.quote.source === 'visitor' ? strings.guest : strings.operator);
            const excerpt = document.createElement('span');
            excerpt.textContent = message.quote.body;
            quote.append(source, excerpt);
            content.append(quote);
        }
        if (message.contact) content.append(makeContactSummary(message.contact));
        if (message.body) content.append(formatMessage(message.body, message.source === 'ai'));
        if (message.file_name && Object.hasOwn(imageExtensions, message.file_mime)) {
            content.append(attachments.images.thumbnail(message));
        } else if (message.file_name) {
            const button = document.createElement('button');
            button.className = 'kith-file';
            button.type = 'button';
            button.textContent = message.file_name;
            button.title = strings.download + ' ' + message.file_name;
            button.addEventListener('click', () => attachments.download(message.id, button));
            content.append(button);
        }
        return node;
    }

    function makeContactSummary(contact) {
        const summary = document.createElement('div');
        summary.className = 'kith-contact-summary';
        const title = document.createElement('p');
        title.className = 'kith-contact-summary-title';
        title.textContent = strings.contactDetails;
        const details = document.createElement('dl');
        for (const [label, value] of [[strings.contactName, contact.name], [strings.contactEmail, contact.email]]) {
            if (!value) continue;
            const field = document.createElement('div');
            const term = document.createElement('dt');
            term.textContent = label;
            const description = document.createElement('dd');
            description.textContent = value;
            field.append(term, description);
            details.append(field);
        }
        summary.append(title, details);
        return summary;
    }

    function fileUrl(file) {
        const bytes = Uint8Array.from(atob(file.data), (character) => character.charCodeAt(0));
        return URL.createObjectURL(new Blob([bytes], { type: file.mime }));
    }

    async function download(path, settings, button, status) {
        button.disabled = true;
        try {
            const file = await request(path, settings);
            const url = fileUrl(file);
            const link = document.createElement('a');
            link.href = url;
            link.download = file.name;
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        } catch (error) {
            notice(status, error.message || strings.network);
        } finally {
            button.disabled = false;
        }
    }

    window.KithChat = { request, poll, randomHex, notice, composer, makeMessage, fileUrl, download, strings, locale };
})();
