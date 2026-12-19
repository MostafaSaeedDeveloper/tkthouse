/* TKT House admin — accommodation inside the existing event editor.
   Event type cards, stay periods (compact inline rows), and each accommodation ticket's price-per-stay matrix.
   Everything is written into ordinary hidden fields of the same form; the server validates it again. No build step. */
(function () {
    'use strict';

    function boot() {
        var typeRoot = document.querySelector('[data-event-type-root]');
        var periodsInput = document.querySelector('[data-acc-periods-json]');
        if (!typeRoot || !periodsInput) return;

        var list = document.querySelector('[data-acc-period-list]');
        var emptyNote = document.querySelector('[data-acc-period-empty]');
        var ticketBox = document.getElementById('ticket-rows');
        var state = { periods: [], removed: [] };
        try {
            var parsed = JSON.parse(periodsInput.value || '{}');
            state.periods = Array.isArray(parsed.periods) ? parsed.periods : [];
            state.removed = Array.isArray(parsed.removed) ? parsed.removed : [];
        } catch (e) { /* keep empty */ }
        var seq = 0;
        state.periods.forEach(function (p) { if (!p.key) p.key = p.id ? 'p' + p.id : 'n' + (++seq); });

        function esc(v) { return String(v == null ? '' : v).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
        function isAccEvent() { var r = typeRoot.querySelector('input[name="event_type"]:checked'); return !!r && r.value === 'accommodation'; }
        function stamp(date, time) { if (!date || !time) return null; var d = new Date(date + 'T' + time); return isNaN(d) ? null : d; }
        function nights(p) {
            var a = stamp(p.check_in_date, p.check_in_time), b = stamp(p.check_out_date, p.check_out_time);
            if (!a || !b || b <= a) return 0;
            var da = new Date(p.check_in_date + 'T00:00'), db = new Date(p.check_out_date + 'T00:00');
            return Math.max(1, Math.round((db - da) / 86400000));
        }
        var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        function shortDate(d) { if (!d) return '—'; var x = new Date(d + 'T00:00'); return isNaN(x) ? '—' : x.getDate() + ' ' + MONTHS[x.getMonth()]; }
        function range(p) { return p.check_in_date && p.check_out_date ? shortDate(p.check_in_date) + ' – ' + shortDate(p.check_out_date) : 'Dates not set'; }

        function periodProblems() {
            var out = {}, names = {}, spans = {};
            state.periods.forEach(function (p) {
                var msgs = [];
                var n = (p.name || '').trim().toLowerCase();
                if (!n) msgs.push('Give this period a name.');
                else if (names[n]) msgs.push('Another period has the same name.');
                names[n] = true;
                if ((p.check_in_date && !p.check_in_time) || (p.check_out_date && !p.check_out_time)) msgs.push('Confirm the check-in and check-out times (not bookable until then).');
                else if ((!p.check_in_date && p.check_in_time) || (!p.check_out_date && p.check_out_time)) msgs.push('Set both the date and the time.');
                var a = stamp(p.check_in_date, p.check_in_time), b = stamp(p.check_out_date, p.check_out_time);
                if (a && b && b <= a) msgs.push('Check-out must be later than check-in.');
                if (a && b && b > a) {
                    var span = a.getTime() + '-' + b.getTime();
                    if (spans[span]) msgs.push('Same dates as “' + spans[span] + '”.');
                    spans[span] = p.name || 'another period';
                }
                if (!a && !b && p.is_active) msgs.push('Check-in and check-out are not set yet.');
                out[p.key] = msgs;
            });
            return out;
        }

        function save() { periodsInput.value = JSON.stringify(state); }

        /* ---------------- periods ---------------- */
        function renderPeriods() {
            var problems = periodProblems();
            list.innerHTML = state.periods.map(function (p, i) {
                var n = nights(p), msgs = problems[p.key] || [];
                return '<div class="a-ev-period' + (p.is_active ? '' : ' is-off') + (msgs.length ? ' has-error' : '') + '" data-key="' + esc(p.key) + '">'
                    + '<div class="a-ev-period__name"><label class="a-sr-only" for="accp-' + i + '-name">Period name</label><input class="form-control" id="accp-' + i + '-name" data-f="name" value="' + esc(p.name) + '" placeholder="e.g. Night 1" maxlength="100">'
                    + (p.sold ? '<span class="a-ev-period__sold">' + p.sold + ' booked</span>' : '') + '</div>'
                    + '<div class="a-ev-period__when"><span class="a-ev-period__lbl">Check-in</span><label class="a-sr-only" for="accp-' + i + '-ind">Check-in date</label><input type="date" class="form-control" id="accp-' + i + '-ind" data-f="check_in_date" value="' + esc(p.check_in_date) + '"><label class="a-sr-only" for="accp-' + i + '-int">Check-in time</label><input type="time" class="form-control" id="accp-' + i + '-int" data-f="check_in_time" value="' + esc(p.check_in_time) + '"></div>'
                    + '<div class="a-ev-period__when"><span class="a-ev-period__lbl">Check-out</span><label class="a-sr-only" for="accp-' + i + '-outd">Check-out date</label><input type="date" class="form-control" id="accp-' + i + '-outd" data-f="check_out_date" value="' + esc(p.check_out_date) + '"><label class="a-sr-only" for="accp-' + i + '-outt">Check-out time</label><input type="time" class="form-control" id="accp-' + i + '-outt" data-f="check_out_time" value="' + esc(p.check_out_time) + '"></div>'
                    + '<div class="a-ev-period__nights" aria-label="Nights">' + (n ? '<b>' + n + '</b> ' + (n === 1 ? 'night' : 'nights') : '<span class="a-muted">—</span>') + '</div>'
                    + '<div class="a-ev-period__active"><label class="a-ev-mini-switch"><input type="checkbox" data-f="is_active"' + (p.is_active ? ' checked' : '') + '><span>' + (p.is_active ? 'On' : 'Off') + '</span></label></div>'
                    + '<div class="a-ev-period__tools">'
                    + '<button type="button" class="a-btn a-btn--ghost a-btn--sm" data-act="up" aria-label="Move up"' + (i === 0 ? ' disabled' : '') + '><i class="fa fa-arrow-up"></i></button>'
                    + '<button type="button" class="a-btn a-btn--ghost a-btn--sm" data-act="down" aria-label="Move down"' + (i === state.periods.length - 1 ? ' disabled' : '') + '><i class="fa fa-arrow-down"></i></button>'
                    + '<button type="button" class="a-btn a-btn--ghost a-btn--sm" data-act="dup" aria-label="Duplicate period" title="Duplicate"><i class="fa fa-copy"></i></button>'
                    + '<button type="button" class="a-btn a-btn--ghost a-btn--sm a-ev-period__del" data-act="del" aria-label="Remove period" title="Remove"><i class="fa fa-trash"></i></button>'
                    + '</div>'
                    + (msgs.length ? '<div class="a-ev-period__err" role="alert">' + msgs.map(esc).join(' ') + '</div>' : '')
                    + '</div>';
            }).join('');
            if (emptyNote) emptyNote.hidden = state.periods.length > 0;
            save();
            renderAllMatrices();
        }

        function find(el) { var row = el.closest('.a-ev-period'); return row ? state.periods.filter(function (p) { return p.key === row.dataset.key; })[0] : null; }

        list.addEventListener('input', function (e) {
            var p = find(e.target), f = e.target.dataset.f;
            if (!p || !f || f === 'is_active') return;
            p[f] = e.target.value;
            save();
            // refresh the derived bits without re-rendering the row being typed in
            var row = e.target.closest('.a-ev-period'), n = nights(p);
            row.querySelector('.a-ev-period__nights').innerHTML = n ? '<b>' + n + '</b> ' + (n === 1 ? 'night' : 'nights') : '<span class="a-muted">—</span>';
            renderAllMatrices();
        });
        list.addEventListener('change', function (e) {
            var p = find(e.target), f = e.target.dataset.f;
            if (!p || !f) return;
            if (f === 'is_active') p.is_active = e.target.checked; else p[f] = e.target.value;
            var focusedId = document.activeElement && document.activeElement.id;
            renderPeriods();
            if (focusedId) { var el = document.getElementById(focusedId); if (el) el.focus(); }
        });
        list.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-act]'); if (!btn) return;
            var p = find(btn), i = state.periods.indexOf(p);
            if (!p) return;
            var act = btn.dataset.act;
            if (act === 'up' && i > 0) { state.periods.splice(i - 1, 0, state.periods.splice(i, 1)[0]); }
            if (act === 'down' && i < state.periods.length - 1) { state.periods.splice(i + 1, 0, state.periods.splice(i, 1)[0]); }
            if (act === 'dup') {
                var copy = JSON.parse(JSON.stringify(p)); copy.id = null; copy.sold = 0; copy.key = 'n' + (++seq) + Date.now();
                copy.name = (p.name || 'Period') + ' (copy)';
                state.periods.splice(i + 1, 0, copy);
            }
            if (act === 'del') {
                if (p.sold && !confirm('“' + p.name + '” already has ' + p.sold + ' booking(s). It will be switched off, not deleted, and the bookings keep their dates. Continue?')) return;
                if (p.id) state.removed.push(p.id);
                state.periods.splice(i, 1);
            }
            renderPeriods();
        });
        document.querySelectorAll('[data-acc-add-period]').forEach(function (b) {
            b.addEventListener('click', function () {
                var last = state.periods[state.periods.length - 1] || {};
                state.periods.push({ id: null, key: 'n' + (++seq) + Date.now(), name: 'Night ' + (state.periods.length + 1), check_in_date: '', check_in_time: last.check_in_time || '14:00', check_out_date: '', check_out_time: last.check_out_time || '12:00', is_active: true, sold: 0 });
                renderPeriods();
                var rows = list.querySelectorAll('.a-ev-period'); var input = rows[rows.length - 1] && rows[rows.length - 1].querySelector('[data-f="name"]');
                if (input) { input.focus(); input.select(); }
            });
        });
        var applyBtn = document.querySelector('[data-acc-apply-times]');
        if (applyBtn) applyBtn.addEventListener('click', function () {
            var tin = document.getElementById('accAllIn').value, tout = document.getElementById('accAllOut').value;
            state.periods.forEach(function (p) { if (tin) p.check_in_time = tin; if (tout) p.check_out_time = tout; });
            renderPeriods();
        });

        /* ---------------- ticket rows ---------------- */
        function money(v) { var n = parseFloat(v); return isNaN(n) ? '' : n.toLocaleString('en-US', { maximumFractionDigits: 2 }); }
        function ratesOf(row) {
            var input = row.querySelector('[data-acc-rates]'), map = {};
            try { (JSON.parse(input.value || '[]') || []).forEach(function (r) { map[r.period_key] = r; }); } catch (e) { /* ignore */ }
            return map;
        }
        function writeRates(row) {
            var input = row.querySelector('[data-acc-rates]'), out = [];
            row.querySelectorAll('[data-rate-key]').forEach(function (tr) {
                var price = tr.querySelector('[data-rate-price]').value;
                out.push({ period_key: tr.dataset.rateKey, price: price === '' ? null : price, enabled: tr.querySelector('[data-rate-on]').checked });
            });
            // keep stored values of stays that are not shown (never discarded)
            var shown = out.map(function (r) { return r.period_key; });
            var prev = ratesOf(row);
            Object.keys(prev).forEach(function (k) { if (shown.indexOf(k) < 0 && state.periods.some(function (p) { return p.key === k; })) out.push(prev[k]); });
            input.value = JSON.stringify(out);
        }
        function categoryOf(row) { var r = row.querySelector('[data-ticket-category]:checked'); return r ? r.value : 'admission'; }

        function renderMatrix(row) {
            var box = row.querySelector('[data-acc-matrix]');
            if (!box) return;
            var rates = ratesOf(row);
            if (!state.periods.length) {
                box.innerHTML = '<p class="a-hint a-ev-matrix__empty"><i class="fa fa-circle-info" aria-hidden="true"></i> Add stay periods in Accommodation settings to set prices here.</p>';
                issues(row); return;
            }
            var basePrice = (row.querySelector('[name$="[price]"]') || {}).value || '';
            box.innerHTML = '<div class="a-ev-matrix__head"><span class="form-label" style="margin:0">Price per stay</span>'
                + '<button type="button" class="a-btn a-btn--ghost a-btn--sm" data-copy-price' + (basePrice === '' ? ' disabled' : '') + '><i class="fa fa-clone" aria-hidden="true"></i> Copy ticket price' + (basePrice !== '' ? ' (' + esc(money(basePrice)) + ')' : '') + ' to enabled stays</button></div>'
                + '<div class="a-ev-matrix__table" role="table" aria-label="Price per stay">'
                + state.periods.map(function (p) {
                    var r = rates[p.key] || {}, n = nights(p), on = !!r.enabled;
                    var uid = 'm' + Math.random().toString(36).slice(2, 8);
                    return '<div class="a-ev-matrix__row' + (on ? ' is-on' : '') + (p.is_active ? '' : ' is-off') + '" role="row" data-rate-key="' + esc(p.key) + '">'
                        + '<label class="a-ev-matrix__period" role="cell"><input type="checkbox" data-rate-on' + (on ? ' checked' : '') + ' aria-label="Offer ' + esc(p.name) + '"><span><b>' + esc(p.name || 'Unnamed') + '</b>' + (p.is_active ? '' : ' <em>off</em>') + '<small>' + esc(range(p)) + (n ? ' · ' + n + (n === 1 ? ' night' : ' nights') : '') + '</small></span></label>'
                        + '<div class="a-ev-matrix__price" role="cell"><label class="a-sr-only" for="' + uid + '">Price for ' + esc(p.name) + ' (EGP)</label><input type="number" step="0.01" min="0" class="form-control" id="' + uid + '" data-rate-price value="' + esc(r.price == null ? '' : r.price) + '" placeholder="' + (basePrice !== '' ? 'Suggested ' + esc(money(basePrice)) : 'Price') + '"' + (on ? '' : ' disabled') + '><span>EGP</span></div>'
                        + '</div>';
                }).join('') + '</div>';
            writeRates(row);
            issues(row);
        }
        function renderAllMatrices() { if (ticketBox) ticketBox.querySelectorAll('.ticket-row').forEach(function (row) { initRow(row); if (row.classList.contains('is-acc')) renderMatrix(row); }); }

        function issues(row) {
            var ul = row.querySelector('[data-acc-issues]'); if (!ul) return;
            var msgs = [];
            var units = row.querySelector('[data-acc-units]').value, gmin = parseInt(row.querySelector('[data-acc-gmin]').value, 10), gmax = parseInt(row.querySelector('[data-acc-gmax]').value, 10);
            if (units === '') msgs.push('Enter the number of available units.');
            if (!gmin || !gmax) msgs.push('Enter the guest capacity.');
            else if (gmax < gmin) msgs.push('Max guests must be at least the min guests.');
            var enabled = row.querySelectorAll('[data-rate-on]:checked');
            var priced = Array.prototype.filter.call(enabled, function (c) { return c.closest('[data-rate-key]').querySelector('[data-rate-price]').value !== ''; });
            if (state.periods.length && !priced.length) msgs.push('Enable at least one stay and enter its price.');
            if (enabled.length > priced.length) msgs.push('Every enabled stay needs a price.');
            var legacy = row.querySelector('[data-acc-legacy]');
            if (legacy && !legacy.value) msgs.push('Choose how earlier sales without a stay count.');
            ul.innerHTML = msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('');
            ul.hidden = !msgs.length;
        }

        function applyCategory(row) {
            var acc = isAccEvent() && categoryOf(row) === 'accommodation';
            row.classList.toggle('is-acc', acc);
            var fields = row.querySelector('[data-acc-fields]'); if (fields) fields.hidden = !acc;
            var label = row.querySelector('label[for$="-price"]');
            if (label) { if (!label.dataset.orig) label.dataset.orig = label.textContent; label.textContent = acc ? 'Base price (EGP)' : label.dataset.orig; }
            if (acc) {
                var couple = row.querySelector('input[type=checkbox][name$="[is_couple]"]'); if (couple && couple.checked) { couple.checked = false; couple.dispatchEvent(new Event('change', { bubbles: true })); }
                renderMatrix(row);
            }
        }
        function initRow(row) {
            if (row.dataset.accInit) return;
            row.dataset.accInit = '1';
            row.querySelectorAll('[data-acc-only]').forEach(function (el) { el.hidden = !isAccEvent(); });
            applyCategory(row);
        }

        if (ticketBox) {
            ticketBox.addEventListener('change', function (e) {
                var row = e.target.closest('.ticket-row'); if (!row) return;
                if (e.target.matches('[data-ticket-category]')) {
                    var sold = Number(row.dataset.sold || 0);
                    if (sold > 0 && !confirm('This ticket already has ' + sold + ' sale(s). Changing its category changes how those sales are labelled in Orders; the sales themselves are not changed. Continue?')) {
                        var other = row.querySelector('[data-ticket-category]:not(:checked)'); if (other) other.checked = true; return;
                    }
                    applyCategory(row); return;
                }
                if (e.target.matches('[data-rate-on]')) {
                    var tr = e.target.closest('[data-rate-key]'), price = tr.querySelector('[data-rate-price]');
                    price.disabled = !e.target.checked; tr.classList.toggle('is-on', e.target.checked);
                    if (e.target.checked) price.focus();
                }
                if (row.classList.contains('is-acc')) { if (row.querySelector('[data-acc-matrix] [data-rate-key]')) writeRates(row); issues(row); }
            });
            ticketBox.addEventListener('input', function (e) {
                var row = e.target.closest('.ticket-row'); if (!row || !row.classList.contains('is-acc')) return;
                if (e.target.matches('[data-rate-price]')) writeRates(row);
                if (e.target.matches('[name$="[price]"]')) {
                    var btn = row.querySelector('[data-copy-price]');
                    if (btn) { btn.disabled = e.target.value === ''; btn.innerHTML = '<i class="fa fa-clone" aria-hidden="true"></i> Copy ticket price' + (e.target.value !== '' ? ' (' + esc(money(e.target.value)) + ')' : '') + ' to enabled stays'; }
                }
                issues(row);
            });
            ticketBox.addEventListener('click', function (e) {
                var btn = e.target.closest('[data-copy-price]'); if (!btn) return;
                var row = btn.closest('.ticket-row'), base = row.querySelector('[name$="[price]"]').value;
                if (base === '') return;
                var any = false;
                row.querySelectorAll('[data-rate-key]').forEach(function (tr) {
                    if (tr.querySelector('[data-rate-on]').checked) { tr.querySelector('[data-rate-price]').value = base; any = true; }
                });
                if (!any && window.aToast) window.aToast('Tick the stays to copy the price into first.');
                writeRates(row); issues(row);
            });
            new MutationObserver(function () { ticketBox.querySelectorAll('.ticket-row:not([data-acc-init])').forEach(initRow); }).observe(ticketBox, { childList: true });
        }

        /* ---------------- event type ---------------- */
        function applyType() {
            var acc = isAccEvent();
            typeRoot.dataset.eventType = acc ? 'accommodation' : 'standard';
            document.querySelectorAll('[data-acc-only]').forEach(function (el) { el.hidden = !acc; });
            if (ticketBox) ticketBox.querySelectorAll('.ticket-row').forEach(function (row) { initRow(row); applyCategory(row); });
            var note = typeRoot.querySelector('[data-type-note]');
            var hasAcc = ticketBox && Array.prototype.some.call(ticketBox.querySelectorAll('[data-ticket-category][value="accommodation"]:checked'), function () { return true; });
            if (!acc && (state.periods.length || hasAcc)) {
                if (!note) { note = document.createElement('p'); note.className = 'a-hint a-ev-typenote'; note.dataset.typeNote = '1'; typeRoot.appendChild(note); }
                note.textContent = 'Accommodation settings are kept (hidden) and come back if you switch to Accommodation again. Nothing is deleted.';
            } else if (note) { note.remove(); }
        }
        typeRoot.addEventListener('change', function (e) { if (e.target.name === 'event_type') applyType(); });

        var sw = document.getElementById('accSelectorEnabled');
        if (sw) sw.addEventListener('change', function () { sw.closest('.a-ev-accstatus').classList.toggle('is-on', sw.checked); });

        renderPeriods();
        applyType();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
