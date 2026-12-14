(function () {
    'use strict';
    var countdowns = [];
    var timer = null;
    function refreshCountdowns() {
        window.clearInterval(timer);
        countdowns = [];
        document.querySelectorAll('[data-auction-ends-at]').forEach(function (node) {
            var end = Date.parse(node.getAttribute('data-auction-ends-at') || '');
            var start = Date.parse(node.getAttribute('data-auction-starts-at') || '');
            if (!Number.isFinite(end)) { node.textContent = 'End time unavailable'; return; }
            var compact = node.classList.contains('product-card-countdown');
            var card = compact ? node.closest('.product-card') : null;
            countdowns.push({
                node: node,
                start: start,
                end: end,
                compact: compact,
                action: card ? card.querySelector('[data-auction-card-action]') : null,
                done: false
            });
        });
        if (countdowns.length) {
            timer = window.setInterval(render, 1000);
            render();
        }
    }
    function render() {
        var now = Date.now();
        var active = false;
        countdowns.forEach(function (countdown) {
            if (countdown.done || countdown.node.hidden) { return; }
            var beforeStart = Number.isFinite(countdown.start) && now < countdown.start;
            var target = beforeStart ? countdown.start : countdown.end;
            var seconds = Math.max(0, Math.ceil((target - now) / 1000));
            var days = Math.floor(seconds / 86400);
            var hours = Math.floor((seconds % 86400) / 3600);
            var minutes = Math.floor((seconds % 3600) / 60);
            var remainder = seconds % 60;
            countdown.node.title = (beforeStart ? 'Starts: ' : 'Ends: ') + new Date(target).toLocaleString();
            if (seconds === 0) {
                countdown.node.textContent = countdown.compact ? 'Ended' : 'Auction has ended; finalization is being processed.';
                countdown.done = true;
                if (countdown.action) {
                    countdown.action.textContent = 'View auction';
                    countdown.action.setAttribute('aria-label', 'View auction details');
                }
                return;
            }
            if (countdown.compact) {
                var duration = days > 0 ? days + 'd ' + hours + 'h'
                    : (hours > 0 ? hours + 'h ' + minutes + 'm' : minutes + 'm ' + remainder + 's');
                countdown.node.textContent = (beforeStart ? 'Starts in ' : 'Ends in ') + duration;
            } else {
                countdown.node.textContent = (beforeStart ? 'Starts in: ' : 'Time remaining: ')
                    + days + 'd ' + hours + 'h ' + minutes + 'm ' + remainder + 's';
            }
            active = true;
        });
        if (!active) { window.clearInterval(timer); }
    }
    document.addEventListener('catalog:updated', refreshCountdowns);
    refreshCountdowns();
}());
