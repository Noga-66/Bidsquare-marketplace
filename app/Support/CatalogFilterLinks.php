<?php
declare(strict_types=1);

namespace BidSquare\Support;

/** Build native catalog navigation without carrying arbitrary request parameters. */
final class CatalogFilterLinks
{
    public static function query(array $filters, array $baseQuery = array(), ?string $feedTab = null): array
    {
        $query = array();
        foreach (array('q', 'category_id', 'type', 'condition', 'seller_id', 'min_price', 'max_price', 'ending_within', 'sort', 'per_page', 'attr_style', 'attr_period', 'attr_material', 'attr_designer') as $key) {
            if (isset($filters[$key]) && is_string($filters[$key]) && ($filters[$key] !== '' || ($key === 'type' && $feedTab !== null))) {
                $query[$key] = $filters[$key];
            }
        }
        if (isset($baseQuery['slug']) && is_string($baseQuery['slug'])) { $query['slug'] = $baseQuery['slug']; }
        if ($feedTab !== null) { $query['tab'] = $feedTab; }
        return $query;
    }

    /** Call only after successful search validation; a category landing page is context. */
    public static function chips(array $query, array $categoryNames, bool $categoryContext, string $base): array
    {
        $labels = array();
        if (isset($query['q']) && trim($query['q']) !== '') {
            preg_match('/\A.{0,100}/us', trim($query['q']), $match);
            $labels['q'] = 'Search: ' . ($match[0] ?? '');
        }
        if (!$categoryContext && isset($query['category_id']) && ctype_digit($query['category_id']) && (int) $query['category_id'] > 0) {
            $id = (int) $query['category_id'];
            $labels['category_id'] = 'Category: ' . ($categoryNames[$id] ?? '#' . $id);
        }
        $types = array('fixed' => 'Buy now', 'auction' => 'Auction');
        if (isset($query['type'], $types[$query['type']])) { $labels['type'] = $types[$query['type']]; }
        if (isset($query['condition']) && trim($query['condition']) !== '') { $labels['condition'] = 'Condition: ' . trim($query['condition']); }
        if (isset($query['seller_id']) && ctype_digit($query['seller_id']) && (int) $query['seller_id'] > 0) { $labels['seller_id'] = 'Seller #' . (int) $query['seller_id']; }
        foreach (array('min_price' => 'Min EGP ', 'max_price' => 'Max EGP ') as $key => $label) {
            if (isset($query[$key]) && trim($query[$key]) !== '') { $labels[$key] = $label . Money::decimal(Money::cents(trim($query[$key]))); }
        }
        $endings = array('1d' => 'Ending within 24 hours', '7d' => 'Ending within 7 days', '30d' => 'Ending within 30 days');
        if (isset($query['ending_within'], $endings[$query['ending_within']])) { $labels['ending_within'] = $endings[$query['ending_within']]; }
        foreach (ProductAttributes::labels() as $key => $label) {
            if (isset($query['attr_' . $key]) && trim($query['attr_' . $key]) !== '') { $labels['attr_' . $key] = $label . ': ' . trim($query['attr_' . $key]); }
        }
        $chips = array();
        foreach ($labels as $key => $label) {
            $remaining = $query;
            unset($remaining[$key]);
            // A feed tab supplies a type preset unless an explicit empty type overrides it.
            if ($key === 'type' && isset($remaining['tab'])) { $remaining['type'] = ''; }
            $chips[] = array('label' => $label, 'url' => $base . ($remaining ? '?' . http_build_query($remaining) : '') . '#listing-results');
        }
        return $chips;
    }
}
