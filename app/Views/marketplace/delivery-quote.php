<?php use BidSquare\Views\View; ?>
<div aria-live="polite" aria-atomic="true">
    <h2>Order estimate</h2>
    <dl class="stat-grid">
        <div><dt>Item subtotal</dt><dd data-quote-subtotal>EGP <?= View::escape($subtotal) ?></dd></div>
        <div><dt>Delivery fee</dt><dd data-quote-delivery>Select a delivery region</dd></div>
        <div><dt>Estimated total</dt><dd data-quote-total>Calculated when you continue</dd></div>
    </dl>
</div>
<p class="field-hint">The server confirms the delivery fee and total when you continue.</p>
<noscript><p>Select a region to see its delivery fee in the list. The final total appears after you continue.</p></noscript>
