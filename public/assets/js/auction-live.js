(function () {
    'use strict';
    var section = document.querySelector('[data-state-url]');
    if (!section) { return; }
    var url = section.getAttribute('data-state-url');
    var price = document.getElementById('live-price');
    var status = document.getElementById('live-status');
    var note = document.getElementById('live-note');
    var list = document.getElementById('live-bids');
    var empty = document.getElementById('live-empty');
    var timer = null;
    var pending = false;

    function formatAmount(value) {
        var number = Number(value);
        return Number.isFinite(number) ? number.toFixed(2) : String(value);
    }

    function setBidEnabled(open) {
        document.querySelectorAll('form[action="/auction/bid"] #amount, form[action="/auction/bid"] button').forEach(function (el) {
            el.disabled = !open;
        });
    }

    function render(state) {
        if (price) { price.textContent = 'Current bid: EGP ' + formatAmount(state.current_price); }
        if (status) { status.textContent = state.open ? 'Open for bids' : String(state.status).replace(/_/g, ' '); }
        setBidEnabled(state.open);
        if (list && Array.isArray(state.recent_bids)) {
            list.textContent = '';
            state.recent_bids.forEach(function (bid) {
                var item = document.createElement('li');
                var date = new Date(String(bid.created_at).replace(' ', 'T') + 'Z');
                item.textContent = 'EGP ' + formatAmount(bid.amount) + ' at '
                    + (Number.isFinite(date.getTime()) ? date.toLocaleString() : bid.created_at + ' UTC');
                list.appendChild(item);
            });
            if (empty) { empty.hidden = state.recent_bids.length > 0; }
        }
        if (note) { note.textContent = 'Live: ' + state.bid_count + ' accepted bid(s). Updated ' + new Date().toLocaleTimeString() + '.'; }
        if (['scheduled', 'active'].indexOf(state.status) === -1) {
            if (timer) { window.clearInterval(timer); timer = null; }
            var countdown = document.getElementById('auction-countdown');
            if (countdown) { countdown.hidden = true; }
        }
    }

    function poll() {
        if (pending) { return; }
        pending = true;
        fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' })
            .then(function (response) {
                if (response.status === 404) {
                    setBidEnabled(false);
                    if (timer) { window.clearInterval(timer); timer = null; }
                    if (note) { note.textContent = 'This auction is no longer publicly available. Check your orders if you participated.'; }
                    return null;
                }
                if (!response.ok) { throw new Error('Live updates unavailable'); }
                return response.json();
            })
            .then(function (state) { if (state) { render(state); } pending = false; })
            .catch(function () { pending = false; if (note) { note.textContent = 'Live updates paused; check your connection.'; } });
    }

    timer = window.setInterval(poll, 5000);
    poll();
}());
