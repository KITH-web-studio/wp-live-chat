(() => {
    'use strict';

    const inbox = document.querySelector('[data-kith-inbox]');
    if (!inbox) return;
    const chat = window.KithChat;
    const list = inbox.querySelector('.kith-conversations');
    const thread = inbox.querySelector('.kith-thread-body');
    const placeholder = inbox.querySelector('[data-thread-empty]');
    const title = inbox.querySelector('[data-thread-title]');
    const status = inbox.querySelector('.kith-thread-status');
    const visitorEmail = inbox.querySelector('[data-visitor-email]');
    const visitorEmailRow = inbox.querySelector('[data-visitor-email-row]');
    const visitorPage = inbox.querySelector('[data-visitor-page]');
    const visitorPageLink = visitorPage.querySelector('a');
    const context = inbox.querySelector('[data-thread-context]');
    const orders = inbox.querySelector('[data-orders]');
    const orderList = orders.querySelector('ul');
    const purchase = orders.querySelector('[data-order-purchase]');
    const accountHistory = inbox.querySelector('[data-account-history]');
    const visitorFeedback = inbox.querySelector('[data-visitor-feedback]');
    const toggle = inbox.querySelector('[data-status]');
    const telegram = inbox.querySelector('[data-telegram]');
    const delivery = inbox.querySelector('[data-delivery]');
    const previous = inbox.querySelector('[data-prev]');
    const next = inbox.querySelector('[data-next]');
    const older = inbox.querySelector('.kith-older');
    const newer = inbox.querySelector('[data-history-newer]');
    const latest = inbox.querySelector('[data-history-latest]');
    const log = inbox.querySelector('.kith-log');
    const history = log.querySelector('.kith-message-list:not([data-history-window])');
    const archive = log.querySelector('[data-history-window]');
    const form = inbox.querySelector('.kith-compose');
    const composeInput = form.querySelector('textarea');
    const quoteDraft = form.querySelector('[data-quote-draft]');
    const quoteAuthor = quoteDraft.querySelector('[data-quote-author]');
    const quoteExcerpt = quoteDraft.querySelector('[data-quote-excerpt]');
    const noteForm = context.querySelector('[data-note-form]');
    const noteInput = noteForm.querySelector('textarea');
    const noteButton = noteForm.querySelector('button[type=submit]');
    const noteError = noteForm.querySelector('.kith-notice');
    const notesList = context.querySelector('[data-note-list]');
    const earlierNotes = context.querySelector('[data-note-older]');
    const listSearch = inbox.querySelector('[data-list-search]');
    const listQuery = listSearch.querySelector('input');
    const listSearchStatus = inbox.querySelector('[data-list-search-status]');
    const error = inbox.querySelector('[data-inbox-error]');

    const requested = Number(new URLSearchParams(window.location.search).get('conversation'));
    let selected = Number.isSafeInteger(requested) && requested > 0 ? requested : 0;
    let page = 1;
    let first = 0;
    let last = 0;
    let read = 0;
    let closed = false;
    let moveFocus = false;
    let changingStatus = false;
    let listSignature = '';
    let orderSignature = '';
    let historySignature = '';
    let nextOrderCheck = 0;
    let searchTerm = '';
    let searchTimer;
    let searchRequest;
    let pendingMatch = 0;
    let liveHasOlder = false;
    let archiveVersion = 0;
    let highlighted;
    let quoting = 0;
    let firstNote = 0;
    let lastNote = 0;
    let noteKey = '';
    let savingNote = false;
    let openContext = false;
    const attachments = {
        preview: (id, signal) => chat.request('/inbox/files/' + id, { signal }),
        download: (id, button) => chat.download('/inbox/files/' + id, {}, button, error),
    };
    attachments.images = window.KithChatImages.create(inbox, attachments);
    const messageSearch = window.KithInboxSearch.create(inbox, () => selected, jumpToMessage);

    function label(id, name) {
        return (name || chat.strings.guest) + ' #' + id;
    }

    function paintConversationStatus(element, value) {
        element.dataset.status = value;
        element.textContent = value === 'closed' ? chat.strings.closed : chat.strings.open;
    }

    function renderList(items) {
        const signature = JSON.stringify([selected, searchTerm, items]);
        if (signature === listSignature) return;
        listSignature = signature;
        const wasFocused = list.contains(document.activeElement) ? document.activeElement.dataset.chatId : '';
        const fragment = document.createDocumentFragment();
        let focusTarget;
        for (const item of items) {
            const entry = document.createElement('li');
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.chatId = item.id;
            if (item.match_id) button.dataset.matchId = item.match_id;
            if (item.source === 'note') button.dataset.noteMatch = '';
            if (selected === Number(item.id)) button.setAttribute('aria-current', 'true');
            const avatar = document.createElement('span');
            avatar.className = 'kith-conversation-avatar';
            avatar.setAttribute('aria-hidden', 'true');
            avatar.textContent = (Array.from(item.visitor_name || chat.strings.guest)[0] || '').toLocaleUpperCase(chat.locale);
            const copy = document.createElement('span');
            copy.className = 'kith-conversation-copy';
            const heading = document.createElement('span');
            heading.className = 'kith-conversation-title';
            const name = document.createElement('span');
            name.className = 'kith-conversation-name';
            name.textContent = label(item.id, item.visitor_name) + (Number(item.test_mode) ? ' · ' + chat.strings.testConversation : '');
            heading.append(name);
            if (Number(item.unread)) {
                const dot = document.createElement('span');
                dot.className = 'kith-unread-dot';
                dot.setAttribute('role', 'img');
                dot.setAttribute('aria-label', chat.strings.newMessages);
                heading.append(dot);
            }
            const preview = document.createElement('span');
            preview.className = 'kith-preview';
            preview.textContent = item.source === 'contact' ? chat.strings.contactDetails : item.body || item.file_name;
            const state = document.createElement('span');
            state.className = 'kith-conversation-status';
            paintConversationStatus(state, item.status);
            const meta = document.createElement('span');
            meta.className = 'kith-conversation-meta';
            meta.append(preview, state);
            copy.append(heading, meta);
            button.append(avatar, copy);
            entry.append(button);
            fragment.append(entry);
            if (wasFocused === String(item.id)) focusTarget = button;
        }
        if (!items.length) {
            const empty = document.createElement('li');
            empty.className = 'kith-no-conversations';
            empty.textContent = searchTerm ? chat.strings.noSearchResults : chat.strings.empty;
            fragment.append(empty);
        }
        list.replaceChildren(fragment);
        if (focusTarget && !moveFocus) focusTarget.focus({ preventScroll: true });
    }

    function renderListPage(data) {
        renderList(data.items);
        previous.disabled = page === 1;
        next.disabled = !data.has_next;
    }

    async function searchList() {
        searchRequest?.abort();
        if (!searchTerm) return;
        searchRequest = new AbortController();
        const { signal } = searchRequest;
        chat.notice(listSearchStatus, chat.strings.loading);
        try {
            const data = await chat.request('/inbox/search', { query: { q: searchTerm, page }, signal });
            if (signal.aborted) return;
            chat.notice(listSearchStatus);
            renderListPage(data);
        } catch (failure) {
            if (!signal.aborted) chat.notice(listSearchStatus, failure.message || chat.strings.network);
        }
    }

    function changeQuery(delay) {
        clearTimeout(searchTimer);
        searchRequest?.abort();
        searchTerm = listQuery.value.trim();
        page = 1;
        listSignature = '';
        list.replaceChildren();
        previous.disabled = next.disabled = true;
        chat.notice(listSearchStatus);
        if (searchTerm) searchTimer = setTimeout(searchList, delay);
        else polling.refresh();
    }

    function makeMessage(message) {
        const node = chat.makeMessage(message, message.source !== 'visitor' && !message.contact, attachments);
        if (['visitor', 'operator', 'telegram'].includes(message.source)) {
            const button = document.createElement('button');
            button.className = 'kith-quote-action';
            button.type = 'button';
            button.textContent = '↩';
            button.setAttribute('aria-label', chat.strings.replyToMessage);
            button.title = chat.strings.replyToMessage;
            button.addEventListener('click', () => {
                if (closed || composer.isBusy()) return;
                quoting = message.id;
                quoteAuthor.textContent = message.author || (message.source === 'visitor' ? chat.strings.guest : chat.strings.operator);
                quoteExcerpt.textContent = (message.body || message.file_name || '').replace(/\s+/g, ' ').trim();
                quoteDraft.hidden = false;
                composeInput.focus({ preventScroll: true });
            });
            node.querySelector('.kith-byline').append(button);
        }
        return node;
    }

    function clearQuote() {
        quoting = 0;
        quoteDraft.hidden = true;
    }

    function renderMessages(messages, prepend = false) {
        const previousHeight = log.scrollHeight;
        const previousTop = log.scrollTop;
        const stickToEnd = archive.hidden && (!last || previousHeight - log.clientHeight - previousTop < 72);
        const fragment = document.createDocumentFragment();
        for (const message of messages) {
            const node = makeMessage(message);
            first = first ? Math.min(first, message.id) : message.id;
            last = Math.max(last, message.id);
            fragment.append(node);
        }
        if (prepend) {
            history.prepend(fragment);
            if (archive.hidden) log.scrollTop = previousTop + log.scrollHeight - previousHeight;
        } else {
            history.append(fragment);
            if (stickToEnd) log.scrollTop = log.scrollHeight;
        }
    }

    function returnToLive(scroll = true) {
        if (!archive.hidden) {
            archiveVersion += 1;
            archive.hidden = true;
            archive.replaceChildren();
            history.hidden = false;
        }
        latest.hidden = newer.hidden = true;
        older.hidden = !liveHasOlder;
        if (scroll) log.scrollTop = log.scrollHeight;
    }

    async function jumpToMessage(id, signal) {
        let target = history.querySelector('[data-message="' + id + '"]');
        if (target) {
            returnToLive(false);
        } else {
            target = archive.querySelector('[data-message="' + id + '"]');
            if (!target) {
                const data = await chat.request('/inbox/search/context', { query: { selected, message: id }, signal });
                if (signal.aborted) return;
                const messages = data.messages.map(makeMessage);
                target = messages.find(node => Number(node.dataset.message) === id);
                if (!target) throw new Error(chat.strings.noSearchResults);
                archiveVersion += 1;
                archive.replaceChildren(...messages);
                history.hidden = true;
                archive.hidden = false;
                older.hidden = !data.has_older;
                newer.hidden = !data.has_newer;
                latest.hidden = false;
            }
        }
        highlighted?.classList.remove('kith-jump-target');
        highlighted = target;
        target.classList.add('kith-jump-target');
        target.tabIndex = -1;
        log.scrollTop += target.getBoundingClientRect().top - log.getBoundingClientRect().top
            - (log.clientHeight - target.offsetHeight) / 2;
        return target;
    }

    async function pageArchive(direction, button) {
        const edge = direction === 'before' ? archive.firstElementChild : archive.lastElementChild;
        if (!edge || button.disabled) return;
        const version = archiveVersion;
        button.disabled = true;
        try {
            const data = await chat.request('/inbox', {
                query: { selected, [direction]: Number(edge.dataset.message), thread_only: 1 },
            });
            if (version !== archiveVersion || !data.selected) return;
            const nodes = data.selected.messages.map(makeMessage);
            if (direction === 'before') {
                const height = log.scrollHeight;
                const top = log.scrollTop;
                archive.prepend(...nodes);
                button.hidden = !data.selected.has_older;
                log.scrollTop = top + log.scrollHeight - height;
            } else {
                archive.append(...nodes);
                button.hidden = !data.selected.more;
            }
        } catch (failure) {
            if (version === archiveVersion) chat.notice(error, failure.message || chat.strings.network);
        } finally {
            button.disabled = false;
        }
    }

    function showConversation(data, after) {
        const initial = thread.hidden;
        closed = data.status === 'closed';
        form.hidden = closed;
        thread.dataset.closed = String(closed);
        title.textContent = label(data.conversation, data.visitor_name) + (data.test_mode ? ' · ' + chat.strings.testConversation : '');
        visitorEmailRow.hidden = !data.visitor_email;
        visitorEmail.textContent = data.visitor_email || '';
        if (data.visitor_email) visitorEmail.href = 'mailto:' + encodeURIComponent(data.visitor_email).replace('%40', '@');
        else visitorEmail.removeAttribute('href');
        if (Object.hasOwn(data, 'visitor_page')) {
            const page = data.visitor_page;
            visitorPage.hidden = !page;
            if (page) {
                visitorPageLink.href = page.url;
                visitorPageLink.textContent = page.title || page.url;
                visitorPageLink.title = page.url;
            } else {
                visitorPageLink.removeAttribute('href');
                visitorPageLink.removeAttribute('title');
                visitorPageLink.textContent = '';
            }
        }
        status.textContent = closed ? chat.strings.closed : chat.strings.open;
        status.dataset.closed = closed;
        if (searchTerm) {
            const chip = list.querySelector('[aria-current] .kith-conversation-status');
            if (chip) paintConversationStatus(chip, data.status);
        }
        toggle.textContent = closed ? chat.strings.reopen : chat.strings.close;
        telegram.hidden = !data.telegram;
        if (data.telegram) telegram.href = data.telegram;
        if (data.orders) renderOrders(data.orders);
        if (data.history) renderAccountHistory(data.history);
        context.hidden = false;
        chat.notice(delivery, data.delivery === 'failed' ? chat.strings.failed : data.delivery === 'pending' ? chat.strings.pending : '');
        chat.notice(visitorFeedback, data.feedback === 'yes' ? chat.strings.feedbackYes : data.feedback === 'no' ? chat.strings.feedbackNo : '');
        placeholder.hidden = true;
        thread.hidden = false;
        if (initial) {
            context.open = openContext || getComputedStyle(context).getPropertyValue('--kith-context-default').trim() === 'open';
            openContext = false;
        }
        if (!after) {
            liveHasOlder = data.has_older;
            if (archive.hidden) older.hidden = !liveHasOlder;
        }
        renderMessages(data.messages);
        if (!after && data.previous_contact) {
            history.append(chat.makeMessage({ source: 'contact', contact: data.previous_contact }, false, attachments));
            if (archive.hidden) log.scrollTop = log.scrollHeight;
        }
        if (moveFocus) {
            title.focus({ preventScroll: true });
            moveFocus = false;
        }
        if (pendingMatch) {
            const match = pendingMatch;
            pendingMatch = 0;
            messageSearch.reveal(match, searchTerm);
        }
    }

    function renderNotes(data, older = false) {
        if (older || !lastNote) earlierNotes.hidden = !data.has_older;
        const entries = document.createDocumentFragment();
        for (const note of data.items) {
            firstNote = firstNote ? Math.min(firstNote, note.id) : note.id;
            lastNote = Math.max(lastNote, note.id);
            const item = document.createElement('li');
            const header = document.createElement('div');
            header.className = 'kith-note-header';
            const name = document.createElement('strong');
            name.textContent = note.author || chat.strings.operator;
            const time = document.createElement('time');
            time.dateTime = note.created;
            time.textContent = new Date(note.created).toLocaleString(chat.locale, { dateStyle: 'short', timeStyle: 'short' });
            header.append(name, time);
            const text = document.createElement('p');
            text.textContent = note.body;
            item.append(header, text);
            entries.append(item);
        }
        if (older) notesList.append(entries);
        else notesList.prepend(entries);
    }

    function renderAccountHistory(items) {
        const signature = JSON.stringify(items);
        if (signature === historySignature) return;
        historySignature = signature;
        accountHistory.hidden = items.length === 0;
        const entries = items.map(item => {
            const entry = document.createElement('li');
            const link = document.createElement('a');
            const url = new URL(window.location.href);
            url.searchParams.set('conversation', item.id);
            link.href = url.href;
            link.textContent = '#' + item.id;
            const date = new Date(item.updated.replace(' ', 'T') + 'Z');
            entry.append(link, ' · ' + date.toLocaleDateString(chat.locale));
            return entry;
        });
        accountHistory.querySelector('ul').replaceChildren(...entries);
    }

    function renderOrders(items) {
        const signature = JSON.stringify(items);
        if (signature === orderSignature) return;
        orderSignature = signature;
        orders.hidden = !items.length;
        purchase.hidden = !items.some((order) => order.paid);
        purchase.textContent = purchase.hidden ? '' : chat.strings.purchaseAfterChat;
        const fragment = document.createDocumentFragment();
        for (const order of items) {
            const item = document.createElement('li');
            const link = document.createElement('a');
            link.href = order.url;
            link.textContent = '#' + order.number;
            const status = document.createElement('span');
            status.textContent = order.status;
            item.append(link, status);
            fragment.append(item);
        }
        orderList.replaceChildren(fragment);
    }

    async function sync(signal) {
        const id = selected;
        let more;
        do {
            const after = last;
            const checkOrders = id && Date.now() >= nextOrderCheck;
            const data = await chat.request('/inbox', {
                query: { page, selected: id, after, notes_after: lastNote, orders: checkOrders ? 1 : 0, thread_only: searchTerm ? 1 : 0 }, signal,
            });
            if (signal.aborted) return;
            chat.notice(error);
            if (!searchTerm && data.items) renderListPage(data);
            if (!data.selected) return;

            if (checkOrders) nextOrderCheck = Date.now() + 60000;
            showConversation(data.selected, after);
            if (data.selected.notes) renderNotes(data.selected.notes);
            more = (after && data.selected.more) || data.selected.notes?.more;
        } while (more);
        if (archive.hidden && last > read) {
            const through = last;
            await chat.request('/inbox/' + id + '/read', { body: { through }, signal });
            if (!signal.aborted) read = through;
        }
    }

    const polling = chat.poll(sync, () => {
        if (document.hidden || (searchTerm && !selected)) return 0;
        return selected ? 5000 : 12000;
    }, (failure) => {
        chat.notice(error, failure.message || chat.strings.network);
    });

    list.addEventListener('click', (event) => {
        const button = event.target.closest('[data-chat-id]');
        if (!button || composer.isBusy() || changingStatus || savingNote) return;
        const id = Number(button.dataset.chatId);
        const match = Number(button.dataset.matchId) || 0;
        const noteMatch = Object.hasOwn(button.dataset, 'noteMatch');
        if (id === selected && !thread.hidden) {
            if (match) messageSearch.reveal(match, searchTerm);
            if (noteMatch) context.open = true;
            return;
        }
        messageSearch.close();
        liveHasOlder = false;
        returnToLive(false);
        highlighted = null;
        selected = id;
        list.querySelector('[aria-current]')?.removeAttribute('aria-current');
        button.setAttribute('aria-current', 'true');
        listSignature = '';
        pendingMatch = match;
        openContext = noteMatch;
        first = last = read = 0;
        firstNote = lastNote = 0;
        noteKey = '';
        noteInput.value = '';
        notesList.replaceChildren();
        earlierNotes.hidden = true;
        chat.notice(noteError);
        nextOrderCheck = 0;
        orders.open = false;
        renderOrders([]);
        renderAccountHistory([]);
        clearQuote();
        closed = false;
        moveFocus = true;
        title.textContent = '';
        history.replaceChildren();
        thread.hidden = true;
        placeholder.textContent = chat.strings.loading;
        placeholder.hidden = false;
        composer.reset();
        polling.refresh();
    });
    listSearch.addEventListener('submit', (event) => {
        event.preventDefault();
        changeQuery(0);
    });
    listQuery.addEventListener('input', () => changeQuery(300));
    previous.addEventListener('click', () => {
        if (page > 1) page -= 1;
        if (searchTerm) searchList();
        else polling.refresh();
    });
    next.addEventListener('click', () => {
        page += 1;
        if (searchTerm) searchList();
        else polling.refresh();
    });

    older.addEventListener('click', async () => {
        if (!archive.hidden) {
            await pageArchive('before', older);
            return;
        }
        const id = selected;
        older.disabled = true;
        try {
            const data = await chat.request('/inbox', { query: { selected: id, before: first } });
            if (id !== selected) return;
            renderMessages(data.selected.messages, true);
            liveHasOlder = data.selected.has_older;
            if (archive.hidden) older.hidden = !liveHasOlder;
        } catch (failure) {
            chat.notice(error, failure.message || chat.strings.network);
        } finally {
            older.disabled = false;
        }
    });
    newer.addEventListener('click', () => pageArchive('after', newer));
    latest.addEventListener('click', () => {
        messageSearch.close(false, false);
        returnToLive();
        log.focus({ preventScroll: true });
        polling.refresh();
    });

    toggle.addEventListener('click', async () => {
        if (changingStatus || composer.isBusy()) return;
        const id = selected;
        changingStatus = true;
        toggle.disabled = true;
        try {
            await chat.request('/inbox/' + id + '/status', { body: { status: closed ? 'open' : 'closed' } });
            await polling.refresh();
        } catch (failure) {
            chat.notice(error, failure.message || chat.strings.network);
        } finally {
            toggle.disabled = false;
            changingStatus = false;
        }
    });

    const composer = chat.composer(form, async (body) => {
        if (quoting) body.set('reply_to', String(quoting));
        await chat.request('/inbox/' + selected + '/reply', { body });
        clearQuote();
        returnToLive(false);
        await polling.refresh();
        log.scrollTop = log.scrollHeight;
    });
    noteInput.addEventListener('input', () => { noteKey = ''; });
    noteForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const body = noteInput.value.trim();
        if (!body || !selected || savingNote) return;
        savingNote = noteButton.disabled = noteInput.readOnly = true;
        chat.notice(noteError);
        try {
            await chat.request('/inbox/' + selected + '/note', { body: { body, key: noteKey ||= chat.randomHex(16) } });
            noteInput.value = noteKey = '';
            await polling.refresh();
        } catch (failure) {
            chat.notice(noteError, failure.message || chat.strings.network);
        } finally {
            savingNote = noteButton.disabled = noteInput.readOnly = false;
        }
    });
    earlierNotes.addEventListener('click', async () => {
        const id = selected;
        earlierNotes.disabled = true;
        try {
            const result = await chat.request('/inbox/' + id + '/notes', { query: { before: firstNote } });
            if (selected === id) renderNotes(result, true);
        } catch (failure) {
            if (selected === id) chat.notice(noteError, failure.message || chat.strings.network);
        } finally {
            earlierNotes.disabled = false;
        }
    });
    form.querySelector('[data-clear-quote]').addEventListener('click', () => {
        clearQuote();
        composeInput.focus({ preventScroll: true });
    });
    if (!CSS.supports('field-sizing', 'content')) {
        const input = form.querySelector('textarea');
        function fitInput() {
            input.style.blockSize = '';
            if (input.value) input.style.blockSize = input.scrollHeight + 'px';
        }
        input.addEventListener('input', fitInput);
        form.addEventListener('reset', () => requestAnimationFrame(fitInput));
    }
    document.addEventListener('visibilitychange', () => polling.refresh());
    window.addEventListener('pagehide', polling.stop);
    window.addEventListener('pageshow', () => polling.refresh());
})();
