<?php
declare(strict_types=1);

use BidSquare\Views\View;
use BidSquare\Support\CategoryImage;

// Included after web-regressions.php. Real templates, no database access.
function homeCarouselData(array $categories): array
{
    return array('title'=>'BidSquare | Marketplace & Auctions', 'listingTotal'=>0,
        'categories'=>$categories, 'authUser'=>null, 'csrfToken'=>null,
        'featured'=>array(), 'fixedItems'=>array(), 'auctionItems'=>array(), 'recentReviews'=>array());
}

runTest('Homepage uses only public roots in the carousel, category circles and navigation', function (): void {
    $categories=array(
        array('id'=>1,'parent_id'=>null,'name'=>'Demo Fashion','slug'=>'demo-fashion'),
        array('id'=>2,'parent_id'=>1,'name'=>'Bags','slug'=>'bags'),
        array('id'=>3,'parent_id'=>null,'name'=>'Fine Arts','slug'=>'fine-arts'),
        array('id'=>4,'parent_id'=>null,'name'=>'Electronics','slug'=>'electronics'),
        array('id'=>5,'parent_id'=>null,'name'=>'Home & living','slug'=>'home-living'),
        array('id'=>6,'parent_id'=>null,'name'=>'Decorative Arts','slug'=>'decorative-arts'),
        array('id'=>7,'parent_id'=>null,'name'=>'Antique','slug'=>'antique'),
        array('id'=>8,'parent_id'=>null,'name'=>'Accessories <detail>','slug'=>'accessories'),
        array('id'=>9,'parent_id'=>null,'name'=>'Watches','slug'=>'watches'),
    );
    $html=webRegressionRender('home',homeCarouselData($categories));
    preg_match_all('~<article\b[^>]*\bdata-hero-slide\b[^>]*>(.*?)</article>~s',$html,$slides);
    $categories = array_values(array_filter($categories, static fn(array $row): bool => $row['parent_id'] === null));
    check(count($slides[0]) === count($categories), 'Only root categories belong in the carousel.');
    check(substr_count($html, 'class="category-showcase-card"') === count($categories)
        && substr_count($html, 'class="category-menu-item"') === count($categories)
        && !str_contains($html, '/category?slug=bags'), 'A branch leaked into top-level navigation.');
    check(substr_count($html,'data-carousel-to=')===count($categories),'Carousel dots do not cover all categories.');
    foreach($categories as $index=>$category){
        check(strpos($slides[1][$index],'href="/category?slug='.rawurlencode($category['slug']).'"')!==false,
            'A slide uses a hardcoded or unrelated collection destination.');
        check(strpos($slides[0][$index],'aria-label="'.($index+1).' of '.count($categories).': ')!==false,'A slide has an incorrect position or count.');
        check((strpos($slides[0][$index],' hidden>')!==false)===($index>0),'Initial slide visibility is inconsistent.');
        check(strpos($slides[1][$index],View::escape(View::categoryName($category['name'])))!==false,'The stored category name is not escaped.');
    }
    check(strpos($html,'href="/category/jewelry-watches"')===false,'An unavailable hardcoded collection remains.');
    foreach($categories as $category){
        $image=\BidSquare\Support\CategoryImage::heroUrl($category['name']);
        check(is_file(dirname(__DIR__).'/public'.$image),'A category hero uses an absent local image.');
    }
},$passed,$failed);

runTest('Seven main collections have local photographs and branches only on their parent pages', function (): void {
    $categories = require __DIR__ . '/fixtures/collections.php';
    $home = webRegressionRender('home', homeCarouselData($categories));
    check(substr_count($home, 'data-hero-slide ') === 7 && substr_count($home, 'class="category-showcase-card"') === 7
        && substr_count($home, 'class="category-menu-item"') === 7, 'Homepage must show seven main collections.');
    $assets = [
        3=>'accessories-category', 2=>'laptop-stand', 5=>'womens-suits-burgundy', 4=>'vase',
        12=>'decorative-arts-category', 16=>'antique-category', 15=>'fine-arts-category',
        7=>'tote', 8=>'formal-leather-shoes', 9=>'electronics-oppo-find-n5', 10=>'electronics-ultrawide-workstation',
        11=>'electronics-tablet-keyboard', 13=>'womens-suits-cream', 14=>'mens-suits-navy',
    ];
    foreach ($categories as $row) {
        $url = '/assets/luxury/' . $assets[$row['id']] . '.jpg';
        check(CategoryImage::url($row['name'], $row['slug']) === $url && CategoryImage::url($row['name']) === $url,
            'Wrong photo for ' . $row['name']);
        $banner = CategoryImage::heroUrl($row['name'], $row['slug']);
        foreach ([$url, $banner] as $path) {
            check(getimagesize(dirname(__DIR__) . '/public' . $path)[2] === IMAGETYPE_JPEG, 'Unreadable collection photograph.');
        }
        if ($row['parent_id'] !== null) {
            check(!str_contains($home, '/category?slug=' . $row['slug'] . '"'), 'Branch linked directly from home.');
        } else {
            check(str_contains($home, 'src="' . $banner . '"') && str_contains($home, 'src="' . $url . '"'), 'Missing homepage photo.');
        }
        $data = webRegressionCatalogData(null, ['category_id'=>(string) $row['id']]);
        $data['category'] = $row;
        $data['baseUrl'] = '/category';
        $data['baseQuery'] = ['slug'=>$row['slug']];
        $data['categories'] = $categories;
        $data['children'] = array_filter($categories, static fn(array $c): bool => $c['parent_id'] === $row['id']);
        $html = webRegressionRender('catalog/index', $data);
        check(substr_count($html, 'class="collection-branch"') === ([2=>3, 5=>4][$row['id']] ?? 0), 'Unexpected branch count.');
        foreach ($data['children'] as $child) {
            check(str_contains($html, 'class="collection-branch" href="/category?slug=' . $child['slug'] . '"')
                && str_contains($html, 'src="/assets/luxury/' . $assets[$child['id']] . '.jpg"'), 'Branch link or photo missing.');
        }
        if ($row['id'] === 10) {
            check(!str_contains($html, 'Jewelry and watches collection') && str_contains($html, 'href="/category?slug=demo-electronics">Electronics'),
                'Computer listings need the Electronics breadcrumb and no jewelry banner.');
        }
    }
}, $passed, $failed);

runTest('Homepage carousel omits rotation controls for zero or one category',function():void{
    foreach(array(array(),array(array('id'=>2,'parent_id'=>null,'name'=>'Bags','slug'=>'bags'))) as $categories){
        $html=webRegressionRender('home',homeCarouselData($categories));
        check(strpos($html,'data-carousel-next')===false&&strpos($html,'data-carousel-toggle')===false,
            'A static hero includes dead rotation controls.');
        if(!$categories){
            check(strpos($html,'Discover the marketplace')!==false,'No-category homepage lost its browse fallback.');
            check(strpos($html,'/category?slug=')===false,'No-category homepage links to an absent category.');
        }
    }
},$passed,$failed);
