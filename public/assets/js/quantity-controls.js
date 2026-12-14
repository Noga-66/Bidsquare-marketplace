(function () {
    'use strict';

    document.querySelectorAll('[data-quantity-control]').forEach(function (control) {
        var input = control.querySelector('[data-quantity-input]');
        var decrease = control.querySelector('[data-quantity-decrease]');
        var increase = control.querySelector('[data-quantity-increase]');
        if (!input || !decrease || !increase) return;

        function bounds() {
            var minimum = Number(input.min);
            var maximum = Number(input.max);
            minimum = Number.isInteger(minimum) && minimum >= 1 ? minimum : 1;
            maximum = Number.isInteger(maximum) && maximum >= minimum ? maximum : minimum;
            return {minimum: minimum, maximum: maximum};
        }

        function updateButtons() {
            var limits = bounds();
            var count = input.valueAsNumber;
            var unavailable = input.disabled || input.readOnly;
            decrease.disabled = unavailable || (Number.isFinite(count) && count <= limits.minimum);
            increase.disabled = unavailable || (Number.isFinite(count) && count >= limits.maximum);
        }

        function changeQuantity(direction) {
            if (input.disabled || input.readOnly) return;
            var limits = bounds();
            var count = input.valueAsNumber;
            var next = Number.isFinite(count)
                ? (direction > 0 ? Math.floor(count) + 1 : Math.ceil(count) - 1)
                : limits.minimum;
            next = Math.max(limits.minimum, Math.min(limits.maximum, next));
            var previous = input.value;
            input.value = String(next);
            updateButtons();
            if (input.value !== previous) {
                input.dispatchEvent(new Event('input', {bubbles: true}));
                input.dispatchEvent(new Event('change', {bubbles: true}));
            }
        }

        decrease.addEventListener('click', function () { changeQuantity(-1); });
        increase.addEventListener('click', function () { changeQuantity(1); });
        input.addEventListener('input', updateButtons);
        input.addEventListener('change', updateButtons);
        window.addEventListener('pageshow', updateButtons);
        updateButtons();
        control.classList.add('is-enhanced');
        decrease.hidden = false;
        increase.hidden = false;
    });
}());
