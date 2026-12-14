<?php use BidSquare\Views\View; ?>
<?php if (!empty($filterChips)): ?>
    <nav class="active-filters" aria-label="Applied filters">
        <span class="active-filters-label">Applied filters</span>
        <?php foreach ($filterChips as $chip): ?>
            <a class="active-filter-chip" href="<?= View::escape($chip['url']) ?>" aria-label="Remove filter: <?= View::escape($chip['label']) ?>"><span><?= View::escape($chip['label']) ?></span><span aria-hidden="true">&times;</span></a>
        <?php endforeach; ?>
        <a class="active-filters-clear" href="<?= View::escape($clearUrl) ?>">Clear all</a>
    </nav>
<?php endif; ?>
