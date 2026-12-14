<?php
declare(strict_types=1);

namespace BidSquare\Services;

use RuntimeException;

/** Inspects image bytes and headers; submitted filenames and extensions are ignored. */
final class ProductImageValidator
{
    private const MAX_BYTES = 5000000;
    private const MAX_DIMENSION = 4000;

    public static function inspect(string $temporaryPath): array
    {
        if (!is_file($temporaryPath) || is_link($temporaryPath) || !is_readable($temporaryPath)) {
            throw new CatalogValidationException('Choose a readable image file.');
        }
        $size = filesize($temporaryPath);
        if (!is_int($size) || $size < 1 || $size > self::MAX_BYTES) {
            throw new CatalogValidationException('Each image must be no larger than 5 MB.');
        }
        if (!class_exists('finfo')) {
            throw new RuntimeException('Image inspection is unavailable.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($temporaryPath);
        $extensions = array(
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        );
        if (!is_string($mime) || !isset($extensions[$mime])) {
            throw new CatalogValidationException('Use a JPG, PNG, or WebP image.');
        }

        $image = @getimagesize($temporaryPath);
        if (!is_array($image) || !isset($image[0], $image[1], $image['mime'])
            || $image['mime'] !== $mime) {
            throw new CatalogValidationException('The uploaded file is not a valid image.');
        }
        $width = (int) $image[0];
        $height = (int) $image[1];
        if ($width < 1 || $height < 1 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            throw new CatalogValidationException('Images must be no larger than 4000 by 4000 pixels.');
        }

        return array(
            'mime_type' => $mime,
            'extension' => $extensions[$mime],
            'byte_size' => $size,
            'width' => $width,
            'height' => $height,
        );
    }
}
