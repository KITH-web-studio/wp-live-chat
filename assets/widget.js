window.KithChat.mountWidget = (widget) => {
    'use strict';

    const chat = window.KithChat;
    const panel = widget.querySelector('.kith-panel');
    const launch = widget.querySelector('.kith-launch');
    const badge = widget.querySelector('[data-badge]');
    const minimize = widget.querySelector('[data-minimize]');
    const older = widget.querySelector('.kith-older');
    const log = widget.querySelector('.kith-log');
    const intro = widget.querySelector('[data-widget-intro]');
    const introDay = intro.querySelector('.kith-day');
    const greeting = intro.querySelector('[data-widget-greeting]');
    const form = widget.querySelector('.kith-compose');
    const contactForm = widget.querySelector('[data-kith-contact-form]');
    const contactError = contactForm.querySelector('.kith-notice');
    const contactSkip = contactForm.querySelector('[data-contact-skip]');
    const contactSave = contactForm.querySelector('button[type=submit]');
    const contactFields = Array.from(contactForm.querySelectorAll('[data-contact-field]'));
    const error = form.querySelector('.kith-notice');
    const state = widget.querySelector('[data-chat-state]');
    const offline = widget.querySelector('[data-chat-offline]');
    const hours = window.KithChatConfig.hours;
    const feedback = widget.querySelector('[data-chat-feedback]');
    const feedbackButtons = [...feedback.querySelectorAll('[data-feedback-rating]')];
    const isolatedTest = window.KithChatConfig.testMode && new URLSearchParams(window.location.search).get('kith-chat-test') === '1';
    const storageKey = window.KithChatConfig.sessionKey + (isolatedTest ? ':isolated' : '');
    const emailTokenPattern = /^[1-9][0-9]{0,18}\.[0-9]{1,10}\.[a-f0-9]{64}$/;

    let session = storedSession();
    let first = 0;
    let last = 0;
    let read = 0;
    let lastActivity = 0;
    let firstDay = '';
    let lastDay = '';
    let contact = null;
    let savingContact = false;
    let sending = false;
    let feedbackRound = null;
    let submittingFeedback = false;
    let hoursTimer;
    const emailToken = window.KithChatConfig.testMode
        ? null
        : new URLSearchParams(window.location.hash.slice(1)).get('kith-chat');
    let previousSession = null;

    if (emailTokenPattern.test(emailToken || '')) {
        previousSession = session;
        session = { token: emailToken, active: true };
        window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
    }

    const attachments = {
        preview: (id, signal) => chat.request('/visitor/files/' + id, { token: session.token, signal }),
        download: (id, button) => chat.download('/visitor/files/' + id, { token: session.token }, button, error),
    };
    attachments.images = window.KithChatImages.create(widget, attachments);

    function showContact(modes) {
        contact = modes;
        contactForm.hidden = !modes;
        contactFields.forEach((field) => {
            const mode = modes?.[field.dataset.contactField];
            const input = field.querySelector('input');
            field.hidden = !mode || mode === 'hidden';
            input.disabled = field.hidden;
            input.required = mode === 'required';
        });
        contactSkip.hidden = Object.values(modes || {}).includes('required');
        if (!modes) {
            contactForm.reset();
            chat.notice(contactError);
        }
    }

    async function saveContact(skip) {
        if (!contact || !session.token || savingContact) return;
        savingContact = true;
        polling.stop();
        contactSave.disabled = true;
        contactSkip.disabled = true;
        chat.notice(contactError);
        const values = new FormData(contactForm);
        let submitted = false;
        try {
            const result = await chat.request('/visitor/contact', {
                token: session.token,
                body: { name: values.get('name'), email: values.get('email'), skip },
            });
            showContact(result.contact);
            submitted = !skip && Boolean(values.get('name')?.trim() || values.get('email')?.trim());
            if (!panel.hidden) form.querySelector('textarea').focus({ preventScroll: true });
        } catch (failure) {
            if (failure.data?.contact) showContact(failure.data.contact);
            chat.notice(contactError, failure.message || chat.strings.network);
        } finally {
            savingContact = false;
            contactSave.disabled = false;
            contactSkip.disabled = false;
            await polling.refresh();
            if (submitted && !panel.hidden) log.scrollTop = log.scrollHeight;
        }
    }

    contactForm.addEventListener('submit', (event) => {
        event.preventDefault();
        saveContact(false);
    });
    contactSkip.addEventListener('click', () => saveContact(true));

    function storedSession() {
        try {
            const saved = JSON.parse((isolatedTest ? sessionStorage : localStorage).getItem(storageKey));
            if (saved && (/^[a-f0-9]{64}$/.test(saved.token) || emailTokenPattern.test(saved.token))) return saved;
        } catch {
            // A browser can block access to local storage.
        }
        return { token: '', active: false };
    }

    function saveSession() {
        try {
            (isolatedTest ? sessionStorage : localStorage).setItem(storageKey, JSON.stringify(session));
        } catch {
            // This session can still be used until the visitor leaves the page.
        }
    }

    function updateBadge(count) {
        badge.hidden = !count;
        badge.textContent = count > 99 ? '99+' : String(count);
        badge.setAttribute('aria-label', chat.strings.newMessages + ' ' + count);
    }

    function updateHours() {
        if (!hours) return;
        const offset = /^([+-])(\d{2}):(\d{2})$/.exec(hours.timezone);
        const date = offset ? new Date(Date.now() + (offset[1] === '-' ? -1 : 1) * (Number(offset[2]) * 60 + Number(offset[3])) * 60000) : new Date();
        const formatter = new Intl.DateTimeFormat('en-GB', {
            timeZone: offset ? 'UTC' : hours.timezone, weekday: 'short', hourCycle: 'h23', hour: '2-digit', minute: '2-digit',
        });
        const values = Object.fromEntries(formatter.formatToParts(date).map(part => [part.type, part.value]));
        const day = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].indexOf(values.weekday) + 1;
        const time = values.hour + ':' + values.minute;
        const worksToday = hours.days.includes(day);
        const worksYesterday = hours.days.includes(day === 1 ? 7 : day - 1);
        offline.hidden = hours.start < hours.end
            ? worksToday && time >= hours.start && time < hours.end
            : (worksToday && time >= hours.start) || (worksYesterday && time < hours.end);
    }

    function showFeedback(round, rating = '') {
        feedbackRound = round;
        feedback.hidden = round === null;
        feedback.querySelector('[data-feedback-question]').hidden = Boolean(rating);
        feedback.querySelector('[data-feedback-done]').hidden = !rating;
        feedbackButtons.forEach(button => { button.hidden = Boolean(rating); });
    }

    feedbackButtons.forEach(button => button.addEventListener('click', async () => {
        if (feedbackRound === null || submittingFeedback) return;
        const round = feedbackRound;
        const token = session.token;
        submittingFeedback = true;
        feedbackButtons.forEach(option => { option.disabled = true; });
        try {
            const result = await chat.request('/visitor/feedback', { token, body: { round, rating: button.dataset.feedbackRating } });
            if (feedbackRound === round && session.token === token) showFeedback(round, result.feedback);
        } catch (failure) {
            chat.notice(error, failure.message || chat.strings.network);
            polling.refresh();
        } finally {
            submittingFeedback = false;
            feedbackButtons.forEach(option => { option.disabled = false; });
        }
    }));

    function showHistoryStart(hasOlder) {
        older.hidden = !hasOlder;
        intro.hidden = hasOlder || greeting.hidden;
        const divider = log.querySelector(':scope > .kith-day');
        introDay.hidden = Boolean(divider);
        if (!intro.hidden && divider && divider.nextElementSibling !== intro) divider.after(intro);
    }

    function render(messages, { prepend = false, hasOlder } = {}) {
        const previousHeight = log.scrollHeight;
        const previousTop = log.scrollTop;
        const stickToEnd = !last || previousHeight - log.clientHeight - previousTop < 72;
        const fragment = document.createDocumentFragment();
        const today = new Date().toDateString();
        let day = prepend ? '' : lastDay;
        let startDay = '';
        for (const message of messages) {
            const date = new Date(message.created);
            const messageDay = date.toDateString();
            startDay ||= messageDay;
            if (day !== messageDay) {
                day = messageDay;
                const divider = document.createElement('p');
                divider.className = 'kith-day';
                divider.textContent = day === today ? chat.strings.today : date.toLocaleDateString(chat.locale);
                fragment.append(divider);
            }
            const node = chat.makeMessage(message, message.source === 'visitor' || Boolean(message.contact), attachments, true);
            first = first ? Math.min(first, message.id) : message.id;
            last = Math.max(last, message.id);
            fragment.append(node);
        }
        if (prepend) {
            if (day === firstDay) log.querySelector(':scope > .kith-day')?.remove();
            firstDay = startDay;
            log.prepend(fragment);
        } else {
            firstDay ||= startDay;
            lastDay = day;
            log.insertBefore(fragment, log.querySelector(':scope > [data-outgoing]'));
            log.querySelectorAll(':scope > [data-outgoing]').forEach((node) => {
                const id = Number(node.dataset.outgoing);
                if (id && id <= last) node.remove();
            });
        }
        if (hasOlder !== undefined) showHistoryStart(hasOlder);
        if (prepend) log.scrollTop = previousTop + log.scrollHeight - previousHeight;
        else if (stickToEnd) log.scrollTop = log.scrollHeight;
    }

    async function markRead(signal) {
        if (!last || last <= read || panel.hidden || document.hidden || signal?.aborted) return;
        if (log.scrollHeight - log.scrollTop - log.clientHeight > 72) return;
        const through = last;
        await chat.request('/visitor/read', { token: session.token, body: { through }, signal });
        if (!signal?.aborted) read = Math.max(through, read);
    }

    async function sync(signal) {
        const token = session.token;
        if (panel.hidden) {
            const data = await chat.request('/visitor/badge', { token, signal });
            if (!signal.aborted) updateBadge(data.unread);
            return;
        }

        let more;
        do {
            const after = last;
            const data = await chat.request('/visitor', { token, query: { after }, signal });
            if (signal.aborted) return;
            if (!session.active || previousSession) {
                session.active = true;
                previousSession = null;
                saveSession();
            }
            if (data.messages.length) lastActivity = Date.now();
            if (!after || data.messages.length) render(data.messages, { hasOlder: after ? undefined : data.has_older });
            if (!after && data.previous_contact) {
                log.append(chat.makeMessage({ source: 'contact', contact: data.previous_contact }, true, attachments, true));
                log.scrollTop = log.scrollHeight;
            }
            if (!savingContact) showContact(data.contact);
            showFeedback(data.status === 'closed' ? data.feedback_round : null, data.feedback);
            chat.notice(state, data.status === 'closed' ? chat.strings.closedHint : '');
            more = after && data.more;
        } while (more);
        updateBadge(0);
        await markRead(signal);
    }

    const polling = chat.poll(sync, () => {
        if (document.hidden || !session.token || sending) return 0;
        if (panel.hidden) return session.active ? 30000 : 0;
        return Date.now() - lastActivity < 120000 ? 5000 : 20000;
    }, (failure) => {
        if (failure.status === 404) {
            if (session.active) {
                if (emailTokenPattern.test(session.token)) chat.notice(error, chat.strings.chatLinkExpired);
                session = previousSession || { token: '', active: false };
                previousSession = null;
                saveSession();
                first = last = read = 0;
                firstDay = lastDay = '';
                log.querySelectorAll(':scope > [data-message], :scope > .kith-day').forEach((node) => node.remove());
                showHistoryStart(false);
                showContact(null);
                showFeedback(null);
                updateBadge(0);
                if (session.active) queueMicrotask(() => polling.refresh());
            } else {
                polling.stop();
            }
            return;
        }
        if (!panel.hidden) chat.notice(error, failure.message || chat.strings.network);
    });

    function setOpen(open, focusInput = false) {
        panel.hidden = !open;
        launch.hidden = open;
        launch.setAttribute('aria-expanded', String(open));
        if (open) {
            if (hours) {
                updateHours();
                hoursTimer = setInterval(updateHours, 60000);
            }
            lastActivity = Date.now();
            (focusInput ? form.querySelector('textarea') : panel).focus({ preventScroll: true });
        } else {
            clearInterval(hoursTimer);
            launch.focus({ preventScroll: true });
        }
        polling.refresh();
    }

    launch.addEventListener('click', (event) => setOpen(true, event.detail === 0));
    minimize.addEventListener('click', () => setOpen(false));
    panel.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !event.defaultPrevented) {
            event.preventDefault();
            setOpen(false);
        }
    });
    document.addEventListener('visibilitychange', () => polling.refresh());
    window.addEventListener('pagehide', polling.stop);
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && session.active) polling.refresh();
    });
    window.addEventListener('storage', (event) => {
        if (event.key !== storageKey) return;
        const latest = storedSession();
        if (session.token === latest.token) {
            session.active = latest.active;
            if (session.active) polling.refresh();
        } else if (!session.active && !session.token && latest.active) {
            session = latest;
            polling.refresh();
        }
    });

    older.addEventListener('click', async () => {
        older.disabled = true;
        try {
            const data = await chat.request('/visitor', { token: session.token, query: { before: first } });
            if (data.messages.length) render(data.messages, { prepend: true, hasOlder: data.has_older });
            else showHistoryStart(data.has_older);
        } catch (failure) {
            chat.notice(error, failure.message || chat.strings.network);
        } finally {
            older.disabled = false;
        }
    });

    log.addEventListener('scrollend', () => {
        markRead().catch(() => {});
    });

    function ensureSession() {
        if (session.token) return;
        const otherTab = storedSession();
        session = otherTab.token ? otherTab : { token: chat.randomHex(32), active: false };
        saveSession();
    }

    function showOutgoing(body) {
        const created = new Date().toISOString();
        const node = chat.makeMessage({ source: 'visitor', body: body.get('body'), created }, true, attachments, true);
        const attachment = body.get('attachment');
        if (attachment) {
            const name = document.createElement('span');
            name.className = 'kith-outgoing-attachment';
            name.textContent = attachment.name;
            node.querySelector('.kith-bubble').append(name);
        }
        const time = node.querySelector('.kith-time');
        time.hidden = true;
        const spinner = document.createElement('span');
        spinner.className = 'kith-outgoing-spinner';
        spinner.setAttribute('role', 'img');
        spinner.setAttribute('aria-label', chat.strings.sendingMessage);
        node.append(spinner);
        node.dataset.outgoing = '';
        log.append(node);
        log.scrollTop = log.scrollHeight;
        return { node, time, spinner };
    }

    chat.composer(form, async (body) => {
        if (contact && Object.values(contact).includes('required')) {
            contactForm.querySelector('input:required')?.focus({ preventScroll: true });
            throw new Error(chat.strings.contactRequired);
        }
        const page = new URL(window.location.href);
        const routing = new URLSearchParams();
        for (const key of window.KithChatConfig.pageQueryKeys ?? []) {
            if (page.searchParams.has(key)) routing.set(key, page.searchParams.get(key));
        }
        page.search = routing.toString();
        page.hash = '';
        body.set('page_url', page.href);
        body.set('page_title', document.title);
        body.set('visitor_locale', window.KithChatConfig.locale);
        const { node, time, spinner } = showOutgoing(body);
        sending = true;
        polling.stop();
        try {
            if (navigator.locks) {
                await navigator.locks.request(storageKey, ensureSession);
            } else {
                ensureSession();
            }
            const result = await chat.request('/visitor', { token: session.token, body });
            session.active = true;
            saveSession();
            lastActivity = Date.now();
            if (result.message <= last) {
                node.remove();
            } else {
                node.dataset.outgoing = String(result.message);
                spinner.remove();
                time.hidden = false;
            }
            if (result.assistant_pending) {
                chat.request('/visitor/assistant', {
                    token: session.token,
                    body: { message: result.message },
                }).then(() => polling.refresh()).catch(() => {});
            }
        } catch (failure) {
            node.remove();
            if (failure.data?.contact) showContact(failure.data.contact);
            throw failure;
        } finally {
            sending = false;
            polling.refresh();
        }
    }, { clearOnSend: true });
    if (emailTokenPattern.test(emailToken || '')) queueMicrotask(() => setOpen(true));
    else if (session.active) polling.refresh();
};
