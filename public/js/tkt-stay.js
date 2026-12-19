/* TKT House V2 — accommodation booking page (choose one published stay, then units).
   Hands off to the normal checkout: /checkout?event={id}&stay={base64url({"period":id,"units":{typeId:qty}})}.
   Prices and stock shown here are advisory; the server re-reads and re-checks everything. */
(function () {
    'use strict';

    function init() {
        var root = document.getElementById('tktStay');
        var dataEl = document.getElementById('tktStayData');
        if (!root || !dataEl) return null;
        var data;
        try { data = JSON.parse(dataEl.textContent); } catch (e) { return null; }

        var periods = {}; data.periods.forEach(function (p) { periods[p.id] = p; });
        var types = {}; data.types.forEach(function (t) { types[t.id] = t; });
        var state = { period: parseInt(root.dataset.selected, 10) || (data.periods[0] && data.periods[0].id), qty: {} };
        var cards = root.querySelectorAll('.tkt-stay-unit');
        var checkout = root.querySelector('[data-stay-checkout]');
        var money = function (n) { return Math.round(n).toLocaleString('en-US') + ' EGP'; };
        var set = function (sel, text) { root.querySelectorAll(sel).forEach(function (el) { el.textContent = text; }); };

        function cell(typeId) { return (data.cells[state.period] || {})[typeId] || null; }
        function limit(typeId) { var c = cell(typeId); return c ? Math.max(0, Math.min(types[typeId].max, c.free)) : 0; }

        function encode(obj) {
            var b = btoa(unescape(encodeURIComponent(JSON.stringify(obj))));
            return b.replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
        }

        function render() {
            var p = periods[state.period];
            if (p) {
                set('[data-stay-in]', p['in']);
                set('[data-stay-out]', p.out);
                set('[data-sum-stay]', p.name + (p.nights ? ' · ' + p.nights + (p.nights === 1 ? ' night' : ' nights') : ''));
                set('[data-sum-in]', p['in'].replace(/ \d{4},/, ','));
                set('[data-sum-out]', p.out.replace(/ \d{4},/, ','));
            }
            root.querySelectorAll('.tkt-stay-period').forEach(function (l) { l.classList.toggle('is-selected', l.querySelector('input').checked); });

            var lines = [], total = 0, count = 0, units = {};
            cards.forEach(function (card) {
                var id = parseInt(card.dataset.type, 10);
                var c = cell(id), max = limit(id);
                if ((state.qty[id] || 0) > max) state.qty[id] = max;
                var q = state.qty[id] || 0;
                card.classList.toggle('is-disabled', max < 1);
                card.classList.toggle('is-selected', q > 0);
                card.querySelector('[data-price]').textContent = c ? money(c.price) : '—';
                card.querySelector('[data-avail]').textContent = !c ? 'Not available for this stay' : (c.free < 1 ? 'Fully booked' : 'Available');
                card.querySelector('output').textContent = q;
                card.querySelector('[data-step="-1"]').disabled = q < 1;
                card.querySelector('[data-step="1"]').disabled = q >= max;
                if (q > 0 && c) {
                    units[id] = q; total += q * c.price; count += q;
                    lines.push('<div class="tkt-stay-sum__line"><span>' + q + ' × ' + types[id].name.replace(/[<>&]/g, '') + '</span><span>' + money(q * c.price) + '</span></div>');
                }
            });
            var box = root.querySelector('[data-sum-lines]');
            if (box) box.innerHTML = lines.length ? lines.join('') : '<p class="tkt-stay-sum__empty">No units selected</p>';
            set('[data-sum-total]', money(total));
            set('[data-sum-count]', count ? count + (count === 1 ? ' unit' : ' units') + ' · Total' : 'Total');
            if (checkout) {
                var ready = count > 0;
                checkout.classList.toggle('is-disabled', !ready);
                checkout.setAttribute('aria-disabled', ready ? 'false' : 'true');
                checkout.tabIndex = ready ? 0 : -1;
                checkout.href = ready ? data.checkout + '?event=' + data.event + '&stay=' + encode({ period: state.period, units: units }) : data.checkout;
            }
        }

        function onChange(e) {
            if (e.target && e.target.name === 'stay_period') { state.period = parseInt(e.target.value, 10); render(); }
        }
        function onClick(e) {
            var btn = e.target.closest('[data-step]');
            if (btn && root.contains(btn)) {
                var id = parseInt(btn.closest('.tkt-stay-unit').dataset.type, 10);
                var next = (state.qty[id] || 0) + parseInt(btn.dataset.step, 10);
                state.qty[id] = Math.max(0, Math.min(limit(id), next));
                render();
                return;
            }
            var go = e.target.closest('[data-stay-checkout]');
            if (go && go.classList.contains('is-disabled')) e.preventDefault();
        }
        root.addEventListener('change', onChange);
        root.addEventListener('click', onClick);
        render();
        return function cleanup() { root.removeEventListener('change', onChange); root.removeEventListener('click', onClick); };
    }

    if (window.TktPage) window.TktPage.register('stay-booking', init);
    else if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
