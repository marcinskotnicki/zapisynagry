/* js/scripts.js — shared client behaviour. Plain DOM APIs, no dependencies. */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        initDateCascade();
        initCopyButtons();
        initHashHighlight();
        initRecaptchaV3();
        initPollDeadlinePreview();
        initBggSearchGuard();
        initDoubleSubmitGuard();
        initChat();
        initNavBurger();
        initTabScroll();
        initOptionGroups();
        initSecretFields();
        initVersionPick();
        initClubFilter();
        initSyncMode();
        initPollOthersLibrary();
    });

    // 1. New-event date cascade: fill in consecutive days from the first.
    function initDateCascade() {
        var dateInputs = Array.prototype.slice.call(
            document.querySelectorAll('input.day-date')
        );
        if (dateInputs.length < 2) return;

        var first = dateInputs[0];
        first.addEventListener('change', function () {
            if (!first.value) return;
            var base = new Date(first.value + 'T00:00:00');
            if (isNaN(base.getTime())) return;

            for (var i = 1; i < dateInputs.length; i++) {
                var d = new Date(base.getTime());
                d.setDate(d.getDate() + i);
                dateInputs[i].value = toISODate(d);
            }
        });
    }

    function toISODate(d) {
        var m = String(d.getMonth() + 1).padStart(2, '0');
        var day = String(d.getDate()).padStart(2, '0');
        return d.getFullYear() + '-' + m + '-' + day;
    }

    // 2. Copy-to-clipboard buttons.
    function initCopyButtons() {
        document.querySelectorAll('.copy-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var target = document.getElementById(btn.getAttribute('data-copy-target'));
                if (!target) return;
                target.select();
                if (navigator.clipboard) {
                    navigator.clipboard.writeText(target.value);
                } else {
                    document.execCommand('copy');
                }
            });
        });
    }

    // 3. Highlight the card a redirect or in-page link points at.
    function initHashHighlight() {
        function apply() {
            document.querySelectorAll('.game-card.active, .poll-card.active').forEach(function (n) {
                n.classList.remove('active');
            });
            if (location.hash.length < 2) return;
            var el = document.getElementById(location.hash.substring(1));
            if (el && (el.classList.contains('game-card') || el.classList.contains('poll-card'))) {
                el.classList.add('active');
            }
        }
        window.addEventListener('hashchange', apply);
        apply();
    }

    // 4. reCAPTCHA v3: mint a token at submit time (tokens expire quickly).
    function initRecaptchaV3() {
        var field = document.querySelector('input.recaptcha-v3-token');
        if (!field) return;
        var form = field.form;
        if (!form) return;

        var siteKey = field.getAttribute('data-sitekey') || '';
        var action  = field.getAttribute('data-action') || 'submit';
        var minting = false;

        form.addEventListener('submit', function (ev) {
            if (minting) return;
            if (typeof grecaptcha === 'undefined' || !siteKey) return;

            ev.preventDefault();
            minting = true;
            grecaptcha.ready(function () {
                grecaptcha.execute(siteKey, { action: action }).then(function (token) {
                    field.value = token;
                    form.submit();
                })['catch'](function () {
                    field.value = '';
                    form.submit();
                });
            });
        });
    }

    // 5. Poll deadline live preview (mirrors poll_deadline_from_hours() server-side).
    function initPollDeadlinePreview() {
        document.querySelectorAll('form[data-day-date]').forEach(function (form) {
            var startInput    = form.querySelector('input[name="start_time"]');
            var deadlineInput = form.querySelector('input[name="deadline_hours"]');
            var out           = form.querySelector('.poll-deadline-preview');
            if (!startInput || !deadlineInput || !out) return;

            var dayDate  = form.getAttribute('data-day-date') || '';
            var dayStart = form.getAttribute('data-day-start') || '';
            var graceMin = (parseFloat(form.getAttribute('data-grace-hours')) || 0) * 60;
            if (!dayDate || !dayStart) return;

            function update() {
                var deadlineHours = parseFloat(deadlineInput.value);
                if (!deadlineHours || deadlineHours <= 0) {
                    out.textContent = (window.APP_LANG && window.APP_LANG.pollNoAutoDeadline) || '';
                    return;
                }
                var startMin    = hhmmToMin(startInput.value);
                var dayStartMin = hhmmToMin(dayStart);
                if (startMin === null || dayStartMin === null) { out.textContent = ''; return; }

                var pivot  = dayStartMin - graceMin;
                var relMin = startMin < pivot ? startMin + 1440 : startMin;

                var base = new Date(dayDate + 'T00:00:00');
                if (isNaN(base.getTime())) { out.textContent = ''; return; }
                var startMoment = new Date(base.getTime());
                startMoment.setMinutes(startMoment.getMinutes() + relMin);

                var deadlineMoment = new Date(startMoment.getTime() - deadlineHours * 3600000);
                var now = new Date();
                if (deadlineMoment <= now) {
                    deadlineMoment = new Date(now.getTime() + 3600000);
                }

                var weekdays = (window.APP_LANG && window.APP_LANG.weekdays) || [];
                var template = (window.APP_LANG && window.APP_LANG.pollDeadlinePreview) || '';
                if (!template) { out.textContent = ''; return; }

                out.textContent = template
                    .replace('{date}', pad2(deadlineMoment.getDate()) + '.' + pad2(deadlineMoment.getMonth() + 1) + '.' + deadlineMoment.getFullYear())
                    .replace('{weekday}', weekdays[deadlineMoment.getDay()] || '')
                    .replace('{time}', pad2(deadlineMoment.getHours()) + ':' + pad2(deadlineMoment.getMinutes()));
            }

            startInput.addEventListener('input', update);
            deadlineInput.addEventListener('input', update);
            update();
        });
    }

    function hhmmToMin(s) {
        var m = /^(\d{1,2}):(\d{2})$/.exec(s || '');
        return m ? (parseInt(m[1], 10) * 60 + parseInt(m[2], 10)) : null;
    }

    function pad2(n) { return String(n).padStart(2, '0'); }

    // 6. BGG search guard: disable "search" until something is typed.
    // EVERY go=bgg button, deliberately: the add-game gate also starts with an
    // invisible copy of the search button (the one Enter "clicks"), and it must
    // be disabled with the visible one, or Enter on an empty box would search
    // for nothing. A disabled default button makes Enter do nothing at all.
    function initBggSearchGuard() {
        document.querySelectorAll('button[name="go"][value="bgg"]').forEach(function (btn) {
            var form = btn.form;
            if (!form) return;
            var nameInput = form.querySelector('input[name="name"]');
            if (!nameInput) return;

            function sync() {
                var empty = nameInput.value.trim() === '';
                btn.disabled = empty;
                btn.setAttribute('aria-disabled', empty ? 'true' : 'false');
            }
            nameInput.addEventListener('input', sync);
            sync();
        });
    }

    // 7. Double-submit guard: a second click cannot post the form twice.
    // Disabling is deferred so the clicked button's own name/value still
    // serialises; hooks 'submit' (fires only after validation passes) rather
    // than 'click'; and re-enables on a bfcache 'pageshow' restore.
    function initDoubleSubmitGuard() {
        if (document.documentElement.dataset.dsGuard === '1') return;
        document.documentElement.dataset.dsGuard = '1';

        document.addEventListener('submit', function (ev) {
            var form = ev.target;
            if (!form || form.tagName !== 'FORM') return;
            if (form.hasAttribute('data-allow-resubmit')) return;

            if (form.dataset.submitting === '1') {
                ev.preventDefault();
                ev.stopImmediatePropagation();
                return;
            }
            form.dataset.submitting = '1';

            window.setTimeout(function () {
                var controls = form.querySelectorAll(
                    'button[type="submit"], input[type="submit"], button:not([type])');
                for (var i = 0; i < controls.length; i++) {
                    controls[i].disabled = true;
                    controls[i].setAttribute('aria-busy', 'true');
                }
                form.classList.add('is-submitting');
            }, 0);
        });

        window.addEventListener('pageshow', function (ev) {
            if (!ev.persisted) return;
            var forms = document.querySelectorAll('form[data-submitting="1"], form.is-submitting');
            for (var i = 0; i < forms.length; i++) {
                var f = forms[i];
                delete f.dataset.submitting;
                f.classList.remove('is-submitting');
                var controls = f.querySelectorAll(
                    'button[type="submit"], input[type="submit"], button:not([type])');
                for (var j = 0; j < controls.length; j++) {
                    controls[j].disabled = false;
                    controls[j].removeAttribute('aria-busy');
                }
            }
        });
    }

    // 8. Chat panel: open/close, poll for new messages, post, load earlier.
    // Messages are built with createElement/textContent, never innerHTML —
    // every line is untrusted visitor input.
    function initChat() {
        var toggle = document.getElementById('chat-toggle');
        var panel  = document.getElementById('chat-panel');
        if (!toggle || !panel || !window.APP_CHAT) return;

        var list    = document.getElementById('chat-messages');
        var form    = document.getElementById('chat-form');
        var earlier = document.getElementById('chat-earlier');
        var errBox  = document.getElementById('chat-error');
        var input   = document.getElementById('chat-message');
        var nameIn  = document.getElementById('chat-name');
        var L       = window.APP_LANG || {};

        var lastId   = 0;
        var oldestId = 0;
        var timer    = null;
        var loaded   = false;

        function fmt(tpl, fallback) { return tpl || fallback; }

        /* ---- "New messages" marker -------------------------------------
         * One number: the id of the newest message this person has seen.
         * Kept in localStorage (per browser; keyed by account so two people
         * sharing a computer do not clear each other's marker) and, for
         * members, on the account as well — the larger of the two wins. */
        var C       = window.APP_CHAT;
        var badge   = document.getElementById('chat-badge');
        var seenKey = 'chatSeen' + (C.member ? ':' + (C.who || 0) : '');
        function readSeen() {
            try { return parseInt(window.localStorage.getItem(seenKey) || '0', 10) || 0; }
            catch (e) { return 0; }   // private mode / storage blocked
        }
        var seen = Math.max(C.seen || 0, readSeen());

        function isOpen() { return panel.classList.contains('is-open'); }

        function showBadge(n) {
            if (!badge) return;
            if (C.unread === 'off' || n <= 0 || isOpen()) {
                badge.hidden = true;
                badge.textContent = '';
                toggle.classList.remove('has-unread');
                return;
            }
            badge.hidden = false;
            toggle.classList.add('has-unread');
            // 'dot' says only THAT there is something; 'count' says how much.
            badge.textContent = C.unread === 'count' ? (n > 99 ? '99+' : String(n)) : '';
        }

        // Everything up to $id has now been on screen.
        function markSeen(id) {
            showBadge(0);
            if (!id || id <= seen) return;
            seen = id;
            try { window.localStorage.setItem(seenKey, String(id)); } catch (e) { /* ignore */ }
            // Members: also on the account (other devices; and it re-arms the
            // 'once' emails). Fire and forget — a lost one is caught next time.
            if (C.member && C.csrf) {
                var fd = new FormData();
                fd.append('action', 'seen');
                fd.append('id', String(id));
                fd.append('csrf', C.csrf);
                fetch('chat.php', { method: 'POST', body: fd, credentials: 'same-origin' })['catch'](function () {});
            }
        }

        /* Another tab may have read the chat since this one last looked: the
         * marker in localStorage is shared, the copy in `seen` is not. Without
         * catching up first, a tab left open in the background kept asking
         * "anything after <what I knew when I loaded>?" and lit the dot for
         * messages already read elsewhere. (Members were covered by the
         * account's marker on the server; guests have only this one.) */
        function syncSeen() {
            var stored = readSeen();
            if (stored > seen) seen = stored;
        }

        function checkUnread() {
            // Not while reading the chat (it is all on screen), and not in a
            // background tab nobody is looking at.
            if (C.unread === 'off' || isOpen() || document.hidden) return;
            syncSeen();
            fetch('chat.php?action=unread&after=' + encodeURIComponent(seen), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) { if (d && d.ok) showBadge(d.count); })
                ['catch'](function () { /* transient: the next check retries */ });
        }

        function renderMessage(m, prepend) {
            var line = document.createElement('p');
            line.className = 'chat-msg' + (m.admin ? ' chat-msg-admin' : (m.user ? ' chat-msg-user' : ''));
            line.setAttribute('data-id', m.id);

            var who = document.createElement('span');
            who.className = 'chat-msg-name';
            who.textContent = m.name;

            var when = document.createElement('span');
            when.className = 'chat-msg-time';
            when.textContent = ' (' + m.at + '): ';

            var body = document.createElement('span');
            body.className = 'chat-msg-body';
            body.textContent = m.message;

            line.appendChild(who);
            line.appendChild(when);
            line.appendChild(body);

            if (prepend) { list.insertBefore(line, list.firstChild); }
            else { list.appendChild(line); }
        }

        function atBottom() {
            var log = document.getElementById('chat-log');
            return log.scrollHeight - log.scrollTop - log.clientHeight < 40;
        }
        function scrollDown() {
            var log = document.getElementById('chat-log');
            log.scrollTop = log.scrollHeight;
        }

        function showError(msg) {
            if (!errBox) return;
            errBox.textContent = msg;
            errBox.hidden = !msg;
        }

        // $historic says whether this response can speak about what came BEFORE
        // what is on screen. The initial load and "load earlier" can; a poll
        // cannot — it only ever reports what arrived since, and a quiet poll
        // returns nothing at all, which would otherwise read as "no history"
        // and hide the button every few seconds.
        function apply(data, prepend, historic) {
            if (!data || !data.ok) return;
            var msgs = data.messages || [];
            if (prepend) {
                // Reverse so repeated insertBefore keeps their original order.
                for (var i = msgs.length - 1; i >= 0; i--) renderMessage(msgs[i], true);
            } else {
                for (var j = 0; j < msgs.length; j++) renderMessage(msgs[j], false);
            }
            if (msgs.length) {
                if (!oldestId || msgs[0].id < oldestId) oldestId = msgs[0].id;
                var newest = msgs[msgs.length - 1].id;
                if (newest > lastId) lastId = newest;
            }
            if (typeof data.lastId === 'number' && data.lastId > lastId) lastId = data.lastId;
            if (earlier && historic) earlier.hidden = !data.more;
        }

        function load() {
            var wasDown = atBottom();
            fetch('chat.php?action=fetch', { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    apply(d, false, true);
                    loaded = true;
                    markSeen(lastId);
                    if (!(d.messages || []).length && L.chatEmpty) {
                        var p = document.createElement('p');
                        p.className = 'chat-empty';
                        p.textContent = L.chatEmpty;
                        list.appendChild(p);
                    }
                    scrollDown();
                })['catch'](function () { showError(fmt(L.chatFailed, '')); });
        }

        function poll() {
            if (!loaded) return;
            var wasDown = atBottom();
            fetch('chat.php?action=fetch&after=' + encodeURIComponent(lastId),
                  { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    var before = lastId;
                    apply(d, false, false);
                    if (isOpen()) markSeen(lastId);
                    // Only auto-scroll if they were already at the bottom —
                    // yanking the view while someone reads back is worse than
                    // making them scroll.
                    if (lastId > before && wasDown) scrollDown();
                })['catch'](function () { /* transient: the next tick retries */ });
        }

        function start() {
            stop();
            timer = window.setInterval(poll, window.APP_CHAT.refresh);
        }
        function stop() {
            if (timer) { window.clearInterval(timer); timer = null; }
        }

        // Hand over from the `hidden` attribute to a class. The attribute is the
        // no-JS fallback and maps to `display: none`, which cannot be animated;
        // from here the panel is driven by .is-open so it can slide.
        panel.removeAttribute('hidden');

        // One implementation of each direction, so the toggle button and the
        // click-outside handler can never drift apart.
        function openChat() {
            panel.classList.add('is-open');
            document.body.classList.add('chat-open');
            toggle.setAttribute('aria-expanded', 'true');
            /* Reopening: fetch what arrived while the panel was closed NOW,
             * not at the next refresh tick. The poll stops while the panel is
             * closed, so before this the reopened panel showed the old list —
             * and closing it again within the refresh interval left those new
             * messages unread, so the dot came straight back over a chat that
             * had looked as if it held nothing new. markSeen() covers what is
             * already on screen; the poll marks the rest when it lands (it
             * checks the panel is still open). */
            if (!loaded) load(); else { scrollDown(); markSeen(lastId); poll(); }
            start();
        }
        function closeChat() {
            panel.classList.remove('is-open');
            document.body.classList.remove('chat-open');
            toggle.setAttribute('aria-expanded', 'false');
            // Polling stops with the panel: an idle background tab should not
            // keep hitting the server every few seconds.
            stop();
        }

        toggle.addEventListener('click', function () {
            if (panel.classList.contains('is-open')) closeChat(); else openChat();
        });

        // The marker: one check when the page loads — only if the page was
        // rendered with something newer than what this person has seen — and
        // then every few minutes, if the admin set an interval.
        if (C.unread !== 'off') {
            if ((C.lastId || 0) > seen) checkUnread();
            if (C.unreadPoll > 0) window.setInterval(checkUnread, C.unreadPoll);

            /* Read in another tab of this browser: catch up straight away.
             * Nothing to ask the server if the dot is not even showing.
             * (The storage event fires only in the OTHER tabs.) */
            window.addEventListener('storage', function (ev) {
                if (ev.key !== seenKey) return;
                syncSeen();
                if (toggle.classList.contains('has-unread')) checkUnread();
            });
            /* Coming back to a tab whose dot may be out of date — it is not
             * re-checked while hidden. Again only when it is showing. */
            document.addEventListener('visibilitychange', function () {
                if (!document.hidden && toggle.classList.contains('has-unread')) checkUnread();
            });
        }

        // Optional: a click anywhere outside closes the panel.
        //
        // Bound on mousedown rather than click so a click that STARTS inside
        // the panel and ends outside — dragging to select a message, or
        // releasing off a button — is not treated as clicking away.
        //
        // The toggle is excluded, or its own handler would reopen what this
        // just closed.
        if (window.APP_CHAT.closeOutside) {
            document.addEventListener('mousedown', function (ev) {
                if (!panel.classList.contains('is-open')) return;
                if (panel.contains(ev.target) || toggle.contains(ev.target)) return;
                closeChat();
            });
        }

        if (earlier) {
            earlier.addEventListener('click', function () {
                if (!oldestId) return;
                var log = document.getElementById('chat-log');
                var before = log.scrollHeight;
                fetch('chat.php?action=older&before=' + encodeURIComponent(oldestId),
                      { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        apply(d, true, true);
                        // Hold the reading position: without this, inserting
                        // above jumps the view to a different message.
                        log.scrollTop = log.scrollHeight - before;
                    })['catch'](function () { showError(fmt(L.chatFailed, '')); });
            });
        }

        // Brief cool-off after sending. This is about someone hammering the
        // button because their message has not shown up yet, not about bots —
        // the server-side anti-bot check is the real gate.
        var sendBtn  = form ? form.querySelector('.chat-send') : null;
        var coolTimer = null;
        function coolOff() {
            var ms = window.APP_CHAT.sendDelay;
            if (!sendBtn || !ms) return;
            // Drive the CSS countdown from the admin's actual setting, so the
            // bar finishes exactly when the button comes back rather than at
            // some fixed guess.
            sendBtn.style.setProperty('--chat-cooloff', (ms / 1000) + 's');
            sendBtn.disabled = true;
            if (coolTimer) window.clearTimeout(coolTimer);
            coolTimer = window.setTimeout(function () {
                sendBtn.disabled = false;
                coolTimer = null;
            }, ms);
        }

        if (form) {
            form.addEventListener('submit', function (ev) {
                ev.preventDefault();
                showError('');
                var body = (input.value || '').trim();
                // Nothing was sent, so nothing to wait for — starting the
                // cool-off here would punish a stray click on an empty box.
                if (!body) return;
                coolOff();
                var fd = new FormData(form);
                fetch('chat.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        if (d && d.ok) {
                            input.value = '';
                            // Poll immediately rather than rendering the reply
                            // locally: one code path builds the list, so a
                            // message can never appear twice or out of order.
                            poll();
                            scrollDown();
                            // The anti-bot timestamp is single-use per render;
                            // refresh it so a second message isn't rejected.
                            var ts = form.querySelector('input[name="af_ts"]');
                            if (ts) ts.value = Math.floor(Date.now() / 1000);
                        } else {
                            var code = d && d.error;
                            // Refused: release the button at once so they can
                            // correct it, rather than sitting out a wait for a
                            // message that never posted.
                            if (sendBtn) {
                                if (coolTimer) { window.clearTimeout(coolTimer); coolTimer = null; }
                                sendBtn.disabled = false;
                            }
                            showError(code === 'name'  ? fmt(L.chatErrName, '')
                                    : code === 'empty' ? fmt(L.chatErrEmpty, '')
                                    : code === 'long'  ? fmt(L.chatErrLong, '')
                                    : fmt(L.chatFailed, ''));
                        }
                    })['catch'](function () {
                        if (sendBtn) {
                            if (coolTimer) { window.clearTimeout(coolTimer); coolTimer = null; }
                            sendBtn.disabled = false;
                        }
                        showError(fmt(L.chatFailed, ''));
                    });
            });
        }
    }

    // 9. Mobile nav toggle. The panel is plain CSS below the breakpoint; this
    // only flips the class and keeps aria-expanded honest.
    function initNavBurger() {
        var burger = document.getElementById('nav-burger');
        var nav    = document.getElementById('topnav');
        if (!burger || !nav) return;

        burger.addEventListener('click', function () {
            var open = nav.classList.toggle('is-open');
            burger.setAttribute('aria-expanded', open ? 'true' : 'false');
        });

        // Close on Escape: a panel that covers the page needs a way out that
        // isn't hunting for the button again.
        document.addEventListener('keydown', function (ev) {
            if (ev.key !== 'Escape') return;
            if (!nav.classList.contains('is-open')) return;
            nav.classList.remove('is-open');
            burger.setAttribute('aria-expanded', 'false');
            burger.focus();
        });

        // Resizing past the breakpoint leaves the class set but the panel
        // styled as a normal inline row; clearing it keeps aria-expanded from
        // claiming "open" for a menu that no longer exists.
        window.addEventListener('resize', function () {
            if (window.innerWidth > 700 && nav.classList.contains('is-open')) {
                nav.classList.remove('is-open');
                burger.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // 10. Scroll affordance for the tab strips (day tabs, event tabs).
    // CSS cannot ask whether an element overflows, so the arrows are toggled
    // from here — they appear only when there is really something to scroll to,
    // and each one hides again once that end is reached.
    function initTabScroll() {
        var wraps = document.querySelectorAll('.tab-scroll');
        if (!wraps.length) return;

        for (var i = 0; i < wraps.length; i++) {
            (function (wrap) {
                var strip = wrap.querySelector('.day-tabs, .event-tabs, .tabs');
                if (!strip) return;

                function sync() {
                    // A 2px tolerance: fractional layout widths mean scrollLeft
                    // rarely lands exactly on the maximum, which would otherwise
                    // leave the right arrow lit at the very end.
                    var max = strip.scrollWidth - strip.clientWidth;
                    wrap.classList.toggle('can-scroll-left', strip.scrollLeft > 2);
                    wrap.classList.toggle('can-scroll-right', strip.scrollLeft < max - 2);
                }

                // Two escalating steps for a strip that does not fit, decided
                // here because CSS cannot ask whether an element overflows.
                //
                //   1. .tab-scroll-wide — let the strip use the whole window
                //      rather than the narrower content column. Padding puts the
                //      first tab back under the content's left edge, so nothing
                //      looks shunted sideways; only the room it may scroll
                //      through grows. For a lot of clubs this alone is enough.
                //   2. .tab-scroll-over — still too narrow even then, so it
                //      scrolls. The day tabs stop WRAPPING at this point:
                //      wrapping to four rows is worse than one scrolling row,
                //      but wrapping is right for the handful of days most clubs
                //      have, which is why it is not the default.
                //
                // Measured with the classes OFF first, so the answer is about
                // the content and not about a state left over from last time —
                // otherwise a strip that widened once would stay wide forever,
                // including after a resize that made room again.
                function widen(on) {
                    if (!on) {
                        wrap.classList.remove('tab-scroll-wide');
                        wrap.style.marginLeft = wrap.style.marginRight = '';
                        wrap.style.paddingLeft = wrap.style.paddingRight = '';
                        return;
                    }
                    /* Pixel values measured here rather than `width: 100vw` in
                     * CSS: 100vw INCLUDES the vertical scrollbar, so on a normal
                     * desktop page it overshoots by ~15px and gives the whole
                     * document a horizontal scrollbar. documentElement.clientWidth
                     * excludes it, so this lands exactly on the visible width.
                     *
                     * The negative margins pull the box out to the window edges;
                     * the matching padding puts the first tab back under the
                     * content's left edge, so nothing looks shunted sideways —
                     * only the room the strip may scroll through grows. */
                    var docW = document.documentElement.clientWidth;
                    var r = wrap.getBoundingClientRect();
                    var leftGap = Math.max(0, Math.round(r.left));
                    var rightGap = Math.max(0, Math.round(docW - r.right));
                    wrap.classList.add('tab-scroll-wide');
                    wrap.style.marginLeft = -leftGap + 'px';
                    wrap.style.marginRight = -rightGap + 'px';
                    wrap.style.paddingLeft = leftGap + 'px';
                    wrap.style.paddingRight = rightGap + 'px';
                }

                /* How wide the tabs would be on ONE line.
                 *
                 * scrollWidth cannot answer that for a strip that WRAPS: a
                 * wrapped strip reports scrollWidth == clientWidth however many
                 * rows it has spilled onto, so overflow looks like a perfect
                 * fit. The day tabs and the admin nav both wrap by default, so
                 * measuring that way silently did nothing for them and only
                 * ever worked for the event tabs, which never wrap.
                 *
                 * Summing the children answers it in either state, which also
                 * means fit() gives the same verdict before and after the
                 * classes it is deciding about are applied. */
                function naturalWidth() {
                    var kids = strip.children;
                    if (!kids.length) return 0;
                    var total = 0;
                    for (var k = 0; k < kids.length; k++) {
                        total += kids[k].getBoundingClientRect().width;
                    }
                    // The flex gap between them counts too, or a strip that is
                    // a few pixels over reads as fitting.
                    var cs = window.getComputedStyle(strip);
                    var gap = parseFloat(cs.columnGap || cs.gap || 0) || 0;
                    return total + gap * (kids.length - 1);
                }

                function fit() {
                    // Cleared before measuring, so the answer is about the
                    // content and not about a state left over from last time —
                    // otherwise a strip that widened once would stay wide even
                    // after a resize made room again.
                    widen(false);
                    wrap.classList.remove('tab-scroll-over');
                    if (naturalWidth() <= strip.clientWidth) return;

                    widen(true);
                    // Re-measured once the widening has landed: the strip is
                    // bigger now, and that may already be enough.
                    if (naturalWidth() <= strip.clientWidth) return;

                    wrap.classList.add('tab-scroll-over');
                }

                strip.addEventListener('scroll', sync);
                // The day tabs WRAP on desktop and only scroll on mobile, so the
                // answer changes with the viewport, not just with the content.
                window.addEventListener('resize', function () {
                    fit();
                    sync();
                });

                // Bring the CURRENT tab into view. On a phone showing four of
                // ten days, picking day seven reloads to a strip scrolled back
                // to day one — the tab you just chose is off-screen, and there
                // is nothing to say the strip moves at all.
                //
                // scrollLeft is set directly rather than using
                // scrollIntoView(): that scrolls every scrollable ancestor,
                // including the window, so landing on a day would also jump the
                // page down to the tab strip. This moves the strip and nothing
                // else.
                function centreActive() {
                    // Only when it actually scrolls: on desktop the strip wraps
                    // instead, and nudging scrollLeft there does nothing useful.
                    if (strip.scrollWidth <= strip.clientWidth) return;
                    // .tab-active is the admin panel's; class matching is by
                    // whole token, so this does not also catch .day-tab-active.
                    var active = strip.querySelector('.day-tab-active, .event-tab-active, .tab-active');
                    if (!active) return;

                    // Rect deltas rather than offsetLeft: offsetLeft is measured
                    // from the offsetParent, which is whatever happens to be
                    // positioned nearby and is not reliably the strip.
                    var sr = strip.getBoundingClientRect();
                    var ar = active.getBoundingClientRect();
                    // Centre it, then clamp — a tab near either end cannot be
                    // centred, and asking for it would leave a gap.
                    var delta = (ar.left - sr.left) - (sr.width - ar.width) / 2;
                    strip.scrollLeft = Math.max(0, Math.min(strip.scrollLeft + delta,
                                                            strip.scrollWidth - strip.clientWidth));
                    sync();
                }

                // fit() BEFORE centreActive(): widening or switching to a
                // scrolling row changes clientWidth, and centring against the
                // pre-widening measurement would aim at the wrong place.
                fit();
                centreActive();
                sync();
            })(wraps[i]);
        }
    }

    // 11. Options accordion: only one group open at a time.
    // <details name="..."> already does this natively in current browsers; this
    // is the fallback for ones that ignore the attribute, and is a no-op where
    // the browser has already closed the siblings itself.
    function initOptionGroups() {
        var groups = document.querySelectorAll('details.opt-group[name]');
        if (groups.length < 2) return;

        for (var i = 0; i < groups.length; i++) {
            groups[i].addEventListener('toggle', function () {
                if (!this.open) return;
                for (var j = 0; j < groups.length; j++) {
                    if (groups[j] !== this && groups[j].open) groups[j].open = false;
                }
            });
        }
    }

    /* 16. "Only from my library" depends on "let others add games".
     *
     * With nobody else allowed to add, restricting what they may add says
     * nothing — so the box is hidden until the one above it is ticked, rather
     * than sitting there looking like a setting that does something.
     *
     * Unticked as well as hidden: a box the proposer cannot see must not go on
     * quietly carrying a choice they made and then reversed. The server does
     * not rely on this — poll_others_from_library() checks allow_others_add
     * itself, whatever the form sent.
     */
    function initPollOthersLibrary() {
        var boxes = document.querySelectorAll('.field-others_library');
        for (var i = 0; i < boxes.length; i++) {
            (function (wrap) {
                var form = wrap.closest ? wrap.closest('form') : null;
                if (!form) return;
                var master = form.querySelector('input[name="allow_others"]');
                var check  = wrap.querySelector('input[name="others_library"]');
                if (!master || !check) return;

                function apply() {
                    wrap.hidden = !master.checked;
                    if (!master.checked) check.checked = false;
                }
                master.addEventListener('change', apply);
                apply();
            })(boxes[i]);
        }
    }

    /* 15. The sync form's confirmation only belongs to the mode that deletes.
     *
     * Asking somebody to tick "I understand games will be removed" before an
     * add-only sync is both untrue and the kind of prompt people learn to click
     * through. So the box appears for the destructive mode and is hidden —
     * and unticked, and un-required — for the other two.
     *
     * The server does not rely on any of this: it demands the confirmation for
     * the deleting mode regardless of what the form sent.
     */
    function initSyncMode() {
        var boxes = document.querySelectorAll('.js-sync-confirm');
        for (var i = 0; i < boxes.length; i++) {
            (function (wrap) {
                var form = wrap.closest ? wrap.closest('form') : null;
                if (!form) return;
                var select = form.querySelector('select[name="mode"]');
                var check  = wrap.querySelector('input[type="checkbox"]');
                if (!select || !check) return;
                /* A LIST now, not a single mode: both the full sync and the
                 * purge destroy something. It comes from the server so this
                 * cannot drift out of step with what the server demands. */
                var danger = (wrap.getAttribute('data-danger-modes') || 'full').split(' ');

                /* The warning above the form is written per mode, so it says
                 * what THIS choice will actually do rather than describing the
                 * most destructive possibility to everybody. */
                var warns = form.querySelectorAll('.js-sync-warn [data-mode]');
                /* "filling in details never overwrites your corrections" is
                 * simply untrue of a purge, which replaces everything on
                 * purpose — so it goes away for that mode. */
                var fillNote = form.querySelector('.js-sync-fillnote');

                function apply() {
                    var risky = (danger.indexOf(select.value) !== -1);
                    wrap.hidden = !risky;
                    check.required = risky;
                    // Unticked when hidden, so a previous choice cannot be
                    // carried invisibly into a later submission.
                    if (!risky) check.checked = false;

                    for (var w = 0; w < warns.length; w++) {
                        warns[w].hidden = (warns[w].getAttribute('data-mode') !== select.value);
                    }
                    if (fillNote) fillNote.hidden = (select.value === 'purge');
                }
                select.addEventListener('change', apply);
                apply();
            })(boxes[i]);
        }
    }

    /* 13b. "Working…" state for forms that take a noticeable time.
     *
     * The BGG collection sync is the reason this exists. BGG builds a
     * collection on demand and answers "queued" until it is ready, so the
     * request legitimately sits there for ten seconds or more. With no feedback
     * the page just looks stuck, and the natural response — pressing the button
     * again — starts a SECOND sync of the same collection, which is both slower
     * and more requests at an endpoint that is already making us wait.
     *
     * Opt-in per form (.js-busy) rather than applied to every submit: almost
     * every other form on the site answers instantly, and a spinner that
     * flashes for 40ms is noise.
     *
     * The button is disabled AFTER the browser has taken the submission (hence
     * the timeout): disabling it synchronously inside the handler can cancel
     * the submit in some browsers, and would drop the button's own name/value
     * if it ever had one. Nothing here prevents the submit — if the script
     * fails, the form still works exactly as it did before.
     */
    var busyForms = document.querySelectorAll('form.js-busy');
    for (var bf = 0; bf < busyForms.length; bf++) {
        (function (form) {
            form.addEventListener('submit', function () {
                var btn = form.querySelector('button[type="submit"], button:not([type])');
                if (!btn || btn.disabled) return;
                // Let the submission start, then show it is under way.
                window.setTimeout(function () {
                    var busyText = btn.getAttribute('data-busy-label');
                    if (busyText) btn.textContent = busyText;
                    btn.classList.add('is-busy');
                    // Blocks the second press. The page is replaced by the
                    // response when the request finishes, so nothing needs to
                    // undo this.
                    btn.disabled = true;
                }, 0);
            });
        })(busyForms[bf]);
    }

    /* 14. Filter the club shelf when picking a game for a table or a poll.
     *
     * Hides rows that do not match what is typed. Local only — no request — so
     * a club with a cabinet full of games can find one without paging.
     *
     * The box is REVEALED here rather than shown by the template: with
     * JavaScript off it would be a search field that does nothing, which is
     * worse than no field, and the full list is perfectly usable without it.
     *
     * Matching is case- and accent-insensitive where the browser supports it,
     * because "Zolw" should find "Żółw" — a Polish club typing without
     * diacritics is the normal case, not an edge one.
     */
    function initClubFilter() {
        var boxes = document.querySelectorAll('.js-club-filter');
        for (var i = 0; i < boxes.length; i++) {
            (function (box) {
                var wrap = box.closest ? box.closest('.club-filter') : null;
                /* WHICH list to filter. Originally this only ever ran on the
                 * game-picker, so the list was hardcoded. The same box now sits
                 * above the library pages, the club shelf and a member's own
                 * shelf, so the wrapper names its list — falling back to the
                 * picker's, which is what every existing caller means. */
                var sel  = wrap ? (wrap.getAttribute('data-filter-list') || '.club-pick-list')
                                : '.club-pick-list';
                var list = document.querySelector(sel);
                if (!wrap || !list) return;
                var none = wrap.querySelector('.js-club-filter-none');
                var rows = list.querySelectorAll('.lib-item');
                wrap.hidden = false;

                /* NFD strips combining accents, which covers ą ć ę ń ó ś ź ż —
                 * but NOT ł, which is its own letter (U+0142) rather than an
                 * l with a mark, so decomposition leaves it untouched and
                 * "zolw" would never find "żółw". The same list of Polish
                 * letters is folded server-side for the library's alphabet
                 * index; the explicit pairs below are the ones NFD misses. */
                var FOLD_PAIRS = [['\u0142', 'l'], ['\u0141', 'l'],
                                  ['\u00f8', 'o'], ['\u00d8', 'o'],
                                  ['\u00df', 'ss'], ['\u0111', 'd'], ['\u0110', 'd']];
                function fold(str) {
                    str = (str || '').toLowerCase();
                    for (var f = 0; f < FOLD_PAIRS.length; f++) {
                        str = str.split(FOLD_PAIRS[f][0]).join(FOLD_PAIRS[f][1]);
                    }
                    // normalize() is absent on very old browsers; without it the
                    // filter still works, just accent-sensitively.
                    if (String.prototype.normalize) {
                        str = str.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
                    }
                    return str;
                }

                // The name is read once per row rather than on every keystroke.
                var names = [];
                for (var r = 0; r < rows.length; r++) {
                    var nameEl = rows[r].querySelector('.lib-name');
                    names.push(fold(nameEl ? nameEl.textContent : rows[r].textContent));
                }

                function apply() {
                    var q = fold(box.value).trim();
                    var shown = 0;
                    for (var r = 0; r < rows.length; r++) {
                        var hit = (q === '' || names[r].indexOf(q) !== -1);
                        rows[r].hidden = !hit;
                        if (hit) shown++;
                    }
                    if (none) none.hidden = (shown !== 0);
                }

                box.addEventListener('input', apply);
                // 'input' misses nothing modern, but keyup covers older mobile
                // keyboards that fire it late.
                box.addEventListener('keyup', apply);
            })(boxes[i]);
        }
    }

    /* 13. "Choose version" on the add-a-game and add-a-candidate forms. The
     * editions are already in the page, each carrying its title and cover as
     * data- attributes, so picking one is a local edit: it writes the title into
     * the name box and the cover into the hidden thumbnail field, then closes.
     *
     * Deliberately NOT a round trip. The panel sits inside the game form, and
     * reloading to apply a choice would throw away whatever the proposer had
     * already typed into the other fields.
     *
     * With JavaScript off the panel simply never opens, and the form works
     * exactly as it did before the button existed — the name is BGG's, which is
     * the same result as choosing "no particular edition". */
    function initVersionPick() {
        var blocks = document.querySelectorAll('.field-versionpick');
        for (var i = 0; i < blocks.length; i++) {
            (function (block) {
                var panel  = block.querySelector('.verpick');
                var open   = block.querySelector('.js-verpick-open');
                var ok     = block.querySelector('.js-verpick-ok');
                var cancel = block.querySelector('.js-verpick-cancel');
                if (!panel || !open || !ok) return;

                // The fields it writes into live in the surrounding form, not
                // in this block.
                var form = block.closest ? block.closest('form') : null;
                if (!form) return;
                var nameField = form.querySelector('input[name="name"]');
                if (!nameField) return;

                open.addEventListener('click', function () {
                    panel.hidden = !panel.hidden;
                });
                if (cancel) {
                    cancel.addEventListener('click', function () { panel.hidden = true; });
                }
                ok.addEventListener('click', function () {
                    var chosen = panel.querySelector('input[name="verpick"]:checked');
                    if (chosen) {
                        var title = chosen.getAttribute('data-title') || '';
                        var thumb = chosen.getAttribute('data-thumb') || '';
                        if (title !== '') nameField.value = title;
                        /* Only when the form is carrying a locked BGG image —
                         * a manual game's picture is chosen from the radio grid
                         * instead, and writing to a field that is not there
                         * would silently do nothing. */
                        var thumbField = form.querySelector('input[type="hidden"][name="thumbnail"]');
                        if (thumbField && thumb !== '') {
                            thumbField.value = thumb;
                            var preview = form.querySelector('.field-thumbnail img');
                            if (preview) preview.src = thumb;
                        }
                    }
                    panel.hidden = true;
                });
            })(blocks[i]);
        }
    }

    // 12. Credential fields show a row of stars when a value is stored. Select
    // it on focus so typing replaces it, instead of making the admin delete the
    // stars by hand first.
    function initSecretFields() {
        var fields = document.querySelectorAll('input.secret-field');
        for (var i = 0; i < fields.length; i++) {
            fields[i].addEventListener('focus', function () {
                if (/^\*+$/.test(this.value)) this.select();
            });
        }
    }

})();

/* "More options" on a shortened game or poll form (option simple_forms, toggle
 * mode): show the hidden advanced fields and drop the link. Delegated, so it
 * works on any form that carries it. Without JavaScript the fields simply stay
 * hidden — and are still sent, with their defaults. */
document.addEventListener('click', function (ev) {
    var link = ev.target.closest ? ev.target.closest('[data-form-more]') : null;
    if (!link) return;
    ev.preventDefault();
    var form = link.closest('form');
    if (form) form.classList.remove('form-simple');
    var wrap = link.closest('.form-more');
    if (wrap) wrap.remove();
});
