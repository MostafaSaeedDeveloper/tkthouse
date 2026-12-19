/* TKT House V2 — ticket selection on the event page.
   Produces the same checkout hand-off as before:
   /checkout?event={id}&cart={base64url([{ticket_id, qty}])} */
(function () {
    'use strict';

    /* Mounted by TktPage on first load and after every soft navigation. Everything that lives outside the
       swapped <main> (document / window / media-query listeners, the body class) is removed again by the
       returned cleanup, so repeat visits never stack listeners. */
    function init() {
        var root = document.getElementById('tktBooking');
        if (!root) return null;

        var teardown = [];
        function listen(target, type, fn) {
            target.addEventListener(type, fn);
            teardown.push(function () { target.removeEventListener(type, fn); });
        }

        var checkoutBtn = document.getElementById('checkoutBtn');
        var summary = document.getElementById('orderSummary');
        var linesEl = document.getElementById('summaryLines');
        var totalEl = document.getElementById('summaryTotal');
        var toggleEl = document.getElementById('summaryToggle');
        var countEl = document.getElementById('summaryCount');
        var backdrop = document.getElementById('sheetBackdrop');
        var mobile = window.matchMedia('(max-width: 991px)');
        if (!checkoutBtn || !summary) return null; // finished event: nothing to select

        var bookingClosed = root.dataset.bookingClosed === '1';
        var fees = [];
        try { fees = JSON.parse(root.dataset.fees || '[]'); } catch (e) { fees = []; }

        var cart = {}; // id -> { name, price, qty }
        var setters = {}; // id -> function(qty), used by Clear selection

        function money(n) {
            return n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' EGP';
        }

        function toast(msg) { if (window.tktToast) window.tktToast(msg); }

        // Same fee rule the checkout applies: percentage of subtotal, or a fixed amount per order.
        function feeAmount(fee, subtotal) {
            var amount = fee.type === 'percentage' ? Math.round(subtotal * fee.value) / 100 : fee.value;
            return Math.max(0, Math.round(amount * 100) / 100);
        }

        function line(label, value, extraClass, sub) {
            var row = document.createElement('div');
            row.className = 'tkt-summary__line' + (extraClass ? ' ' + extraClass : '');
            var a = document.createElement('span');
            var b = document.createElement('span');
            a.textContent = label;
            if (sub) {
                var s = document.createElement('small');
                s.textContent = sub;
                a.appendChild(s);
            }
            b.textContent = value;
            row.appendChild(a);
            row.appendChild(b);
            return row;
        }

        function updateCheckoutLink(count) {
            var base = checkoutBtn.dataset.base || checkoutBtn.getAttribute('href');
            checkoutBtn.dataset.base = base;

            var enabled = !bookingClosed && count > 0;
            checkoutBtn.classList.toggle('is-disabled', !enabled);
            checkoutBtn.setAttribute('aria-disabled', enabled ? 'false' : 'true');
            checkoutBtn.tabIndex = enabled ? 0 : -1;

            if (!enabled) {
                checkoutBtn.setAttribute('href', root.dataset.checkoutBase || base);
                return;
            }

            var payload = Object.keys(cart).map(function (id) {
                var item = cart[id];
                if (item.periodId) return { ticket_id: item.ticketId, qty: item.qty, period_id: item.periodId };
                return { ticket_id: parseInt(id.replace('ticket-', ''), 10), qty: item.qty };
            }).filter(function (item) { return !isNaN(item.ticket_id); });

            var encoded = btoa(JSON.stringify(payload)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
            checkoutBtn.setAttribute('href', (root.dataset.checkoutBase || base) + '?event=' + encodeURIComponent(root.dataset.eventId) + '&cart=' + encodeURIComponent(encoded));
        }

        function render() {
            var ids = Object.keys(cart);
            var subtotal = 0;
            var count = 0;
            var tickets = 0;
            var units = 0;
            linesEl.innerHTML = '';

            ids.forEach(function (id) {
                var item = cart[id];
                subtotal += item.price * item.qty;
                count += item.qty;
                if (item.periodId) units += item.qty; else tickets += item.qty;
                var row = line(item.name, money(item.price * item.qty), 'tkt-summary__line--item' + (item.periodId ? ' tkt-summary__line--stay' : ''), item.qty + ' × ' + money(item.price) + (item.periodId ? ' per stay' : ''));
                if (item.stay) {
                    var st = document.createElement('small');
                    st.className = 'tkt-summary__stay';
                    st.textContent = item.stay;
                    row.firstChild.appendChild(st);
                }
                linesEl.appendChild(row);
            });
            segCounts(tickets, units);

            var feeTotal = 0;
            if (ids.length) {
                linesEl.appendChild(line('Subtotal', money(subtotal), 'tkt-summary__line--sub'));
                fees.forEach(function (fee) {
                    var amount = feeAmount(fee, subtotal);
                    if (amount > 0) {
                        feeTotal += amount;
                        linesEl.appendChild(line(fee.name || 'Fee', money(amount), 'tkt-summary__line--fee'));
                    }
                });
            }

            totalEl.textContent = money(subtotal + feeTotal);
            if (countEl) {
                var parts = [];
                if (tickets) parts.push(tickets + (tickets === 1 ? ' ticket' : ' tickets'));
                if (units) parts.push(units + (units === 1 ? ' stay unit' : ' stay units'));
                countEl.textContent = parts.length ? parts.join(' · ') : (accRoot && !root.querySelector('.tkt-ticket') ? 'Nothing selected' : 'No tickets selected');
            }
            summary.classList.toggle('has-items', ids.length > 0);
            document.body.classList.toggle('tkt-has-bar', ids.length > 0 && mobile.matches);
            if (!ids.length) { closeSheet(); if (typeof showClear === 'function') showClear(false); }
            updateCheckoutLink(count);
        }

        Array.prototype.forEach.call(root.querySelectorAll('.tkt-ticket'), function (card) {
            if (card.dataset.disabled === '1') return;

            var id = card.dataset.id;
            var isCouple = card.dataset.isCouple === '1';
            var maxQty = parseInt(card.dataset.maxQty || '10', 10);
            if (isNaN(maxQty) || maxQty < 1) maxQty = 10;
            var step = isCouple ? 2 : 1;

            var minus = card.querySelector('[data-step="-1"]');
            var plus = card.querySelector('[data-step="1"]');
            var out = card.querySelector('output');
            if (!minus || !plus || !out) return;

            function set(qty) {
                setters[id] = set;
                qty = Math.max(0, Math.min(maxQty, qty));
                if (qty === 0) {
                    delete cart[id];
                } else {
                    cart[id] = { name: card.dataset.ticket, price: parseFloat(card.dataset.price), qty: qty };
                }
                out.textContent = String(qty);
                minus.disabled = qty === 0;
                plus.disabled = qty >= maxQty;
                card.classList.toggle('is-selected', qty > 0);
                render();
                applyFold();
            }

            minus.addEventListener('click', function () {
                set((cart[id] ? cart[id].qty : 0) - step);
            });
            plus.addEventListener('click', function () {
                var current = cart[id] ? cart[id].qty : 0;
                if (current >= maxQty) {
                    toast('Maximum for this ticket is ' + maxQty + ' per order.');
                    return;
                }
                if (isCouple) toast(card.dataset.ticket + ' is for couples only (2 tickets).');
                set(current + step);
            });
        });

        /* ---- segmented control: Event Tickets | Accommodation (panels are only hidden, selections stay) ---- */
        var segBtns = Array.prototype.slice.call(root.querySelectorAll('[data-seg]'));
        function showSeg(name, focus) {
            segBtns.forEach(function (b) {
                var on = b.dataset.seg === name;
                b.classList.toggle('is-active', on);
                b.setAttribute('aria-selected', on ? 'true' : 'false');
                b.tabIndex = on ? 0 : -1;
                if (on && focus) b.focus();
            });
            Array.prototype.forEach.call(root.querySelectorAll('[data-seg-panel]'), function (p) { p.hidden = p.dataset.segPanel !== name; });
        }
        segBtns.forEach(function (b, i) {
            b.addEventListener('click', function () { showSeg(b.dataset.seg); });
            b.addEventListener('keydown', function (e) {
                if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
                e.preventDefault();
                showSeg(segBtns[(i + (e.key === 'ArrowRight' ? 1 : segBtns.length - 1)) % segBtns.length].dataset.seg, true);
            });
        });
        function segCounts(tickets, units) {
            segBtns.forEach(function (b) {
                var el = b.querySelector('[data-seg-count]');
                if (!el) return;
                var n = b.dataset.seg === 'stay' ? units : tickets;
                el.hidden = n === 0;
                el.textContent = String(n);
            });
        }
        // Every regular ticket sold out: open on the accommodation panel instead of a sold-out message.
        var ticketsPanel = root.querySelector('[data-seg-panel="tickets"]');
        if (segBtns.length && ticketsPanel && !ticketsPanel.querySelector('.tkt-ticket')) showSeg('stay');

        /* ---- accommodation: one stay at a time, units per accommodation type, price per whole stay ---- */
        var accRoot = root.querySelector('[data-acc]');
        if (accRoot) (function () {
            var data = { periods: [], tickets: [], limitedAt: 3 };
            try { data = JSON.parse(accRoot.querySelector('[data-acc-data]').textContent); } catch (e) {}
            var periods = {}; data.periods.forEach(function (p) { periods[p.id] = p; });
            var tickets = {}; data.tickets.forEach(function (t) { tickets[t.id] = t; });
            var stayBtns = Array.prototype.slice.call(accRoot.querySelectorAll('[data-acc-period]'));
            var unitCards = Array.prototype.slice.call(accRoot.querySelectorAll('[data-acc-ticket]'));
            var hint = accRoot.querySelector('[data-acc-hint]');
            var notice = accRoot.querySelector('[data-acc-notice]');
            var current = null; // selected period id
            var qty = {}; // ticket id -> units for the selected stay

            function fmt(iso, withTime) {
                var d = new Date(iso);
                var opts = { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'Africa/Cairo' };
                if (withTime) { opts.hour = 'numeric'; opts.minute = '2-digit'; opts.hour12 = true; }
                return d.toLocaleString('en-GB', opts);
            }
            function whole(n) { return n.toLocaleString('en-US', { maximumFractionDigits: 2 }); }
            function offer(tid) { return current && tickets[tid] ? tickets[tid].offers[current] : null; }
            function limit(tid) { var o = offer(tid); return o ? Math.min(o.left, tickets[tid].max) : 0; }
            function stayText(p) { return p.name + ' · ' + fmt(p.check_in_at, true) + ' → ' + fmt(p.check_out_at, true) + ' · ' + p.nights + (p.nights === 1 ? ' night' : ' nights'); }

            function key(tid) { return 'acc-' + tid; }
            function sync(tid) {
                var n = qty[tid] || 0;
                if (n > 0 && current) {
                    var t = tickets[tid];
                    cart[key(tid)] = { name: t.name, price: offer(tid).price, qty: n, ticketId: t.id, periodId: current, stay: stayText(periods[current]) };
                } else {
                    delete cart[key(tid)];
                }
                setters[key(tid)] = function (v) { qty[tid] = v; sync(tid); paint(); };
            }

            function paint() {
                stayBtns.forEach(function (b) {
                    var on = String(current) === b.dataset.accPeriod;
                    b.classList.toggle('is-selected', on);
                    b.setAttribute('aria-checked', on ? 'true' : 'false');
                });
                if (current) stayBtns.forEach(function (b) { b.tabIndex = String(current) === b.dataset.accPeriod ? 0 : -1; });
                if (hint) hint.hidden = !!current;
                unitCards.forEach(function (card) {
                    var tid = card.dataset.accTicket;
                    var t = tickets[tid];
                    var o = offer(tid);
                    var n = qty[tid] || 0;
                    var priceEl = card.querySelector('[data-acc-price]');
                    var stateEl = card.querySelector('[data-acc-state]');
                    var minus = card.querySelector('[data-step="-1"]');
                    var plus = card.querySelector('[data-step="1"]');
                    var out = card.querySelector('output');
                    var state = 'waiting';
                    if (current && !o) state = 'off';
                    else if (o && o.left === 0) state = 'full';
                    else if (o && o.left <= data.limitedAt) state = 'limited';
                    else if (o) state = 'open';
                    ['is-waiting', 'is-off', 'is-full', 'is-limited'].forEach(function (c) { card.classList.remove(c); });
                    if (state !== 'open') card.classList.add('is-' + state);
                    card.classList.toggle('is-selected', n > 0);
                    priceEl.innerHTML = '';
                    if (o) {
                        priceEl.appendChild(document.createTextNode(whole(o.price) + ' '));
                    } else {
                        var from = document.createElement('span'); from.className = 'tkt-accunit__from'; from.textContent = 'From ';
                        priceEl.appendChild(from);
                        priceEl.appendChild(document.createTextNode(whole(t.from) + ' '));
                    }
                    var cur = document.createElement('small'); cur.textContent = 'EGP'; priceEl.appendChild(cur);
                    stateEl.className = 'tkt-accunit__state' + (state === 'full' || state === 'off' ? ' is-bad' : state === 'limited' ? ' is-warn' : state === 'open' ? ' is-ok' : '');
                    stateEl.textContent = state === 'off' ? 'Not offered for this stay' : state === 'full' ? 'Fully booked' : state === 'limited' ? 'Only ' + o.left + ' left' : state === 'open' ? 'Available' : 'Choose a stay first';
                    out.textContent = String(n);
                    minus.disabled = n === 0;
                    plus.disabled = !o || n >= limit(tid);
                    card.setAttribute('aria-disabled', state === 'off' || state === 'full' ? 'true' : 'false');
                });
            }

            function say(msg) {
                if (!notice) return;
                notice.hidden = !msg;
                notice.textContent = msg || '';
            }

            function choose(pid) {
                pid = parseInt(pid, 10);
                if (!periods[pid] || pid === current) return;
                var previous = current;
                current = pid;
                var dropped = [];
                var reduced = [];
                Object.keys(qty).forEach(function (tid) {
                    var n = qty[tid] || 0;
                    if (!n) return;
                    var cap = limit(tid);
                    if (cap === 0) { dropped.push(tickets[tid].name); qty[tid] = 0; }
                    else if (n > cap) { reduced.push(tickets[tid].name + ' (now ' + cap + ')'); qty[tid] = cap; }
                    sync(tid);
                });
                var msgs = [];
                if (previous && Object.keys(qty).some(function (t) { return qty[t] > 0; })) msgs.push('Your selection moved to ' + periods[pid].name + ' and prices were updated.');
                if (dropped.length) msgs.push(dropped.join(', ') + (dropped.length === 1 ? ' is' : ' are') + ' not available for ' + periods[pid].name + ' and ' + (dropped.length === 1 ? 'was' : 'were') + ' removed.');
                if (reduced.length) msgs.push('Fewer units are left for ' + periods[pid].name + ': ' + reduced.join(', ') + '.');
                say(msgs.join(' '));
                paint();
                render();
            }

            stayBtns.forEach(function (b, i) {
                b.addEventListener('click', function () { choose(b.dataset.accPeriod); });
                b.addEventListener('keydown', function (e) {
                    var dir = (e.key === 'ArrowRight' || e.key === 'ArrowDown') ? 1 : (e.key === 'ArrowLeft' || e.key === 'ArrowUp') ? -1 : 0;
                    if (!dir) return;
                    e.preventDefault();
                    var next = stayBtns[(i + dir + stayBtns.length) % stayBtns.length];
                    next.focus();
                    choose(next.dataset.accPeriod);
                });
            });

            unitCards.forEach(function (card) {
                var tid = card.dataset.accTicket;
                card.querySelector('[data-step="-1"]').addEventListener('click', function () {
                    qty[tid] = Math.max(0, (qty[tid] || 0) - 1); sync(tid); paint(); render();
                });
                card.querySelector('[data-step="1"]').addEventListener('click', function () {
                    var cap = limit(tid);
                    if ((qty[tid] || 0) >= cap) {
                        var o = offer(tid);
                        toast(o && o.left <= tickets[tid].max ? 'Only ' + o.left + ' left for this stay.' : 'Maximum for this accommodation is ' + tickets[tid].max + ' per order.');
                        return;
                    }
                    qty[tid] = (qty[tid] || 0) + 1; sync(tid); paint(); render();
                });
            });

            // With a single stay there is nothing to choose.
            if (stayBtns.length === 1) choose(stayBtns[0].dataset.accPeriod); else paint();
        })();

        /* ---- order details sheet (mobile bottom bar) ---- */
        function openSheet() {
            if (!mobile.matches || !summary.classList.contains('has-items')) return;
            summary.classList.add('is-expanded');
            if (toggleEl) toggleEl.setAttribute('aria-expanded', 'true');
            if (backdrop) backdrop.hidden = false;
            sheetOpener = document.activeElement;
            var closeBtn = summary.querySelector('[data-sheet-close]');
            if (closeBtn) closeBtn.focus();
        }
        var sheetOpener = null;
        function closeSheet() {
            var wasOpen = summary.classList.contains('is-expanded');
            summary.classList.remove('is-expanded');
            if (toggleEl) toggleEl.setAttribute('aria-expanded', 'false');
            if (backdrop) backdrop.hidden = true;
            if (wasOpen && sheetOpener && document.contains(sheetOpener)) { try { sheetOpener.focus(); } catch (e) {} }
            if (wasOpen) sheetOpener = null;
        }
        if (toggleEl) toggleEl.addEventListener('click', function () { summary.classList.contains('is-expanded') ? closeSheet() : openSheet(); });
        if (backdrop) backdrop.addEventListener('click', closeSheet);
        listen(document, 'keydown', function (e) {
            if (e.key !== 'Tab' || !summary.classList.contains('is-expanded')) return;
            var f = Array.prototype.slice.call(summary.querySelectorAll('button, a[href]:not(.is-disabled)')).filter(function (el) { return el.offsetParent !== null && !el.disabled; });
            if (!f.length) return;
            var first = f[0], last = f[f.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        });
        Array.prototype.forEach.call(summary.querySelectorAll('[data-sheet-close]'), function (b) { b.addEventListener('click', closeSheet); });
        listen(document, 'keydown', function (e) { if (e.key === 'Escape' && summary.classList.contains('is-expanded')) { closeSheet(); } });

        /* ---- mobile: show the first few tickets, reveal more step by step (selected tickets are never folded away) ---- */
        var cards = Array.prototype.slice.call(root.querySelectorAll('.tkt-ticket'));
        var moreBtn = root.querySelector('[data-more]');
        var lessBtn = root.querySelector('[data-less]');
        var initial = parseInt(root.dataset.foldInitial || '6', 10);
        var stepBy = parseInt(root.dataset.foldStep || '6', 10);
        var shown = initial;
        function applyFold() {
            var folded = 0;
            cards.forEach(function (card, i) {
                var hide = i >= shown && !card.classList.contains('is-selected');
                card.classList.toggle('is-folded', hide);
                if (hide) folded++;
            });
            if (moreBtn) {
                moreBtn.hidden = folded === 0;
                if (folded > 0) { moreBtn.textContent = 'Show More Available Tickets (' + folded + ' left)'; }
            }
            if (lessBtn) lessBtn.hidden = !(shown > initial && cards.length > initial);
        }
        if (moreBtn) moreBtn.addEventListener('click', function () { shown += stepBy; applyFold(); });
        if (lessBtn) lessBtn.addEventListener('click', function () {
            shown = initial; applyFold();
            var list = root.querySelector('[data-ticket-list]'); if (list && list.scrollIntoView) list.scrollIntoView({ block: 'nearest' });
            if (moreBtn && !moreBtn.hidden) moreBtn.focus();
        });

        /* ---- clear selection (asks first) ---- */
        var clearOpen = summary.querySelector('[data-clear-open]');
        var clearBox = summary.querySelector('[data-clear-confirm]');
        function showClear(on) {
            if (!clearBox) return;
            clearBox.hidden = !on;
            if (clearOpen) clearOpen.hidden = on;
            if (on) { var y = clearBox.querySelector('[data-clear-yes]'); if (y) y.focus(); } else if (clearOpen && !clearOpen.hidden) clearOpen.focus();
        }
        if (clearOpen) clearOpen.addEventListener('click', function () { showClear(true); });
        var clearNo = summary.querySelector('[data-clear-no]');
        if (clearNo) clearNo.addEventListener('click', function () { showClear(false); });
        var clearYes = summary.querySelector('[data-clear-yes]');
        if (clearYes) clearYes.addEventListener('click', function () {
            Object.keys(cart).slice().forEach(function (id) { if (setters[id]) setters[id](0); });
            showClear(false);
            closeSheet();
            toast('Selection cleared.');
        });

        /* ---- sold-out accordion ---- */
        var soldToggle = document.getElementById('soldoutToggle');
        var soldList = document.getElementById('soldoutList');
        if (soldToggle && soldList) soldToggle.addEventListener('click', function () {
            var open = soldList.hidden;
            soldList.hidden = !open;
            soldToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });

        var onBreakpoint = function () {
            document.body.classList.toggle('tkt-has-bar', Object.keys(cart).length > 0 && mobile.matches);
            if (!mobile.matches) closeSheet();
            applyFold();
        };
        listen(mobile.addEventListener ? mobile : window, mobile.addEventListener ? 'change' : 'resize', onBreakpoint);

        render();
        applyFold();

        return function cleanup() {
            teardown.splice(0).forEach(function (off) { off(); });
            document.body.classList.remove('tkt-has-bar');
        };
    }

    if (window.TktPage) window.TktPage.register('booking', init);
    else init();
})();


/* Countdown for timed ticket discounts. Uses the server clock offset so a wrong device clock does not shift the deadline.
   When the offer ends the page reloads so the regular price (the one the server will charge) is shown.
   Registered with TktPage so it also starts after a soft (Swup) navigation to the event page, and stops when leaving it. */
(function () {
    'use strict';

    function pad(n) { return (n < 10 ? '0' : '') + n; }

    function init(root) {
        var timers = (root || document).querySelectorAll('[data-countdown-end]');
        if (!timers.length) return null;

        var started = Date.now();
        var handle = null;
        var stopped = false;

        function tick() {
            if (stopped) return;
            var expired = false;
            timers.forEach(function (el) {
                var skew = Date.parse(el.dataset.countdownServer) - started;
                var left = Math.max(0, Math.floor((Date.parse(el.dataset.countdownEnd) - (Date.now() + skew)) / 1000));
                if (left === 0) { expired = true; return; }
                var d = Math.floor(left / 86400), h = Math.floor((left % 86400) / 3600), m = Math.floor((left % 3600) / 60), sec = left % 60;
                var out = el.querySelector('b');
                if (out) out.textContent = (d ? d + 'd ' : '') + pad(h) + ':' + pad(m) + ':' + pad(sec);
            });
            if (expired) { window.location.reload(); return; }
            handle = setTimeout(tick, 1000);
        }

        tick();
        return function cleanup() { stopped = true; if (handle) clearTimeout(handle); };
    }

    if (window.TktPage) window.TktPage.register('discount-countdown', init);
    else if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { init(document); });
    else init(document);
})();
