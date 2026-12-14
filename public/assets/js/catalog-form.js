(function () {
    'use strict';
    var type = document.getElementById('purchase_type');
    var fixedFields = document.getElementById('fixed-fields');
    if (!type || !fixedFields) { return; }
    var price = document.getElementById('price');
    var stock = document.getElementById('stock_on_hand');
    function update() {
        var auction = type.value === 'auction';
        fixedFields.hidden = auction;
        if (price) {
            price.required = !auction;
            if (auction) { price.value = ''; }
        }
        if (stock) {
            stock.required = !auction;
            if (auction) { stock.value = '1'; }
        }
    }
    type.addEventListener('change', update);
    update();
}());
