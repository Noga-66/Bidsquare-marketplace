<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Repositories\AuditLogRepository;
use BidSquare\Support\Money;
use PDO;

final class DashboardService extends TransactionalService
{
    public function overview(int $userId): array
    {
        $pdo=$this->database->connect(); $user=MarketplaceAccess::user($pdo,$userId,array(),false);
        $result=array('roles'=>$user['roles']);
        if(array_intersect(array('buyer','seller'),$user['roles'])) {
            $result['purchases']=Store::all($pdo,'SELECT status,COUNT(*) AS quantity FROM orders WHERE buyer_id=? GROUP BY status',array($userId));
            $result['bids']=Store::all($pdo,'SELECT a.id,p.title,a.status,a.current_price,a.ends_at,MAX(b.amount) AS your_bid FROM bids b INNER JOIN auctions a ON a.id=b.auction_id INNER JOIN products p ON p.id=a.product_id WHERE b.bidder_id=? GROUP BY a.id ORDER BY a.id DESC LIMIT 30',array($userId));
        }
        if(in_array('seller',$user['roles'],true)){
            $result['sales']=Store::all($pdo,'SELECT status,COUNT(*) AS quantity,SUM(total) AS total FROM orders WHERE seller_id=? GROUP BY status',array($userId));
            $result['listings']=Store::all($pdo,'SELECT status,COUNT(*) AS quantity FROM products WHERE seller_id=? GROUP BY status',array($userId));
        }
        if(array_intersect(array('support','admin'),$user['roles'])) {
            $admin=in_array('admin',$user['roles'],true);
            $result['cases']=Store::all($pdo,
                'SELECT d.status,COUNT(*) AS quantity FROM disputes d INNER JOIN orders o ON o.id=d.order_id '
                .($admin?'':'WHERE (o.buyer_id=? OR o.seller_id=? OR d.assigned_to IS NULL OR d.assigned_to=?) ')
                .'GROUP BY d.status', $admin?array():array($userId,$userId,$userId));
        }
        if(in_array('admin',$user['roles'],true)) {
            $result['platform']=Store::one($pdo,'SELECT (SELECT COUNT(*) FROM users) AS accounts,(SELECT COUNT(*) FROM products WHERE status="pending_review") AS pending_listings,(SELECT COUNT(*) FROM orders WHERE status IN ("paid","shipped","completed")) AS paid_orders,(SELECT COALESCE(SUM(total),0) FROM orders WHERE status IN ("paid","shipped","completed")) AS paid_total');
            $result['monthly']=Store::all($pdo,'SELECT DATE_FORMAT(paid_at,"%Y-%m") AS month,COUNT(*) AS orders,SUM(total) AS total FROM orders WHERE paid_at IS NOT NULL GROUP BY DATE_FORMAT(paid_at,"%Y-%m") ORDER BY month DESC LIMIT 12');
        }
        return $result;
    }

    public function adminRecords(int $actorId,string $section,int $page=1,bool $includeNext=false,string $search=''): array
    {
        $pdo=$this->database->connect(); MarketplaceAccess::user($pdo,$actorId,array('admin'),false);
        $where = '';
        $params = [];
        if ($search !== '' && in_array($section, ['users','products'], true)) {
            $search = MarketplaceAccess::text(['search'=>$search], 'search', 1, 100);
            $term = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            $where = $section === 'users'
                ? " WHERE (u.email LIKE ? ESCAPE '!' OR CAST(u.id AS CHAR) = ?) "
                : " WHERE (p.title LIKE ? ESCAPE '!' OR u.email LIKE ? ESCAPE '!' OR CAST(p.id AS CHAR) = ?) ";
            $params = $section === 'users' ? [$term, $search] : [$term, $term, $search];
        }
        $queries=array(
            'users'=>'SELECT u.id,u.email,u.status,GROUP_CONCAT(r.name ORDER BY r.name) AS roles FROM users u LEFT JOIN user_roles ur ON ur.user_id=u.id LEFT JOIN roles r ON r.id=ur.role_id '.$where.' GROUP BY u.id ORDER BY u.id DESC',
            'products'=>'SELECT p.id,p.title,p.seller_id,u.email AS seller_email,c.name AS category_name,p.purchase_type,p.status,p.price,p.stock_on_hand,p.reserved_quantity,p.updated_at,'
                .'EXISTS(SELECT 1 FROM auctions a WHERE a.product_id=p.id AND (a.status<>"scheduled" OR a.starts_at<=UTC_TIMESTAMP() OR EXISTS(SELECT 1 FROM bids b WHERE b.auction_id=a.id))) AS auction_locked '
                .'FROM products p INNER JOIN users u ON u.id=p.seller_id INNER JOIN categories c ON c.id=p.category_id '.$where.' ORDER BY p.updated_at DESC,p.id DESC',
            'regions'=>'SELECT id,name,fee,is_active,updated_at FROM delivery_regions ORDER BY id',
            'reviews'=>'SELECT id,order_id,seller_id,rating,body,status,created_at FROM reviews ORDER BY id DESC',
            'audit'=>'SELECT id,actor_user_id,action,entity_type,entity_id,metadata_json,created_at FROM audit_logs ORDER BY id DESC',
            'auctions'=>'SELECT a.id,a.product_id,p.title,a.current_price,a.status,a.ends_at,a.winner_user_id FROM auctions a INNER JOIN products p ON p.id=a.product_id ORDER BY a.id DESC',
            'payments'=>'SELECT id,order_id,amount,status,created_at,completed_at FROM payment_attempts ORDER BY id DESC',
        );
        if(!isset($queries[$section])){throw new CatalogValidationException('Unknown administration section.');}
        return Store::all($pdo,$queries[$section].' LIMIT '.($includeNext?51:50).' OFFSET '.((max(1,min(100000,$page))-1)*50), $params);
    }

    public function region(int $actorId,array $input): void
    {
        $name=MarketplaceAccess::text($input,'name',2,120);
        $fee=Money::decimal(Money::cents(MarketplaceAccess::text($input,'fee',1,13)));
        $activeText=$input['is_active']??'0';
        if(!is_string($activeText)||!in_array($activeText,array('0','1'),true)){
            throw new CatalogValidationException('Choose an active or inactive delivery status.','is_active');
        }
        $active=(int)$activeText;
        $regionText=$input['region_id']??'';
        if(!is_string($regionText)||($regionText!==''&&!preg_match('/\A[1-9][0-9]{0,17}\z/',$regionText))){
            throw new CatalogValidationException('Enter a valid region ID or leave it blank to create a region.','region_id');
        }
        $region=$regionText===''?0:(int)$regionText;
        if(($input['approved_schedule']??'')!=='1'){throw new CatalogValidationException('Confirm that this Egyptian region and EGP fee belong to the approved delivery schedule.');}
        $this->transaction(function(PDO $pdo) use($actorId,$name,$fee,$active,$region): void {
            MarketplaceAccess::user($pdo,$actorId,array('admin'));
            $duplicate=Store::one($pdo,'SELECT id FROM delivery_regions WHERE name=? AND id<>?',array($name,$region));
            if($duplicate!==null){throw new CatalogValidationException('A delivery region already uses that name.');}
            if($region){
                if(Store::one($pdo,'SELECT id FROM delivery_regions WHERE id=? FOR UPDATE',array($region))===null){throw new CatalogValidationException('Region was not found.');}
                Store::statement($pdo,'UPDATE delivery_regions SET name=?,fee=?,is_active=?,updated_at=UTC_TIMESTAMP() WHERE id=?',array($name,$fee,$active,$region));
            }else{
                Store::statement($pdo,'INSERT INTO delivery_regions (name,fee,is_active,updated_at) VALUES (?,?,?,UTC_TIMESTAMP())',array($name,$fee,$active));
                $region=(int)$pdo->lastInsertId();
            }
            (new AuditLogRepository())->insert($pdo,$actorId,'delivery.region_updated','delivery_region',$region,array('fee'=>$fee,'active'=>$active));
        });
    }

    public function moderateReview(int $actorId,int $reviewId,string $status): void
    {
        if(!in_array($status,array('visible','hidden'),true)){throw new CatalogValidationException('Choose a valid review status.');}
        $this->transaction(function(PDO $pdo) use($actorId,$reviewId,$status): void {
            MarketplaceAccess::user($pdo,$actorId,array('admin'));
            if(Store::one($pdo,'SELECT id FROM reviews WHERE id=? FOR UPDATE',array($reviewId))===null){throw new CatalogValidationException('Review was not found.');}
            Store::statement($pdo,'UPDATE reviews SET status=? WHERE id=?',array($status,$reviewId));
            (new AuditLogRepository())->insert($pdo,$actorId,'review.moderated','review',$reviewId,array('status'=>$status));
        });
    }

    public function accountStatus(int $actorId,int $targetId,string $status): void
    {
        if(!in_array($status,array('active','suspended','deactivated'),true)||$targetId===$actorId){throw new CatalogValidationException('Choose another account and a valid account status.');}
        $this->transaction(function(PDO $pdo) use($actorId,$targetId,$status): void {
            // Same administrator membership lock used by RoleAssignmentService.
            Store::one($pdo,'SELECT id FROM roles WHERE name="admin" FOR UPDATE');
            MarketplaceAccess::user($pdo,$actorId,array('admin'));
            $target=Store::one($pdo,'SELECT status FROM users WHERE id=? FOR UPDATE',array($targetId));
            if($target===null){throw new CatalogValidationException('Account was not found.');}
            if($target['status']===$status){return;}
            $admin=Store::one($pdo,'SELECT ur.user_id FROM user_roles ur INNER JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND r.name="admin"',array($targetId));
            if($admin!==null&&$status!=='active'){
                $count=Store::one($pdo,'SELECT COUNT(*) AS n FROM user_roles ur INNER JOIN roles r ON r.id=ur.role_id INNER JOIN users u ON u.id=ur.user_id WHERE r.name="admin" AND u.status="active"');
                if((int)$count['n']<=1){throw new CatalogValidationException('The final active administrator cannot be suspended.');}
            }
            Store::statement($pdo,'UPDATE users SET status=?,auth_version=auth_version+1,updated_at=UTC_TIMESTAMP() WHERE id=?',array($status,$targetId));
            if($status!=='active'){
                $auctions=Store::all($pdo,'SELECT a.id FROM auctions a INNER JOIN products p ON p.id=a.product_id WHERE p.seller_id=? AND a.status IN ("scheduled","active") ORDER BY a.id FOR UPDATE',array($targetId));
                foreach($auctions as $auction){
                    Store::statement($pdo,'UPDATE auctions SET status="cancelled",finalized_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=?',array((int)$auction['id']));
                    $bidders=Store::all($pdo,'SELECT DISTINCT bidder_id FROM bids WHERE auction_id=? LOCK IN SHARE MODE',array((int)$auction['id']));
                    foreach($bidders as $bidder){MarketplaceAccess::notify($pdo,(int)$bidder['bidder_id'],'auction_cancelled',array('auction_id'=>(int)$auction['id']));}
                }
                Store::statement($pdo,'UPDATE products SET status="suspended",updated_at=UTC_TIMESTAMP() WHERE seller_id=? AND status IN ("approved","pending_review")',array($targetId));
            }
            (new AuditLogRepository())->insert($pdo,$actorId,'account.status_changed','user',$targetId,array('old_status'=>$target['status'],'new_status'=>$status));
        });
    }
}
