<?php
declare(strict_types=1);

namespace BidSquare\Support;

/** Cards crop the original photo; detail galleries display that same photo fully. */
final class ProductCardImage
{
    public static function source(array $product): ?string
    {
        if (!empty($product['image_id'])) {
            return '/product-image?id=' . (int) $product['image_id'];
        }
        $original = $product['demo_image_url'] ?? null;
        return is_string($original) && $original !== '' ? $original : null;
    }
}
