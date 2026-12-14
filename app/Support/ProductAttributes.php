<?php
declare(strict_types=1);

namespace BidSquare\Support;

use BidSquare\Services\CatalogValidationException;
use PDO;

/**
 * Product attributes: controlled vocabularies for style, period and material, plus a free-text designer.
 * Values are validated server-side; the form and sidebar only mirror these lists.
 */
final class ProductAttributes
{
    private const CONTROLLED = array(
        'style' => array('label' => 'Style', 'values' => array(
            'Mid-century modern', 'Art Deco', 'Scandinavian', 'Industrial', 'Minimalist', 'Other')),
        'period' => array('label' => 'Period', 'values' => array(
            '1920s-30s', '1940s-50s', '1960s-70s', '1980s-90s', '2000s onward')),
        'material' => array('label' => 'Material', 'values' => array(
            'Wood', 'Metal', 'Glass', 'Leather', 'Ceramic', 'Fabric', 'Stone', 'Other')),
    );

    private const FREE_TEXT = array(
        'designer' => array('label' => 'Artist, designer or maker', 'min' => 2, 'max' => 80),
    );

    /** @return array<string,string> key => label, in display order */
    public static function labels(): array
    {
        $labels = array();
        foreach (self::CONTROLLED as $key => $def) { $labels[$key] = $def['label']; }
        foreach (self::FREE_TEXT as $key => $def) { $labels[$key] = $def['label']; }
        return $labels;
    }

    /** @return string[] */
    public static function options(string $key): array
    {
        return isset(self::CONTROLLED[$key]) ? self::CONTROLLED[$key]['values'] : array();
    }

    public static function isFreeText(string $key): bool
    {
        return isset(self::FREE_TEXT[$key]);
    }

    /**
     * Reads attr_* form fields. Empty fields are skipped; invalid values raise a validation error.
     * @return array<string,string>
     */
    public static function fromInput(array $input): array
    {
        $attributes = array();
        foreach (array_keys(self::labels()) as $key) {
            if (array_key_exists('attr_' . $key, $input) && !is_string($input['attr_' . $key])) {
                throw new CatalogValidationException('Choose valid attribute text.', 'attr_' . $key);
            }
            $raw = isset($input['attr_' . $key]) && is_string($input['attr_' . $key]) ? trim($input['attr_' . $key]) : '';
            if ($raw === '') { continue; }
            if (!preg_match('//u', $raw)) {
                throw new CatalogValidationException('Attribute text is not valid UTF-8.', 'attr_' . $key);
            }
            $attributes[$key] = self::validatedValue($key, $raw);
        }
        return $attributes;
    }

    /** Validates a single value for a key, used by both listing forms and search filters. */
    public static function validatedValue(string $key, string $value): string
    {
        if (isset(self::CONTROLLED[$key])) {
            if (!in_array($value, self::CONTROLLED[$key]['values'], true)) {
                throw new CatalogValidationException('Choose a valid ' . strtolower(self::CONTROLLED[$key]['label']) . '.', 'attr_' . $key);
            }
            return $value;
        }
        if (isset(self::FREE_TEXT[$key])) {
            $length = preg_match_all('/./us', $value, $characters);
            if ($length === false) {
                throw new CatalogValidationException('Attribute text is not valid UTF-8.', 'attr_' . $key);
            }
            if ($length < self::FREE_TEXT[$key]['min'] || $length > self::FREE_TEXT[$key]['max']) {
                throw new CatalogValidationException('Artist, designer or maker must be 2 to 80 characters.', 'attr_' . $key);
            }
            return $value;
        }
        throw new CatalogValidationException('Unknown attribute.', $key);
    }

    /** @return array<string,string> */
    public static function forProduct(PDO $pdo, int $productId): array
    {
        $statement = $pdo->prepare('SELECT attribute_key, attribute_value FROM product_attributes WHERE product_id = :id');
        $statement->execute(array(':id' => $productId));
        $attributes = array();
        foreach ($statement->fetchAll() as $row) { $attributes[(string) $row['attribute_key']] = (string) $row['attribute_value']; }
        $ordered = array();
        foreach (array_keys(self::labels()) as $key) { if (isset($attributes[$key])) { $ordered[$key] = $attributes[$key]; } }
        return $ordered;
    }

    /** Replaces all attributes for a product inside the caller's transaction. */
    public static function replace(PDO $pdo, int $productId, array $attributes): void
    {
        $pdo->prepare('DELETE FROM product_attributes WHERE product_id = :id')->execute(array(':id' => $productId));
        if (!$attributes) { return; }
        $insert = $pdo->prepare('INSERT INTO product_attributes (product_id, attribute_key, attribute_value) VALUES (:id, :key, :value)');
        foreach ($attributes as $key => $value) {
            $insert->execute(array(':id' => $productId, ':key' => $key, ':value' => $value));
        }
    }
}
