<header class="site-header">
    <div class="container header-content">
        <a class="brand" href="/" aria-label="BidSquare home"><span class="brand-mark" aria-hidden="true">B</span><span class="brand-name">BIDSQUARE</span></a>
        <form class="header-search" method="get" action="/products" role="search">
            <label class="visually-hidden" for="header-q">Search listings</label>
            <input id="header-q" type="search" name="q" maxlength="100" placeholder="Search listings">
            <button type="submit">Search</button>
        </form>
        <nav class="header-nav" aria-label="Main navigation">
            <?php if (!empty($categories)): ?><details class="category-menu">
                <summary>Categories</summary>
                <div class="category-menu-panel">
                    <div class="category-menu-heading">
                        <strong>Browse categories</strong>
                        <a href="/products">All categories</a>
                    </div>
                    <div class="category-menu-grid">
                        <?php
                        $topCategories = array_values(array_filter(isset($categories) ? $categories : array(), static function (array $category): bool {
                            return $category['parent_id'] === null;
                        }));
                        foreach ($topCategories as $category):
                            $image = \BidSquare\Support\CategoryImage::url($category['name'], $category['slug']);
                        ?>
                            <a class="category-menu-item" href="/category?slug=<?= \BidSquare\Views\View::escape($category['slug']) ?>">
                                <span class="category-menu-image"><img src="<?= \BidSquare\Views\View::escape($image) ?>" alt="" loading="lazy"></span>
                                <span><?= \BidSquare\Views\View::escape(\BidSquare\Views\View::categoryName($category['name'])) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </details><?php else: ?><a href="/products">Categories</a><?php endif; ?>
            <a href="/products">Browse</a>
            <a href="/products?type=auction">Auctions</a>
            <?php if (!is_array($authUser) || array_intersect(['buyer','seller'], $authUser['roles'] ?? [])): ?>
                <a class="nav-favourite" href="/watchlist" aria-label="Favourites" title="Favourites">&#9825;</a>
                <a href="/cart">Basket</a>
            <?php endif; ?>
            <?php if (!is_array($authUser) || !empty($authUser['roles'])): ?><a href="/dashboard">Dashboard</a><?php endif; ?>
            <?php if (is_array($authUser)): ?>
                <a class="nav-create" href="/account">Your account</a>
                <?php if ($csrfToken !== null): ?><form class="nav-logout" method="post" action="/logout"><input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>"><button type="submit">Sign out</button></form><?php endif; ?>
            <?php else: ?>
                <a href="/login">Sign in</a>
                <a class="nav-create" href="/register">Create account</a>
            <?php endif; ?>
        </nav>
    </div>
</header>
