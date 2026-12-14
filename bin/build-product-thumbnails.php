<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/autoload.php';

use BidSquare\Services\ProductImageValidator;
use BidSquare\Services\ProductThumbnail;
use BidSquare\Support\DemoAssets;
use BidSquare\Support\Environment;

// This utility reads only the existing local demo map and source-owned public
// photos. It neither connects to a database nor opens private uploaded images.
$thumbnailRoot = dirname(__DIR__);
$created = 0;
$existing = 0;
$skipped = 0;
try {
    Environment::load($thumbnailRoot . '/.env');
    if (!in_array(getenv('APP_ENV') ?: 'local', array('local', 'test'), true)
        || !preg_match('/\A[A-Za-z0-9_]+_test\z/', getenv('DB_NAME') ?: '')) {
        throw new RuntimeException('Local demo configuration is required.');
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')
        || !function_exists('imagecreatetruecolor') || !function_exists('imagecopyresampled')) {
        throw new RuntimeException('GD with WebP support is required.');
    }

    $publicRoot = realpath($thumbnailRoot . '/public');
    $assetsRoot = realpath($thumbnailRoot . '/public/assets');
    if ($publicRoot === false || $assetsRoot === false || dirname($assetsRoot) !== $publicRoot
        || is_link($thumbnailRoot . '/public') || is_link($thumbnailRoot . '/public/assets')) {
        throw new RuntimeException('Public asset storage is unavailable.');
    }
    $mapPath = $thumbnailRoot . '/storage/local-runtime/demo-catalog.json';
    if (!is_file($mapPath) || is_link($mapPath) || is_link(dirname($mapPath))
        || is_link($thumbnailRoot . '/storage') || !is_readable($mapPath)) {
        throw new RuntimeException('Local demo map is unavailable.');
    }
    $mapSize = filesize($mapPath);
    if (!is_int($mapSize) || $mapSize < 1 || $mapSize > 65536) {
        throw new RuntimeException('Local demo map is unavailable.');
    }
    $mapContents = file_get_contents($mapPath, false, null, 0, 65537);
    if (!is_string($mapContents) || strlen($mapContents) > 65536) {
        throw new RuntimeException('Local demo map is unavailable.');
    }
    $map = json_decode($mapContents, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($map) || ($map['demo'] ?? false) !== true
        || ($map['database'] ?? '') !== getenv('DB_NAME') || !is_array($map['images'] ?? null)) {
        throw new RuntimeException('Local demo map is unavailable.');
    }
    unset($mapContents);

    $outputDirectory = $assetsRoot . DIRECTORY_SEPARATOR . 'product-thumbnails';
    if (is_link($outputDirectory) || (file_exists($outputDirectory) && !is_dir($outputDirectory))) {
        throw new RuntimeException('Thumbnail storage is unavailable.');
    }
    if (is_dir($outputDirectory) && dirname((string) realpath($outputDirectory)) !== $assetsRoot) {
        throw new RuntimeException('Thumbnail storage is unavailable.');
    }
    $jobs = array();
    $seenIds = array();
    foreach (array_keys($map['images']) as $mappedId) {
        $mappedId = (string) $mappedId;
        if (!preg_match('/\A[1-9][0-9]{0,17}\z/', $mappedId)) {
            throw new RuntimeException('Local demo map contains an invalid listing reference.');
        }
        $productId = (int) $mappedId;
        if ($productId < 1 || (string) $productId !== $mappedId) {
            throw new RuntimeException('Local demo map contains an invalid listing reference.');
        }
        if (isset($seenIds[$productId])) { continue; }
        $seenIds[$productId] = true;
        $url = DemoAssets::url($productId);
        if ($url === null || !preg_match('/\A\/assets\/(luxury|demo)\/([a-zA-Z0-9][a-zA-Z0-9_-]*\.(?:jpg|png|webp))\z/', $url, $parts)) {
            $skipped++;
            continue;
        }
        $sourceDirectory = $assetsRoot . DIRECTORY_SEPARATOR . $parts[1];
        $sourcePath = $sourceDirectory . DIRECTORY_SEPARATOR . $parts[2];
        if (is_link($sourceDirectory) || realpath($sourceDirectory) === false
            || dirname((string) realpath($sourceDirectory)) !== $assetsRoot
            || is_link($sourcePath) || !is_file($sourcePath)
            || dirname((string) realpath($sourcePath)) !== realpath($sourceDirectory)) {
            throw new RuntimeException('A source photograph is unavailable.');
        }
        ProductImageValidator::inspect($sourcePath);
        $hash = hash_file('sha256', $sourcePath);
        if (!is_string($hash) || !preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            throw new RuntimeException('A source photograph is unavailable.');
        }
        $jobs[$hash] = $sourcePath;
    }
    unset($map, $seenIds);

    // Check every preexisting derivative before creating anything. Existing
    // names are never overwritten, even when their contents are invalid.
    foreach ($jobs as $hash => $sourcePath) {
        $target = $outputDirectory . DIRECTORY_SEPARATOR . $hash . '.webp';
        if (is_link($target)) { throw new RuntimeException('A thumbnail path is unsafe.'); }
        if (file_exists($target)) {
            $metadata = ProductImageValidator::inspect($target);
            if ($metadata['mime_type'] !== 'image/webp' || $metadata['width'] !== ProductThumbnail::WIDTH
                || $metadata['height'] !== ProductThumbnail::HEIGHT) {
                throw new RuntimeException('An existing thumbnail has invalid dimensions or format.');
            }
            unset($jobs[$hash]);
            $existing++;
        }
    }

    foreach ($jobs as $hash => $sourcePath) {
        $metadata = ProductImageValidator::inspect($sourcePath);
        $sourceBytes = file_get_contents($sourcePath, false, null, 0, 5000001);
        if (!is_string($sourceBytes) || strlen($sourceBytes) > 5000000 || hash('sha256', $sourceBytes) !== $hash) {
            throw new RuntimeException('A source photograph changed during generation.');
        }
        $thumbnail = ProductThumbnail::render(array('contents' => $sourceBytes, 'mime_type' => $metadata['mime_type']));
        unset($sourceBytes);
        $dimensions = @getimagesizefromstring($thumbnail['contents']);
        if ($thumbnail['mime_type'] !== 'image/webp' || !is_array($dimensions)
            || $dimensions[0] !== ProductThumbnail::WIDTH || $dimensions[1] !== ProductThumbnail::HEIGHT
            || ($dimensions['mime'] ?? '') !== 'image/webp') {
            unset($thumbnail);
            $skipped++;
            continue;
        }
        if (!is_dir($outputDirectory) && !mkdir($outputDirectory, 0755)) {
            throw new RuntimeException('Thumbnail storage is unavailable.');
        }
        if (is_link($outputDirectory) || dirname((string) realpath($outputDirectory)) !== $assetsRoot) {
            throw new RuntimeException('Thumbnail storage is unavailable.');
        }
        $target = $outputDirectory . DIRECTORY_SEPARATOR . $hash . '.webp';
        $handle = @fopen($target, 'xb');
        if ($handle === false) { throw new RuntimeException('A thumbnail could not be created without replacing a file.'); }
        $complete = false;
        try {
            $length = strlen($thumbnail['contents']);
            $offset = 0;
            while ($offset < $length) {
                $written = fwrite($handle, substr($thumbnail['contents'], $offset));
                if (!is_int($written) || $written < 1) { throw new RuntimeException('Thumbnail writing failed.'); }
                $offset += $written;
            }
            if (!fflush($handle)) { throw new RuntimeException('Thumbnail writing failed.'); }
            $complete = true;
        } finally {
            fclose($handle);
            if (!$complete && is_file($target) && !is_link($target) && dirname($target) === $outputDirectory) {
                @unlink($target);
            }
        }
        unset($thumbnail);
        $created++;
    }
    fwrite(STDOUT, 'Created: ' . $created . '; existing: ' . $existing . '; skipped: ' . $skipped . ".\n");
} catch (Throwable $failure) {
    // No private configuration, listing map, paths, or source contents are output.
    fwrite(STDERR, 'Thumbnail generation stopped. Created: ' . $created . '; existing: ' . $existing . '; skipped: ' . $skipped . ".\n");
    exit(1);
}
