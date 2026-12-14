<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Repositories\AuditLogRepository;
use PDO;

final class CommunityService extends TransactionalService
{
    public function profile(int $userId): array
    {
        $pdo = $this->database->connect();
        MarketplaceAccess::user($pdo, $userId, array(), false);
        return Store::one($pdo, 'SELECT * FROM user_profiles WHERE user_id = ?', array($userId))
            ?? array('display_name'=>'','phone'=>'','address'=>'','region_id'=>null);
    }

    public function saveProfile(int $userId, array $input): void
    {
        $name = MarketplaceAccess::text($input,'display_name',2,100);
        $phone = MarketplaceAccess::text($input,'phone',8,30);
        if (!preg_match('/\A[+0-9() -]{8,30}\z/', $phone) || preg_match_all('/[0-9]/', $phone) < 8) {
            throw new CatalogValidationException('Enter a valid phone number with at least eight digits.');
        }
        $address = MarketplaceAccess::text($input,'address',10,1000);
        $regionText = $input['region_id'] ?? '';
        if (!is_string($regionText) || ($regionText !== '' && !preg_match('/\A[1-9][0-9]{0,17}\z/', $regionText))) {
            throw new CatalogValidationException('Choose a valid delivery region or leave it unset.', 'region_id');
        }
        $region = $regionText === '' ? 0 : (int) $regionText;
        $this->transaction(function(PDO $pdo) use ($userId,$name,$phone,$address,$region): void {
            MarketplaceAccess::user($pdo,$userId);
            if ($region && Store::one($pdo,'SELECT id FROM delivery_regions WHERE id = ? AND is_active = 1',array($region)) === null) {
                throw new CatalogValidationException('Choose an active Egyptian delivery region.');
            }
            Store::statement($pdo,'INSERT INTO user_profiles (user_id,display_name,phone,address,region_id,updated_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE display_name=VALUES(display_name),phone=VALUES(phone),address=VALUES(address),region_id=VALUES(region_id),updated_at=UTC_TIMESTAMP()',array($userId,$name,$phone,$address,$region ?: null));
        });
    }

    public function watch(int $userId, int $productId, bool $remove): void
    {
        $this->transaction(function(PDO $pdo) use ($userId,$productId,$remove): void {
            MarketplaceAccess::user($pdo,$userId,array('buyer','seller'));
            if ($remove) { Store::statement($pdo,'DELETE FROM watchlist WHERE user_id = ? AND product_id = ?',array($userId,$productId)); return; }
            $product = Store::one($pdo,'SELECT p.category_id FROM products p INNER JOIN users u ON u.id=p.seller_id LEFT JOIN auctions a ON a.product_id=p.id WHERE p.id=? AND p.status="approved" AND u.status="active" AND EXISTS(SELECT 1 FROM user_roles ur INNER JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=p.seller_id AND r.name="seller") AND (p.purchase_type="fixed" OR a.status IN ("scheduled","active"))',array($productId));
            if ($product === null) { throw new CatalogValidationException('Listing is unavailable.'); }
            MarketplaceAccess::category($pdo,(int)$product['category_id']);
            if (Store::one($pdo,'SELECT product_id FROM watchlist WHERE user_id=? AND product_id=?',array($userId,$productId)) === null) {
                $count = Store::one($pdo,'SELECT COUNT(*) AS n FROM watchlist WHERE user_id=?',array($userId));
                if ((int)$count['n'] >= 500) { throw new CatalogValidationException('Remove an item before adding more than 500 watches.'); }
                Store::statement($pdo,'INSERT INTO watchlist (user_id,product_id,created_at) VALUES (?,?,UTC_TIMESTAMP())',array($userId,$productId));
            }
        });
    }

    public function library(int $userId): array
    {
        $pdo = $this->database->connect();
        MarketplaceAccess::user($pdo,$userId,array('buyer','seller'),false);
        $products = Store::all($pdo,
            'SELECT p.id,p.seller_id,p.title,p.status,p.category_id,p.purchase_type,p.price,p.condition_label,a.status AS auction_status,a.current_price AS auction_current_price,c.name AS category_name,u.status AS seller_status,'
            . 'a.id AS auction_id,a.starts_at AS auction_starts_at,a.ends_at AS auction_ends_at,'
            . 'EXISTS(SELECT 1 FROM user_roles ur INNER JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=p.seller_id AND r.name="seller") AS seller_eligible,'
            . '(a.status IN ("scheduled","active") AND a.starts_at<=UTC_TIMESTAMP() AND a.ends_at>UTC_TIMESTAMP() AND p.delivery_option<>"pickup") AS auction_accepts_bids,'
            . '(SELECT COUNT(*) FROM bids bc WHERE bc.auction_id=a.id) AS bid_count,'
            . '(SELECT pi.id FROM product_images pi WHERE pi.product_id=p.id ORDER BY pi.position,pi.id LIMIT 1) AS image_id '
            . 'FROM watchlist w INNER JOIN products p ON p.id=w.product_id '
            . 'INNER JOIN users u ON u.id=p.seller_id '
            . 'INNER JOIN categories c ON c.id=p.category_id '
            . 'LEFT JOIN auctions a ON a.product_id=p.id '
            . 'WHERE w.user_id=? ORDER BY CASE WHEN p.purchase_type = "auction" THEN 1 ELSE 0 END ASC, '
            . 'w.created_at DESC, p.id DESC LIMIT 500',
            array($userId));
        foreach ($products as &$product) {
            $product['available'] = $product['status']==='approved' && $product['seller_status']==='active' && (int)$product['seller_eligible']===1
                && ($product['purchase_type']==='fixed' || in_array($product['auction_status'],array('scheduled','active'),true));
            if ($product['available']) { try { MarketplaceAccess::category($pdo,(int)$product['category_id']); } catch (CatalogValidationException $e) { $product['available']=false; } }
            $product['demo_image_url'] = $product['available'] ? \BidSquare\Support\DemoAssets::url((int) $product['id']) : null;
        }
        unset($product);
        return array('products'=>$products,'searches'=>Store::all($pdo,'SELECT id,name,filters_json FROM saved_searches WHERE user_id=? ORDER BY id DESC LIMIT 50',array($userId)));
    }

    public function saveSearch(int $userId, array $input): void
    {
        $name = MarketplaceAccess::text($input,'name',2,100);
        $filters = array();
        foreach (array('q','category_id','type','condition','seller_id','min_price','max_price','sort','ending_within','attr_style','attr_period','attr_material','attr_designer') as $key) {
            if (!array_key_exists($key, $input)) { continue; }
            $value = $input[$key];
            if (!is_string($value) || !preg_match('//u', $value)) {
                throw new CatalogValidationException('Enter valid text for the saved search filter.', $key);
            }
            if ($key === 'q') {
                // Match the catalog's 100-character keyword limit without cutting UTF-8 bytes.
                preg_match('/\A.{0,100}/us', trim($value), $match);
                $value = $match[0];
            } elseif (strlen($value) > 400) {
                // Four bytes per character accommodates every supported Unicode filter.
                throw new CatalogValidationException('The saved search filter is too long.', $key);
            }
            $filters[$key] = $value;
        }
        // Reuse authoritative catalog validation, without trusting an arbitrary saved URL.
        (new ProductListingService($this->database))->search($filters);
        $this->transaction(function(PDO $pdo) use ($userId,$name,$filters): void {
            MarketplaceAccess::user($pdo,$userId,array('buyer','seller'));
            $count=Store::one($pdo,'SELECT COUNT(*) AS n FROM saved_searches WHERE user_id=?',array($userId));
            $existing=Store::one($pdo,'SELECT id FROM saved_searches WHERE user_id=? AND name=?',array($userId,$name));
            if ((int)$count['n']>=50 && $existing===null) { throw new CatalogValidationException('You can save up to fifty searches.'); }
            Store::statement($pdo,'INSERT INTO saved_searches (user_id,name,filters_json,created_at) VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE filters_json=VALUES(filters_json)',array($userId,$name,json_encode($filters,JSON_THROW_ON_ERROR)));
        });
    }

    public function deleteSearch(int $userId,int $searchId): void
    {
        $this->transaction(function(PDO $pdo) use ($userId,$searchId): void {
            MarketplaceAccess::user($pdo,$userId,array('buyer','seller'));
            $deleted = Store::statement($pdo,'DELETE FROM saved_searches WHERE id=? AND user_id=?',array($searchId,$userId));
            if ($deleted->rowCount() !== 1) { throw new CatalogValidationException('This saved search is unavailable.'); }
        });
    }

    public function notifications(int $userId, bool $unreadOnly=false): array
    {
        $pdo=$this->database->connect(); MarketplaceAccess::user($pdo,$userId,array(),false);
        return Store::all($pdo,'SELECT id,type,payload,read_at,created_at FROM notifications WHERE user_id=? '.($unreadOnly?'AND read_at IS NULL ':'').'ORDER BY id DESC LIMIT 100',array($userId));
    }

    public function markRead(int $userId,int $notificationId): void
    {
        $this->transaction(function(PDO $pdo) use($userId,$notificationId): void {
            MarketplaceAccess::user($pdo,$userId);
            Store::statement($pdo,'UPDATE notifications SET read_at=COALESCE(read_at,UTC_TIMESTAMP()) WHERE id=? AND user_id=?',array($notificationId,$userId));
        });
    }

    public function review(int $buyerId,int $orderId,array $input): void
    {
        $body=MarketplaceAccess::text($input,'body',5,2000);
        $rating=$input['rating']??'';
        if(!is_string($rating)||!preg_match('/\A[1-5]\z/',$rating)){throw new CatalogValidationException('Choose a rating from one to five.');}
        $this->transaction(function(PDO $pdo) use($buyerId,$orderId,$body,$rating): void {
            MarketplaceAccess::user($pdo,$buyerId,array('buyer','seller'));
            $order=Store::one($pdo,'SELECT buyer_id,seller_id,status FROM orders WHERE id=? FOR UPDATE',array($orderId));
            if($order===null||(int)$order['buyer_id']!==$buyerId||$order['status']!=='completed'){throw new AuthorizationException('Only your completed purchases are eligible for a review.');}
            if(Store::one($pdo,'SELECT id FROM reviews WHERE order_id=?',array($orderId))!==null){throw new CatalogValidationException('This order already has a review.');}
            Store::statement($pdo,'INSERT INTO reviews (order_id,buyer_id,seller_id,rating,body,status,created_at) VALUES (?,?,?,?,?,"visible",UTC_TIMESTAMP())',array($orderId,$buyerId,(int)$order['seller_id'],(int)$rating,$body));
            $id=(int)$pdo->lastInsertId();
            (new AuditLogRepository())->insert($pdo,$buyerId,'review.created','review',$id,array('order_id'=>$orderId));
            MarketplaceAccess::notify($pdo,(int)$order['seller_id'],'review_received',array('order_id'=>$orderId));
        });
    }

    /** Public purchase reviews, without buyer identities or private order details. */
    public function recentPublicReviews(int $limit = 3): array
    {
        return Store::all($this->database->connect(),
            'SELECT r.rating,r.body,r.created_at,r.seller_id, '
            . 'COALESCE(NULLIF(TRIM(p.display_name),""),CONCAT("Seller #",u.id)) AS seller_name '
            . 'FROM reviews r INNER JOIN users u ON u.id=r.seller_id '
            . 'LEFT JOIN user_profiles p ON p.user_id=u.id '
            . 'INNER JOIN orders o ON o.id=r.order_id AND o.buyer_id=r.buyer_id AND o.seller_id=r.seller_id '
            . 'WHERE r.status="visible" AND o.status="completed" AND u.status="active" '
            . 'AND EXISTS(SELECT 1 FROM user_roles ur INNER JOIN roles sr ON sr.id=ur.role_id '
            . 'WHERE ur.user_id=u.id AND sr.name="seller") '
            . 'ORDER BY r.id DESC LIMIT ?',
            array(max(1, min(6, $limit))));
    }

    public function sellerProfile(int $sellerId,int $page=1): ?array
    {
        $pdo=$this->database->connect();
        $seller=Store::one($pdo,'SELECT u.id,COALESCE(p.display_name,CONCAT("Seller #",u.id)) AS display_name FROM users u LEFT JOIN user_profiles p ON p.user_id=u.id WHERE u.id=? AND u.status="active" AND EXISTS(SELECT 1 FROM user_roles ur INNER JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.name="seller")',array($sellerId));
        if($seller===null){return null;}
        $seller['summary']=Store::one($pdo,'SELECT COUNT(*) AS review_count,AVG(rating) AS average_rating FROM reviews WHERE seller_id=? AND status="visible"',array($sellerId));
        $seller['review_page_count']=max(1,(int)ceil((int)$seller['summary']['review_count']/30));
        $seller['review_page']=min(max(1,min(100000,$page)),$seller['review_page_count']);
        $seller['reviews']=Store::all($pdo,'SELECT rating,body,created_at FROM reviews WHERE seller_id=? AND status="visible" ORDER BY id DESC LIMIT 30 OFFSET '.(($seller['review_page']-1)*30),array($sellerId));
        $seller['listings']=(new ProductListingService($this->database))->search(array('seller_id'=>(string)$sellerId));
        return $seller;
    }
}
