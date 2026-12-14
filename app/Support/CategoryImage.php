<?php
declare(strict_types=1);

namespace BidSquare\Support;

/** Source-owned collection artwork; category names never become file paths. */
final class CategoryImage
{
    // Keyed by normalized category slug. Only these local asset names can become URLs.
    private const COLLECTIONS = array(
        // Card image, carousel image, carousel caption.
        'accessories' => ['accessories-category', 'jewelry', 'Discover necklaces, earrings and watches.'],
        'electronics' => ['laptop-stand', 'electronics-banner', 'Explore phones, computers and tablets for work and play.'],
        'fashion' => ['womens-suits-burgundy', 'womens-suits-cream', 'Find tailored suits, shoes and bags.'],
        'home-and-living' => ['vase', 'home-living-banner', 'Find furniture and accents for every room.'],
        'decorative-arts' => ['decorative-arts-category', 'decorative-arts-banner', 'Explore wall art and decorative objects.'],
        'antique' => ['antique-category', 'antique-banner', 'Discover heirloom clocks, furniture and porcelain.'],
        'fine-arts' => ['fine-arts-category', 'fine-arts-banner', 'Browse portraits, paintings and contemporary art.'],
        'bags' => ['tote', 'burgundy-bag'],
        'shoes' => ['formal-leather-shoes', 'shoe-blue-bow-pumps'],
        'smartphones-and-smartwatches' => ['electronics-oppo-find-n5', 'electronics-amoled-smartwatch'],
        'computers-and-accessories' => ['electronics-ultrawide-workstation', 'electronics-macbook-air-m3'],
        'tablets-and-ereaders' => ['electronics-tablet-keyboard', 'electronics-lenovo-idea-tab'],
        'mens-suits' => ['mens-suits-navy', 'mens-suits-groom'],
        'womens-suits' => ['womens-suits-cream', 'womens-suits-navy'],
        'watches' => ['hero-watch', 'gold-watch'],
        'jewelry' => ['jewelry', 'jewelry-blue-statement-set'],
        'cameras' => ['camera', 'camera'],
    );

    public static function key(string $name, string $slug = ''): string
    {
        foreach ([$slug, $name] as $value) {
            $value = str_replace(['’', "'", '&'], ['', '', ' and '], strtolower(trim($value)));
            $key = trim((string) preg_replace('/[^a-z0-9]+/', '-', $value), '-');
            if (str_starts_with($key, 'demo-')) { $key = substr($key, 5); }
            $key = ['home-living' => 'home-and-living', 'antiques' => 'antique',
                'fine-art' => 'fine-arts', 'camera' => 'cameras', 'watch' => 'watches'][$key] ?? $key;
            if (isset(self::COLLECTIONS[$key])) { return $key; }
        }
        return '';
    }

    public static function url(string $name, string $slug = ''): string
    {
        $image = self::COLLECTIONS[self::key($name, $slug)][0] ?? null;
        return $image ? '/assets/luxury/' . $image . '.jpg' : '/favicon.svg';
    }

    public static function heroUrl(string $name, string $slug = ''): string
    {
        $image = self::COLLECTIONS[self::key($name, $slug)][1] ?? null;
        return $image ? '/assets/luxury/' . $image . '.jpg' : self::url($name, $slug);
    }

    public static function caption(string $name, string $slug): string
    {
        return self::COLLECTIONS[self::key($name, $slug)][2] ?? 'Browse listings in this category.';
    }
}
