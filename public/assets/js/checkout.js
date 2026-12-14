(function () {
    'use strict';
    var maximumCents = 999999999999;

    function cents(value) {
        if (!/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/.test(value || '')) return null;
        var parts = value.split('.');
        return Number(parts[0]) * 100 + Number(((parts[1] || '') + '00').slice(0, 2));
    }

    function money(value) {
        var whole = Math.floor(value / 100);
        var fraction = String(value % 100);
        return 'EGP ' + whole.toLocaleString() + '.' + (fraction.length === 1 ? '0' : '') + fraction;
    }

    document.querySelectorAll('form[data-delivery-quote="true"], [data-cart-quote]').forEach(function (quote) {
        var quantities = Array.prototype.slice.call(quote.querySelectorAll('[data-quote-quantity]'));
        var hasDelivery = quote.matches('form[data-delivery-quote="true"]');
        var region = quote.querySelector('[data-quote-region]');
        var subtotalOutput = quote.querySelector('[data-quote-subtotal]');
        var deliveryOutput = quote.querySelector('[data-quote-delivery]');
        var totalOutput = quote.querySelector('[data-quote-total]');
        var fixedSubtotal = cents(quote.getAttribute('data-unit-price'));
        if (!subtotalOutput || (hasDelivery && (!region || !deliveryOutput || !totalOutput))) return;

        function update() {
            var selected = region ? region.options[region.selectedIndex] : null;
            var fee = selected && selected.value !== '' ? cents(selected.getAttribute('data-delivery-fee')) : null;
            if (deliveryOutput) deliveryOutput.textContent = fee === null ? 'Select a delivery region' : money(fee);
            var subtotal = quantities.length ? 0 : fixedSubtotal;
            var error = subtotal === null ? 'Item pricing is unavailable' : '';
            quantities.forEach(function (quantity) {
                var count = Number(quantity.value);
                var validQuantity = /^[1-9][0-9]{0,5}$/.test(quantity.value)
                    && count <= Number(quantity.max) && count >= Number(quantity.min);
                var unitPrice = cents(quantity.getAttribute('data-unit-price') || quote.getAttribute('data-unit-price'));
                var row = quantity.closest('[data-quote-line]');
                var lineOutput = row ? row.querySelector('[data-quote-line-total]') : null;
                var lineError = !validQuantity ? 'Enter an available whole quantity'
                    : (unitPrice === null ? 'Item pricing is unavailable' : '');
                if (!lineError && count > Math.floor(maximumCents / Math.max(unitPrice, 1))) {
                    lineError = 'Amount exceeds supported EGP total';
                }
                if (lineError) {
                    error = lineError;
                    if (lineOutput) lineOutput.textContent = lineError;
                    return;
                }
                var lineTotal = unitPrice * count;
                if (lineOutput) lineOutput.textContent = money(lineTotal);
                if (subtotal > maximumCents - lineTotal) error = 'Amount exceeds supported EGP total';
                else subtotal += lineTotal;
            });
            subtotalOutput.textContent = error || money(subtotal);
            if (!hasDelivery) return;
            if (error) totalOutput.textContent = error;
            else if (fee === null) totalOutput.textContent = 'Select a delivery region';
            else if (subtotal > maximumCents - fee) totalOutput.textContent = 'Amount exceeds supported EGP total';
            else totalOutput.textContent = money(subtotal + fee);
        }

        quote.addEventListener('input', update);
        quote.addEventListener('change', update);
        window.addEventListener('pageshow', update);
        update();
    });
}());
