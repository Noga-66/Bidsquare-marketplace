<?php
declare(strict_types=1);

namespace BidSquare\Services;

use Throwable;

/** Creates a disposable card rendition; the stored original is never modified. */
final class ProductThumbnail
{
    public const WIDTH = 640;
    public const HEIGHT = 800;
    private const MAX_BYTES = 5000000;
    private const MAX_DIMENSION = 4000;

    public static function render(array $image): array
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagecreatetruecolor')
            || !function_exists('imagewebp') || !function_exists('imagecopyresampled')) {
            return $image;
        }
        $contents = $image['contents'] ?? null;
        $mime = $image['mime_type'] ?? null;
        if (!is_string($contents) || strlen($contents) < 1 || strlen($contents) > self::MAX_BYTES
            || !in_array($mime, array('image/jpeg', 'image/png', 'image/webp'), true)) {
            return $image;
        }
        $metadata = @getimagesizefromstring($contents);
        if (!is_array($metadata) || ($metadata['mime'] ?? null) !== $mime) { return $image; }
        // GD drops EXIF without applying its display orientation. Keep such
        // originals intact so the browser can apply the intended rotation.
        if ($mime === 'image/jpeg' && self::jpegOrientation($contents) !== 1) { return $image; }
        $width = (int) ($metadata[0] ?? 0);
        $height = (int) ($metadata[1] ?? 0);
        if ($width < 1 || $height < 1 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION
            || !self::hasMemory($width, $height, strlen($contents))) {
            return $image;
        }

        $source = null;
        $canvas = null;
        $bufferLevel = ob_get_level();
        try {
            $source = @imagecreatefromstring($contents);
            if ($source === false) { return $image; }
            $canvas = @imagecreatetruecolor(self::WIDTH, self::HEIGHT);
            if ($canvas === false) { return $image; }
            $background = self::background($source, $width, $height);
            $color = imagecolorallocate($canvas, $background[0], $background[1], $background[2]);
            if ($color === false || !imagefill($canvas, 0, 0, $color)) { return $image; }
            imagealphablending($canvas, true);

            // A centered cover crop is allowed only when it discards at most 2%.
            $sourceWidth = $width;
            $sourceHeight = $height;
            $coverScale = max(self::WIDTH / $width, self::HEIGHT / $height);
            $retained = min(($width / $height) / (self::WIDTH / self::HEIGHT),
                (self::WIDTH / self::HEIGHT) / ($width / $height));
            if ($retained >= 0.98 && $coverScale <= 1) {
                $sourceWidth = min($width, (int) round(self::WIDTH / $coverScale));
                $sourceHeight = min($height, (int) round(self::HEIGHT / $coverScale));
                $targetWidth = self::WIDTH;
                $targetHeight = self::HEIGHT;
            } else {
                // Preserve the whole product and avoid enlarging small source files.
                $scale = min(1, self::WIDTH / $width, self::HEIGHT / $height);
                $targetWidth = max(1, (int) round($width * $scale));
                $targetHeight = max(1, (int) round($height * $scale));
            }
            if (!imagecopyresampled($canvas, $source,
                intdiv(self::WIDTH - $targetWidth, 2), intdiv(self::HEIGHT - $targetHeight, 2),
                intdiv($width - $sourceWidth, 2), intdiv($height - $sourceHeight, 2),
                $targetWidth, $targetHeight, $sourceWidth, $sourceHeight)) {
                return $image;
            }

            if (!ob_start()) { return $image; }
            $encoded = @imagewebp($canvas, null, 82);
            $thumbnail = ob_get_clean();
            if (!$encoded || !is_string($thumbnail) || $thumbnail === '' || strlen($thumbnail) > self::MAX_BYTES) {
                return $image;
            }
            return array_merge($image, array('contents' => $thumbnail, 'mime_type' => 'image/webp',
                'width' => self::WIDTH, 'height' => self::HEIGHT));
        } catch (Throwable $failure) {
            return $image;
        } finally {
            while (ob_get_level() > $bufferLevel) { ob_end_clean(); }
            if ($canvas !== null && $canvas !== false) { imagedestroy($canvas); }
            if ($source !== null && $source !== false) { imagedestroy($source); }
        }
    }

    /** Read only bounded JPEG APP1/IFD0 orientation; null means unsafe metadata. */
    private static function jpegOrientation(string $contents): ?int
    {
        $length = strlen($contents);
        if ($length < 4 || substr($contents, 0, 2) !== "\xff\xd8") { return null; }
        $offset = 2;
        for ($markers = 0; $markers < 2048 && $offset < $length; $markers++) {
            if (ord($contents[$offset]) !== 0xff) { return null; }
            while ($offset < $length && ord($contents[$offset]) === 0xff) { $offset++; }
            if ($offset >= $length) { return null; }
            $marker = ord($contents[$offset++]);
            if ($marker === 0xd9 || $marker === 0xda) { return 1; }
            if ($marker === 0x00 || $marker === 0xd8) { return null; }
            if ($marker === 0x01 || ($marker >= 0xd0 && $marker <= 0xd7)) { continue; }
            if ($offset + 2 > $length) { return null; }
            $segmentLength = ord($contents[$offset]) * 256 + ord($contents[$offset + 1]);
            if ($segmentLength < 2 || $segmentLength > $length - $offset) { return null; }
            $payload = $offset + 2;
            $payloadLength = $segmentLength - 2;
            if ($marker === 0xe1 && $payloadLength >= 4 && substr($contents, $payload, 4) === 'Exif') {
                if ($payloadLength < 6 || substr($contents, $payload, 6) !== "Exif\0\0") { return null; }
                $orientation = self::tiffOrientation(substr($contents, $payload + 6, $payloadLength - 6));
                if ($orientation !== 1) { return $orientation; }
            }
            $offset += $segmentLength;
        }
        return null;
    }

    private static function tiffOrientation(string $tiff): ?int
    {
        $length = strlen($tiff);
        if ($length < 14) { return null; }
        $byteOrder = substr($tiff, 0, 2);
        if ($byteOrder !== 'II' && $byteOrder !== 'MM') { return null; }
        $shortFormat = $byteOrder === 'II' ? 'v' : 'n';
        $longFormat = $byteOrder === 'II' ? 'V' : 'N';
        $magic = unpack($shortFormat, substr($tiff, 2, 2));
        if ($magic[1] !== 42) { return null; }
        $ifd = unpack($longFormat, substr($tiff, 4, 4))[1];
        if ($ifd < 8 || $ifd > $length - 2) { return null; }
        $count = unpack($shortFormat, substr($tiff, $ifd, 2))[1];
        if ($count > 512 || 2 + $count * 12 + 4 > $length - $ifd) { return null; }
        $orientation = 1;
        $found = false;
        for ($entry = 0; $entry < $count; $entry++) {
            $position = $ifd + 2 + $entry * 12;
            $tag = unpack($shortFormat, substr($tiff, $position, 2))[1];
            if ($tag !== 0x0112) { continue; }
            $type = unpack($shortFormat, substr($tiff, $position + 2, 2))[1];
            $values = unpack($longFormat, substr($tiff, $position + 4, 4))[1];
            if ($found || $type !== 3 || $values !== 1) { return null; }
            $orientation = unpack($shortFormat, substr($tiff, $position + 8, 2))[1];
            if ($orientation < 1 || $orientation > 8) { return null; }
            $found = true;
        }
        return $orientation;
    }

    private static function hasMemory(int $width, int $height, int $bytes): bool
    {
        $required = $width * $height * 8 + self::WIDTH * self::HEIGHT * 8 + $bytes * 2 + 16 * 1024 * 1024;
        $setting = trim((string) ini_get('memory_limit'));
        // Keep a bound even when the runtime itself has no configured limit.
        if ($required > 192 * 1024 * 1024) { return false; }
        if ($setting === '-1') { return true; }
        if (!preg_match('/\A([0-9]+)\s*([KMG]?)\z/i', $setting, $matches)) { return false; }
        $multipliers = array('' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824);
        $limit = (float) $matches[1] * $multipliers[strtoupper($matches[2])];
        return $limit > 0 && $required < $limit - memory_get_usage(true);
    }

    /** Match opaque photo corners; transparent corners use the neutral card background. */
    private static function background($source, int $width, int $height): array
    {
        $total = array(0, 0, 0);
        foreach (array(array(0, 0), array($width - 1, 0), array(0, $height - 1), array($width - 1, $height - 1)) as $corner) {
            $color = imagecolorsforindex($source, imagecolorat($source, $corner[0], $corner[1]));
            if (($color['alpha'] ?? 0) > 0) { return array(240, 244, 247); }
            $total[0] += $color['red'];
            $total[1] += $color['green'];
            $total[2] += $color['blue'];
        }
        return array((int) round($total[0] / 4), (int) round($total[1] / 4), (int) round($total[2] / 4));
    }
}
