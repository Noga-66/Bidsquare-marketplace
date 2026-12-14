<?php
use BidSquare\Views\View;
use BidSquare\Support\CatalogFilterLinks;
use BidSquare\Support\CategoryImage;
$collection = $category ? CategoryImage::key($category['name'], $category['slug']) : '';
$parent = null;
if (isset($category['parent_id'])) {
    foreach ($categories as $candidate) {
        if ((int) $candidate['id'] === (int) $category['parent_id']) { $parent = $candidate; break; }
    }
}
$base = $baseUrl;
$extraQuery = isset($baseQuery) && is_array($baseQuery) ? $baseQuery : array();
$activeCategoryId = isset($filters['category_id']) && is_string($filters['category_id']) ? $filters['category_id'] : '';
$currentType = isset($filters['type']) && is_string($filters['type']) ? $filters['type'] : '';
$currentCondition = isset($filters['condition']) && is_string($filters['condition']) ? trim($filters['condition']) : '';
$conditionOptions = isset($result['conditions']) && is_array($result['conditions']) ? $result['conditions'] : array();
if ($currentCondition !== '' && !in_array($currentCondition, $conditionOptions, true)) { $conditionOptions[] = $currentCondition; }
$currentSort = isset($filters['sort']) && is_string($filters['sort']) ? $filters['sort'] : 'newest';
$currentPerPage = isset($filters['per_page']) && is_string($filters['per_page']) ? $filters['per_page'] : '12';
$currentEnding = isset($filters['ending_within']) && is_string($filters['ending_within']) ? $filters['ending_within'] : '';
$topCategories = array_values(array_filter($categories, static function ($c) { return $c['parent_id'] === null; }));
$categoryNamesById = array();
foreach ($categories as $cat) { $categoryNamesById[(int) $cat['id']] = View::categoryName($cat['name']); }
$categoryQuery = array();
foreach (array('q', 'type', 'condition', 'seller_id', 'min_price', 'max_price', 'ending_within', 'sort', 'per_page', 'attr_style', 'attr_period', 'attr_material', 'attr_designer') as $key) {
    if (isset($filters[$key]) && is_string($filters[$key]) && $filters[$key] !== '') { $categoryQuery[$key] = $filters[$key]; }
}
$categoryDisplayName = $category !== null ? View::categoryName($category['name']) : $pageTitle;
$sorts = array(
    'newest' => 'Newest',
    'ending_soon' => 'Ending soon',
    'most_bids' => 'Most bids',
    'most_watched' => 'Most watched',
    'price_asc' => 'Price: low to high',
    'price_desc' => 'Price: high to low',
);
$hiddenQuery = array_merge($extraQuery);
$clearQuery = $extraQuery;
if ($feedTab !== null) { $clearQuery['tab'] = $feedTab; }
$catalogQuery = CatalogFilterLinks::query($filters, $extraQuery, $feedTab);
$filterChips = empty($error) ? CatalogFilterLinks::chips($catalogQuery, $categoryNamesById, $category !== null, $base) : array();
$maySaveSearch = is_array($authUser) && !empty($authUser['roles']) && array_intersect(array('buyer', 'seller'), $authUser['roles']) && $csrfToken !== null;
$shownCount = count($result['items']);
$firstResult = $shownCount > 0 ? ((int) $result['page'] - 1) * (int) $result['page_size'] + 1 : 0;
$lastResult = $shownCount > 0 ? $firstResult + $shownCount - 1 : 0;
?>
<section class="page-shell container" aria-labelledby="page-title">
    <nav class="breadcrumb" aria-label="Breadcrumb"><a href="/">Home</a> <span aria-hidden="true">/</span>
        <?php if ($category !== null): ?><a href="/products">Listings</a> <span aria-hidden="true">/</span>
            <?php if ($parent): ?><a href="/category?slug=<?= View::escape(rawurlencode($parent['slug'])) ?>"><?= View::escape(View::categoryName($parent['name'])) ?></a> <span aria-hidden="true">/</span><?php endif; ?>
            <span><?= View::escape($categoryDisplayName) ?></span>
        <?php elseif ($feedTab !== null): ?><span>Feed</span>
        <?php else: ?><span>Listings</span><?php endif; ?>
    </nav>

    <?php if ($collection === 'accessories'): ?>
        <section class="category-hero category-hero-luxury" aria-label="Jewelry and watches collection">
            <img src="/assets/luxury/jewelry.jpg" alt="Jewelry collection photograph">
            <div class="category-hero-content">
                <p class="eyebrow">Curated collection</p>
                <h2>Jewelry &amp; watches</h2>
                <p>Explore timeless pieces, exceptional craftsmanship and remarkable watches.</p>
                <a class="button button-primary" href="#listing-results">Shop the collection</a>
            </div>
        </section>
    <?php elseif ($collection === 'home-and-living'): ?>
        <section class="category-hero category-hero-luxury" aria-label="Home and living collection">
            <img src="/assets/luxury/home-living-banner.jpg" alt="Elegant beige dining room and home decor">
            <div class="category-hero-content">
                <p class="eyebrow">Curated interior collection</p>
                <h2>Home, comfort &amp; elegance</h2>
                <p>Explore refined furniture, warm lighting and elegant decor for every room.</p>
                <a class="button button-primary" href="#listing-results">Shop home and living</a>
            </div>
        </section>
    <?php elseif ($collection === 'decorative-arts'): ?>
        <section class="category-hero category-hero-luxury" aria-label="Decorative Arts collection">
            <img src="/assets/luxury/decorative-arts-banner.jpg" alt="Afro Boho terracotta wall art room">
            <div class="category-hero-content">
                <p class="eyebrow">Curated Decorative Arts</p>
                <h2>Art for expressive spaces</h2>
                <p>Discover paintings, sculptures and statement wall art for memorable interiors.</p>
                <a class="button button-primary" href="#listing-results">Shop Decorative Arts</a>
            </div>
        </section>
    <?php elseif ($collection === 'fine-arts'): ?>
        <section class="category-hero category-hero-luxury" aria-label="Fine Arts collection">
            <img src="/assets/luxury/fine-arts-banner.jpg" alt="Fine art dancer painting">
            <div class="category-hero-content">
                <p class="eyebrow">Curated Fine Arts</p>
                <h2>Art with a story to tell</h2>
                <p>Discover expressive portraits, colorful paintings and distinctive works of art.</p>
                <a class="button button-primary" href="#listing-results">Explore Fine Arts</a>
            </div>
        </section>
    <?php elseif ($collection === 'antique'): ?>
        <section class="category-hero category-hero-luxury" aria-label="Antique collection">
            <img src="/assets/luxury/antique-banner.jpg?v=2" alt="Vintage floral porcelain tea service">
            <div class="category-hero-content">
                <p class="eyebrow">Curated Antique Collection</p>
                <h2>Timeless pieces, enduring character</h2>
                <p>Explore vintage furniture, decorative objects and classic collectibles.</p>
                <a class="button button-primary" href="#listing-results">Explore antiques</a>
            </div>
        </section>
    <?php elseif ($collection === 'electronics'): ?>
        <section class="category-hero category-hero-luxury" aria-label="Electronics collection">
            <img src="/assets/luxury/electronics-banner.jpg" alt="Modern electronics desk setup">
            <div class="category-hero-content">
                <p class="eyebrow">Curated technology</p>
                <h2>Smarter tech, every day</h2>
                <p>Discover smartphones, computers and tablets selected for work and play.</p>
                <a class="button button-primary" href="#listing-results">Shop electronics</a>
            </div>
        </section>
    <?php elseif ($collection === 'fashion'): ?>
        <section class="fashion-category-hero" aria-label="Fashion collection">
            <div class="fashion-category-copy">
                <p class="eyebrow">Curated fashion</p>
                <h2>Style, reimagined</h2>
                <p>Discover bags, shoes and polished suits for women and men through live auctions and fixed-price listings.</p>
                <a class="button button-primary" href="#listing-results">Shop fashion</a>
            </div>
            <div class="fashion-category-images" aria-hidden="true">
                <img class="fashion-category-main" src="/assets/luxury/tote.jpg" alt="">
                <img class="fashion-category-small" src="/assets/luxury/sneakers.jpg" alt="">
                <img class="fashion-category-detail" src="/assets/luxury/womens-suits-burgundy.jpg" alt="">
            </div>
        </section>
    <?php endif; ?>

    <?php if ($children): ?>
        <nav class="collection-branches" aria-label="Browse <?= View::escape($categoryDisplayName) ?> collections">
            <?php foreach ($children as $child): ?>
                <a class="collection-branch" href="<?= View::escape('/category?' . http_build_query(array_merge($categoryQuery, array('slug' => $child['slug'])))) ?>">
                    <img src="<?= View::escape(CategoryImage::url($child['name'], $child['slug'])) ?>" alt="" width="128" height="128">
                    <span><?= View::escape(View::categoryName($child['name'])) ?></span>
                    <span class="branch-arrow" aria-hidden="true">&rarr;</span>
                </a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <div class="listing-head">
        <div>
            <p class="eyebrow"><?= $category !== null ? 'Category' : ($feedTab !== null ? 'Your feed' : 'Browse BidSquare') ?></p>
            <h1 id="page-title"><?= View::escape($categoryDisplayName) ?></h1>
            <p class="page-intro">Prices are in Egyptian pounds (EGP). Every listing is reviewed before it is published.</p>
        </div>
        <div class="listing-heading-actions">
            <p class="catalog-count" data-catalog-count aria-live="polite"><?php if ($shownCount > 0): ?>Showing <strong><?= $firstResult ?>–<?= $lastResult ?></strong> of <strong><?= (int) $result['total'] ?></strong> listings<?php else: ?><strong>0</strong> listings<?php endif; ?></p>
            <?php if ($maySaveSearch): ?><a class="button button-secondary" href="#save-search">Save this search</a><?php endif; ?>
        </div>
    </div>

    <?php if ($feedTab !== null): ?>
        <nav class="feed-tabs" aria-label="Feed tabs">
            <?php foreach ($feedTabs as $tab): ?>
                <a href="/feed?tab=<?= View::escape($tab['key']) ?>" class="<?= $tab['key'] === $feedTab ? 'is-active' : '' ?>" <?= $tab['key'] === $feedTab ? 'aria-current="page"' : '' ?>><?= View::escape($tab['label']) ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <?php if (!empty($error)): ?><p class="notice notice-error" role="alert" data-catalog-error><?= View::escape($error) ?></p><?php endif; ?>

    <div class="listing-layout">
        <details class="listing-filter-panel" data-catalog-filters open>
        <summary>Filters<span class="filter-count" data-active-filter-count <?= $filterChips ? '' : 'hidden' ?>><?= count($filterChips) ?> active</span></summary>
        <form method="get" action="<?= View::escape($base) ?>" id="catalog-filters" class="listing-sidebar" aria-label="Listing filters" data-ajax-search>
        <?php if ($category !== null && !isset($extraQuery['slug'])): ?><input type="hidden" name="category_id" value="<?= (int) $category['id'] ?>"><?php endif; ?>
        <?php foreach ($extraQuery as $k => $v): ?><input type="hidden" name="<?= View::escape($k) ?>" value="<?= View::escape($v) ?>"><?php endforeach; ?>
        <?php if ($feedTab !== null): ?><input type="hidden" name="tab" value="<?= View::escape($feedTab) ?>"><?php endif; ?>
        <?php if (isset($filters['seller_id']) && is_string($filters['seller_id']) && $filters['seller_id'] !== ''): ?><input type="hidden" name="seller_id" value="<?= View::escape($filters['seller_id']) ?>"><?php endif; ?>
            <div class="filter-card">
                <h2 class="filter-title">Search</h2>
                <label class="visually-hidden" for="f-q">Search listings</label>
                <input id="f-q" type="search" name="q" maxlength="100" placeholder="Keyword, brand, style" value="<?= View::escape(isset($filters['q']) && is_string($filters['q']) ? $filters['q'] : '') ?>">
            </div>

            <?php if ($category === null): ?>
                <div class="filter-card">
                    <label class="filter-select" for="f-category">Category
                        <select name="category_id" id="f-category">
                            <option value="">All categories</option>
                            <?php foreach ($categories as $cat): ?>
                                <?php $optionName = ($cat['parent_id'] !== null && isset($categoryNamesById[(int) $cat['parent_id']]) ? $categoryNamesById[(int) $cat['parent_id']] . ' / ' : '') . View::categoryName($cat['name']); ?>
                                <option value="<?= (int) $cat['id'] ?>" <?= $activeCategoryId === (string) $cat['id'] ? 'selected' : '' ?>><?= View::escape($optionName) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
            <?php endif; ?>

            <fieldset class="filter-card">
                <legend class="filter-title">Listing type</legend>
                <label class="radio-row"><input type="radio" name="type" value="" <?= $currentType === '' ? 'checked' : '' ?>> All</label>
                <label class="radio-row"><input type="radio" name="type" value="fixed" <?= $currentType === 'fixed' ? 'checked' : '' ?>> Buy now</label>
                <label class="radio-row"><input type="radio" name="type" value="auction" <?= $currentType === 'auction' ? 'checked' : '' ?>> Auction</label>
            </fieldset>

            <div class="filter-card">
                <label class="filter-select" for="f-ending">Auction ending
                    <select name="ending_within" id="f-ending">
                        <option value="">Any time</option>
                        <?php foreach (array('1d' => 'Within 24 hours', '7d' => 'Within 7 days', '30d' => 'Within 30 days') as $value => $label): ?>
                            <option value="<?= $value ?>" <?= $currentEnding === $value ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <p class="field-hint">Shows auctions that have not ended and finish within your chosen period.</p>
            </div>

            <div class="filter-card">
                <label class="filter-select" for="f-condition">Condition
                    <select name="condition" id="f-condition">
                        <option value="">Any condition</option>
                        <?php foreach ($conditionOptions as $conditionOption): ?>
                            <option value="<?= View::escape($conditionOption) ?>" <?= $currentCondition === $conditionOption ? 'selected' : '' ?>><?= View::escape($conditionOption) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>

            <fieldset class="filter-card">
                <legend class="filter-title">Price (EGP)</legend>
                <div class="price-range">
                    <label>Min<input type="number" name="min_price" min="0" max="9999999999.99" step="0.01" inputmode="decimal" placeholder="0" value="<?= View::escape(isset($filters['min_price']) && is_string($filters['min_price']) ? $filters['min_price'] : '') ?>"></label>
                    <label>Max<input type="number" name="max_price" min="0" max="9999999999.99" step="0.01" inputmode="decimal" placeholder="Any" value="<?= View::escape(isset($filters['max_price']) && is_string($filters['max_price']) ? $filters['max_price'] : '') ?>"></label>
                </div>
                <p class="field-hint">For auctions, this filters the current bid.</p>
            </fieldset>

            <fieldset class="filter-card">
                <legend class="filter-title">Style and era</legend>
                <?php foreach (array('style' => 'Style', 'period' => 'Period', 'material' => 'Material') as $attrKey => $attrLabel): $attrCurrent = isset($filters['attr_' . $attrKey]) && is_string($filters['attr_' . $attrKey]) ? $filters['attr_' . $attrKey] : ''; ?>
                    <label class="filter-select"><?= $attrLabel ?>
                        <select name="attr_<?= $attrKey ?>">
                            <option value="">Any</option>
                            <?php foreach (\BidSquare\Support\ProductAttributes::options($attrKey) as $option): ?>
                                <option value="<?= View::escape($option) ?>" <?= $attrCurrent === $option ? 'selected' : '' ?>><?= View::escape($option) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endforeach; ?>
                <label class="filter-select">Artist, designer or maker
                    <input name="attr_designer" maxlength="80" placeholder="Any" value="<?= View::escape(isset($filters['attr_designer']) && is_string($filters['attr_designer']) ? $filters['attr_designer'] : '') ?>">
                </label>
            </fieldset>

            <?php if ($category !== null): ?>
            <div class="filter-card">
                <h2 class="filter-title">Categories</h2>
                <ul class="category-links">
                    <li><a href="<?= View::escape('/products' . ($categoryQuery ? '?' . http_build_query($categoryQuery) : '')) ?>">All categories</a></li>
                    <?php foreach ($topCategories as $cat): ?>
                        <li><a href="<?= View::escape('/category?' . http_build_query(array_merge($categoryQuery, array('slug' => $cat['slug'])))) ?>" class="<?= $activeCategoryId === (string) $cat['id'] ? 'is-active' : '' ?>"><?= View::escape(View::categoryName($cat['name'])) ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <div class="filter-actions-stack">
                <button class="button button-primary" type="submit">Apply filters</button>
                <a class="button button-secondary" href="<?= View::escape($base . ($clearQuery ? '?' . http_build_query($clearQuery) : '')) ?>">Clear all</a>
            </div>
        </form>
        </details>

        <div class="listing-main" id="listing-results">
            <div data-active-filters><?= $this->partial('catalog/filter-chips', array(
                'filterChips' => $filterChips,
                'clearUrl' => $base . ($clearQuery ? '?' . http_build_query($clearQuery) : '') . '#listing-results',
            )) ?></div>
            <div class="listing-toolbar">
                <label class="toolbar-field">Sort by
                    <select name="sort" form="catalog-filters">
                        <?php foreach ($sorts as $key => $label): ?>
                            <option value="<?= View::escape($key) ?>" <?= $currentSort === $key ? 'selected' : '' ?>><?= View::escape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="toolbar-field">Show
                    <select name="per_page" form="catalog-filters">
                        <?php foreach (array('12', '24', '48') as $size): ?>
                            <option value="<?= $size ?>" <?= $currentPerPage === $size ? 'selected' : '' ?>><?= $size ?> per page</option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="button button-secondary" type="submit" form="catalog-filters">Update results</button>
            </div>

            <div data-catalog-items aria-live="polite">
                <?= $this->partial('catalog/results', array('items' => $result['items'], 'authUser' => $authUser, 'csrfToken' => $csrfToken)) ?>
            </div>
            <?php $pages = (int) ceil($result['total'] / $result['page_size']); ?>
            <nav class="pagination" aria-label="Listing pages" data-catalog-pagination <?= $pages > 1 ? '' : 'hidden' ?>>
                        <?php
                            $pageQuery = $catalogQuery;
                        ?>
                <?php if ($pages > 1): ?>
                    <?php if ($result['page'] > 1): $prev = $pageQuery; $prev['page'] = $result['page'] - 1; ?><a class="button button-secondary" data-ajax-page="<?= (int) $result['page'] - 1 ?>" href="<?= View::escape($base . '?' . http_build_query($prev)) ?>">Previous</a><?php endif; ?>
                    <span>Page <?= (int) $result['page'] ?> of <?= $pages ?></span>
                    <?php if ($result['page'] < $pages): $next = $pageQuery; $next['page'] = $result['page'] + 1; ?><a class="button button-secondary" data-ajax-page="<?= (int) $result['page'] + 1 ?>" href="<?= View::escape($base . '?' . http_build_query($next)) ?>">Next</a><?php endif; ?>
                <?php endif; ?>
            </nav>
        </div>
    </div>

    <?php if ($category !== null && !empty($category['description'])): ?>
        <section class="category-copy" aria-labelledby="about-category">
            <h2 id="about-category">About <?= View::escape($categoryDisplayName) ?></h2>
            <p><?= View::escape($category['description']) ?></p>
        </section>
    <?php endif; ?>

    <?php if ($maySaveSearch): ?>
        <form method="post" action="/searches" class="save-search-form" id="save-search">
            <input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>">
            <div data-saved-filters hidden><?= $this->partial('catalog/saved-filters', array('filters' => $filters)) ?></div>
            <label>Save this search as
                <input name="name" required minlength="2" maxlength="100" placeholder="e.g. Mid-century lamps under 2000">
            </label>
            <button class="button button-secondary" type="submit">Save search</button>
        </form>
    <?php endif; ?>
</section>
