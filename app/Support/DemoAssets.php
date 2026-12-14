<?php
declare(strict_types=1);

namespace BidSquare\Support;

/** Public, source-owned illustrations for the explicitly seeded local test catalog only. */
final class DemoAssets
{
    public static function url(int $productId): ?string
    {
        if (!in_array(getenv('APP_ENV') ?: 'local', array('local','test'), true)
            || !preg_match('/\A[A-Za-z0-9_]+_test\z/', getenv('DB_NAME') ?: '')) { return null; }
        $path = dirname(__DIR__,2) . '/storage/local-runtime/demo-catalog.json';
        if (!is_file($path) || is_link($path) || filesize($path) > 65536) { return null; }
        $map = json_decode((string)file_get_contents($path),true);
        if (!is_array($map) || ($map['database'] ?? '') !== getenv('DB_NAME')) { return null; }
        $slug = $map['images'][(string)$productId] ?? null;
        $photoMap = array(
            'watch' => 'hero-watch.jpg',
            'camera' => 'camera.jpg',
            'headphones' => 'headphones.jpg',
            'desk-lamp' => 'desk-lamp.jpg',
            'chair' => 'chair.jpg',
            'sneakers' => 'sneakers.jpg',
            'coffee-set' => 'coffee-set.jpg',
            'kettle' => 'kettle.jpg',
            'notebook' => 'notebook.jpg',
            'water-bottle' => 'water-bottle.jpg',
            'plant-pot' => 'plant-pot.jpg',
            'sunglasses' => 'sunglasses.jpg',
            'yoga-mat' => 'yoga-mat.jpg',
            'laptop-stand' => 'laptop-stand.jpg',
            'keyboard' => 'keyboard.jpg',
            'wall-clock' => 'wall-clock.jpg',
            'record-player' => 'record-player.jpg',
            'vase' => 'vase.jpg',
            'fashion-tote' => 'tote.jpg',
            'fashion-tote-detail' => 'tote.jpg',
            'fashion-backpack' => 'backpack.jpg',
            'fashion-sneakers' => 'sneakers.jpg',
            'fashion-sneakers-red' => 'sneakers.jpg',
            'fashion-sneakers-white' => 'sneakers.jpg',
            'fashion-sunglasses' => 'sunglasses.jpg',
            'fashion-necklace' => 'necklace.jpg',
            'fashion-jewelry-box' => 'jewelry-box.jpg',
            'fine-arts-candlelight-portrait' => 'fine-arts-candlelight-portrait.jpg',
            'fine-arts-poppy-portrait' => 'fine-arts-poppy-portrait.jpg',
            'fine-arts-gilded-profile' => 'fine-arts-gilded-profile.jpg',
            'fine-arts-butterfly-portrait' => 'fine-arts-butterfly-portrait.jpg',
            'fine-arts-hummingbird-study' => 'fine-arts-hummingbird-study.jpg',
            'fine-arts-abstract-eye' => 'fine-arts-abstract-eye.jpg',
            'fine-arts-red-tulip-portrait' => 'fine-arts-red-tulip-portrait.jpg',
            'fine-arts-contemporary-portrait' => 'fine-arts-contemporary-portrait.jpg',
            'fine-arts-lemon-lighthouse' => 'fine-arts-lemon-lighthouse.jpg',
            'fine-arts-crimson-moon' => 'fine-arts-crimson-moon.jpg',
            'fine-arts-layered-masks' => 'fine-arts-layered-masks.jpg',
            'fine-arts-dancer' => 'fine-arts-dancer.jpg',
            'fine-arts-golden-hour' => 'fine-arts-golden-hour.jpg',
            'fine-arts-noir-portrait' => 'fine-arts-noir-portrait.jpg',
            'fine-arts-colorful-portrait' => 'fine-arts-colorful-portrait.jpg',
            'fine-arts-graceful-figure' => 'fine-arts-graceful-figure.jpg',
            'fine-arts-golden-moon' => 'fine-arts-golden-moon.jpg',
            'fine-arts-ballerina-rain' => 'fine-arts-ballerina-rain.jpg',
            'fine-arts-native-american-portrait' => 'fine-arts-native-american-portrait.jpg',
            'fine-arts-gold-abstract' => 'fine-arts-gold-abstract.jpg',
            'antique-floral-hand-mirror' => 'antique-floral-hand-mirror.jpg',
            'antique-engraved-compact' => 'antique-engraved-compact.jpg',
            'antique-brass-telephone' => 'antique-brass-telephone.jpg',
            'antique-ornate-mantel-clock' => 'antique-ornate-mantel-clock.jpg',
            'antique-carved-wall-clock' => 'antique-carved-wall-clock.jpg',
            'antique-bronze-wall-sconce' => 'antique-bronze-wall-sconce.jpg',
            'antique-gilded-ewer' => 'antique-gilded-ewer.jpg',
            'antique-turquoise-vase' => 'antique-turquoise-vase.jpg',
            'antique-brass-pitcher' => 'antique-brass-pitcher.jpg',
            'antique-floral-lockets' => 'antique-floral-lockets.jpg',
            'antique-books-glasses' => 'antique-books-glasses.jpg',
            'antique-porcelain-tea-service' => 'antique-porcelain-tea-service.jpg',
            'antique-silver-hand-mirror' => 'antique-silver-hand-mirror.jpg',
            'antique-rosewood-vase-stand' => 'antique-rosewood-vase-stand.jpg',
            'antique-lacquer-cabinet' => 'antique-lacquer-cabinet.jpg',
            'antique-carved-armchair' => 'antique-carved-armchair.jpg',
            'antique-gilt-oval-mirror' => 'antique-gilt-oval-mirror.jpg',
            'antique-inlaid-table' => 'antique-inlaid-table.jpg',
            'antique-rosewood-bench' => 'antique-rosewood-bench.jpg',
            'antique-horseshoe-chair' => 'antique-horseshoe-chair.jpg',
            'antique-chinoiserie-settee' => 'antique-chinoiserie-settee.jpg',
            'antique-needlepoint-chair' => 'antique-needlepoint-chair.jpg',
            'antique-floral-chair-stool' => 'antique-floral-chair-stool.jpg',
            'antique-victorian-side-table' => 'antique-victorian-side-table.jpg',
            'antique-brass-vase-books' => 'antique-brass-vase-books.jpg',
            'antique-turquoise-lantern' => 'antique-turquoise-lantern.jpg',
            'jewelry-victorian-garnet-earrings' => 'jewelry-victorian-garnet-earrings.jpg',
            'jewelry-blue-crystal-earrings' => 'jewelry-blue-crystal-earrings.jpg',
            'jewelry-blue-statement-set' => 'jewelry-blue-statement-set.jpg',
            'jewelry-onyx-chandelier-earrings' => 'jewelry-onyx-chandelier-earrings.jpg',
            'jewelry-argentium-victorian-earrings' => 'jewelry-argentium-victorian-earrings.jpg',
            'jewelry-gilded-bird-cuff' => 'jewelry-gilded-bird-cuff.jpg',
            'jewelry-heirloom-collection' => 'jewelry-heirloom-collection.jpg',
            'jewelry-art-deco-floral-ring' => 'jewelry-art-deco-floral-ring.jpg',
            'jewelry-victorian-cameo-necklace' => 'jewelry-victorian-cameo-necklace.jpg',
            'jewelry-ruby-pearl-earrings' => 'jewelry-ruby-pearl-earrings.jpg',
            'jewelry-baroque-black-statement-set' => 'jewelry-baroque-black-statement-set.jpg',
            'jewelry-rose-crystal-brooch' => 'jewelry-rose-crystal-brooch.jpg',
            'jewelry-crystal-teardrop-earrings' => 'jewelry-crystal-teardrop-earrings.jpg',
            'jewelry-aquamarine-bow-earrings' => 'jewelry-aquamarine-bow-earrings.jpg',
            'jewelry-pearl-floral-hair-ornament' => 'jewelry-pearl-floral-hair-ornament.jpg',
        );
        if (is_string($slug) && isset($photoMap[$slug])) {
            $photo = dirname(__DIR__,2) . '/public/assets/luxury/' . $photoMap[$slug];
            if (is_file($photo)) {
                return '/assets/luxury/' . $photoMap[$slug];
            }
        }
        $vectorMap = array(
            'bag-crossbody' => 'crossbody-bag.svg',
            'bag-satchel' => 'satchel-bag.svg',
            'bag-duffel' => 'duffel-bag.svg',
            'bag-shopper' => 'shopper-bag.svg',
            'bag-bucket' => 'bucket-bag.svg',
            'bag-clutch' => 'clutch-bag.svg',
        );
        if (is_string($slug) && isset($vectorMap[$slug])) {
            $vector = dirname(__DIR__,2) . '/public/assets/demo/' . $vectorMap[$slug];
            if (is_file($vector)) {
                return '/assets/demo/' . $vectorMap[$slug];
            }
        }
        // Slugs come from the seeded map, so accept any safe slug whose PNG ships in public/assets/demo.
        if (!is_string($slug) || !preg_match('/\A[a-z][a-z-]{1,40}\z/', $slug)) { return null; }
        $file = dirname(__DIR__,2) . '/public/assets/demo/' . $slug . '.png';
        if (!is_file($file)) { return null; }
        return '/assets/demo/' . $slug . '.png';
    }
}
