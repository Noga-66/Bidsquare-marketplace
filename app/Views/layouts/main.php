<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0f2a44">
    <meta name="description" content="BidSquare: fixed-price listings and timed auctions priced in Egyptian pounds.">
    <?php
    $assetRoot = dirname(__DIR__, 3) . '/public/assets';
    $cssAsset = $assetRoot . '/css/app.css';
    $marketplaceAsset = $assetRoot . '/js/marketplace.js';
    $cssVersion = is_file($cssAsset) ? (string) filemtime($cssAsset) : '';
    $marketplaceVersion = is_file($marketplaceAsset) ? (string) filemtime($marketplaceAsset) : '';
    ?>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <title><?= \BidSquare\Views\View::escape($title) ?></title>
    <link rel="stylesheet" href="/assets/css/app.css<?= $cssVersion === '' ? '' : '?v=' . rawurlencode($cssVersion) ?>">
    <script src="/assets/js/marketplace.js<?= $marketplaceVersion === '' ? '' : '?v=' . rawurlencode($marketplaceVersion) ?>" defer></script>
    <?php if (strpos($content, 'data-catalog-filters') !== false): ?><script src="/assets/js/catalog-browse.js" defer></script><?php endif; ?>
    <?php if (strpos($content, 'data-quantity-control') !== false): ?><script src="/assets/js/quantity-controls.js" defer></script><?php endif; ?>
    <?php if (strpos($content, 'data-delivery-quote="true"') !== false || strpos($content, 'data-cart-quote') !== false): ?><script src="/assets/js/checkout.js" defer></script><?php endif; ?>
    <?php if (isset($title) && strpos($title, 'Choose a new password') === 0): ?>
        <script src="/assets/js/password-reset.js" defer></script>
    <?php endif; ?>
    <?php if (isset($title) && strpos($title, 'listing') !== false): ?><script src="/assets/js/catalog-form.js" defer></script><?php endif; ?>
    <?php if (strpos($content, 'data-auction-ends-at') !== false || strpos($content, 'data-ajax-search') !== false): ?><script src="/assets/js/auction-countdown.js?v=<?= (int) filemtime($assetRoot . '/js/auction-countdown.js') ?>" defer></script><?php endif; ?>
    <?php if (isset($title) && strpos($title, 'Auction |') !== false): ?><script src="/assets/js/auction-live.js" defer></script><?php endif; ?>
</head>
<body>
    <?= $this->partial('partials/header', array(
        'categories' => isset($categories) && is_array($categories) ? $categories : array(),
        'authUser' => isset($authUser) && is_array($authUser) ? $authUser : null,
        'csrfToken' => isset($csrfToken) && is_string($csrfToken) ? $csrfToken : null,
    )) ?>
    <main id="main-content">
        <?= $content ?>
    </main>
    <?= $this->partial('partials/footer', ['authUser' => $authUser ?? null]) ?>
</body>
</html>
