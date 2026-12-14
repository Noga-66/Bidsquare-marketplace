<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Repositories\AuditLogRepository;
use PDO;

final class DisputeService extends TransactionalService
{
    public function open(int $actorId,int $orderId,array $input): int
    {
        $subject=MarketplaceAccess::text($input,'subject',5,160);
        $body=MarketplaceAccess::text($input,'body',10,5000);
        $kind=$input['kind']??'';
        if(!is_string($kind)||!in_array($kind,array('dispute','return'),true)){throw new CatalogValidationException('Choose a dispute or return request.');}
        return $this->transaction(function(PDO $pdo) use($actorId,$orderId,$subject,$body,$kind): int {
            MarketplaceAccess::user($pdo,$actorId,array('buyer','seller'));
            $order=Store::one($pdo,'SELECT buyer_id,seller_id,status FROM orders WHERE id=? FOR UPDATE',array($orderId));
            if($order===null||!in_array($actorId,array((int)$order['buyer_id'],(int)$order['seller_id']),true)
                ||!in_array($order['status'],array('paid','shipped','completed'),true)
                ||($kind==='return'&&(int)$order['buyer_id']!==$actorId)) {throw new AuthorizationException('This order is not eligible for this case.');}
            if(Store::one($pdo,'SELECT id FROM disputes WHERE order_id=?',array($orderId))!==null){throw new CatalogValidationException('This order already has a case. Continue in the existing case.');}
            Store::statement($pdo,'INSERT INTO disputes (order_id,opened_by,kind,status,subject,created_at,updated_at) VALUES (?,?,?,"open",?,UTC_TIMESTAMP(),UTC_TIMESTAMP())',array($orderId,$actorId,$kind,$subject));
            $id=(int)$pdo->lastInsertId();
            Store::statement($pdo,'INSERT INTO dispute_messages (dispute_id,actor_id,body,created_at) VALUES (?,?,?,UTC_TIMESTAMP())',array($id,$actorId,$body));
            self::history($pdo,$id,$actorId,null,'open','Case opened.');
            $other=(int)$order['buyer_id']===$actorId?(int)$order['seller_id']:(int)$order['buyer_id'];
            MarketplaceAccess::notify($pdo,$other,'dispute_opened',array('dispute_id'=>$id,'order_id'=>$orderId));
            return $id;
        });
    }

    public function listing(int $userId,int $page=1,bool $includeNext=false): array
    {
        $pdo=$this->database->connect(); $user=MarketplaceAccess::user($pdo,$userId,array(),false);
        $admin=in_array('admin',$user['roles'],true);
        $support=in_array('support',$user['roles'],true);
        return Store::all($pdo,'SELECT d.*,o.buyer_id,o.seller_id FROM disputes d INNER JOIN orders o ON o.id=d.order_id '
            .($admin?'':'WHERE (o.buyer_id=? OR o.seller_id=?'.($support?' OR d.assigned_to IS NULL OR d.assigned_to=?':'').') ')
            .'ORDER BY d.id DESC LIMIT '.($includeNext?31:30).' OFFSET '.((max(1,min(100000,$page))-1)*30),$admin?array():($support?array($userId,$userId,$userId):array($userId,$userId)));
    }

    public function detail(int $userId,int $caseId,int $page=1): array
    {
        $pdo=$this->database->connect(); $user=MarketplaceAccess::user($pdo,$userId,array(),false);
        $case=self::caseRow($pdo,$caseId,false); self::access($case,$userId,$user['roles']);
        $offset=(max(1,min(100000,$page))-1)*100;
        $case['messages']=Store::all($pdo,'SELECT id,actor_id,body,created_at FROM dispute_messages WHERE dispute_id=? ORDER BY id LIMIT 101 OFFSET '.$offset,array($caseId));
        $case['has_next_messages']=count($case['messages'])>100;
        $case['messages']=array_slice($case['messages'],0,100);
        $case['history']=Store::all($pdo,'SELECT * FROM dispute_status_history WHERE dispute_id=? ORDER BY id DESC LIMIT 100',array($caseId));
        $case['staff']=(bool)array_intersect(array('support','admin'),$user['roles']);
        $isAdmin=in_array('admin',$user['roles'],true);
        $mayManage=$case['staff']&&in_array($case['status'],array('open','under_review'),true)
            &&!in_array($userId,array((int)$case['buyer_id'],(int)$case['seller_id']),true);
        $case['can_claim']=$mayManage&&(int)$case['assigned_to']!==$userId&&($case['assigned_to']===null||$isAdmin);
        $case['can_transition']=$mayManage&&((int)$case['assigned_to']===$userId||$isAdmin);
        return $case;
    }

    /** Return the conversation page containing the committed reply. */
    public function message(int $actorId,int $caseId,array $input): int
    {
        $body=MarketplaceAccess::text($input,'body',1,5000);
        return $this->transaction(function(PDO $pdo) use($actorId,$caseId,$body): int {
            $user=MarketplaceAccess::user($pdo,$actorId);
            $case=self::caseRow($pdo,$caseId,true); self::access($case,$actorId,$user['roles']);
            self::assertOpen($case);
            Store::statement($pdo,'INSERT INTO dispute_messages (dispute_id,actor_id,body,created_at) VALUES (?,?,?,UTC_TIMESTAMP())',array($caseId,$actorId,$body));
            Store::statement($pdo,'UPDATE disputes SET updated_at=UTC_TIMESTAMP() WHERE id=?',array($caseId));
            (new AuditLogRepository())->insert($pdo,$actorId,'dispute.message_added','dispute',$caseId,array());
            foreach(array_unique(array((int)$case['buyer_id'],(int)$case['seller_id'],(int)$case['assigned_to'])) as $recipient){
                if($recipient>0&&$recipient!==$actorId){MarketplaceAccess::notify($pdo,$recipient,'dispute_message',array('dispute_id'=>$caseId));}
            }
            $count=Store::one($pdo,'SELECT COUNT(*) AS total FROM dispute_messages WHERE dispute_id=? FOR UPDATE',array($caseId));
            return max(1,(int)ceil((int)$count['total']/100));
        });
    }

    public function claim(int $actorId,int $caseId): void
    {
        $this->transaction(function(PDO $pdo) use($actorId,$caseId): void {
            $user=MarketplaceAccess::user($pdo,$actorId,array('support','admin'));
            $case=self::caseRow($pdo,$caseId,true); self::assertOpen($case);
            if(in_array($actorId,array((int)$case['buyer_id'],(int)$case['seller_id']),true)){throw new AuthorizationException('Staff cannot manage their own order case.');}
            if($case['assigned_to']!==null&&(int)$case['assigned_to']!==$actorId&&!in_array('admin',$user['roles'],true)) {throw new AuthorizationException('Another staff member is assigned to this case.');}
            Store::statement($pdo,'UPDATE disputes SET assigned_to=?,updated_at=UTC_TIMESTAMP() WHERE id=?',array($actorId,$caseId));
            (new AuditLogRepository())->insert($pdo,$actorId,'dispute.assigned','dispute',$caseId,array('assigned_to'=>$actorId));
        });
    }

    public function transition(int $actorId,int $caseId,array $input): void
    {
        $note=MarketplaceAccess::text($input,'note',5,2000);
        $next=$input['status']??'';
        if(!is_string($next)){throw new CatalogValidationException('Choose a valid case status.');}
        $this->transaction(function(PDO $pdo) use($actorId,$caseId,$note,$next): void {
            $user=MarketplaceAccess::user($pdo,$actorId,array('support','admin'));
            $case=self::caseRow($pdo,$caseId,true);
            if(in_array($actorId,array((int)$case['buyer_id'],(int)$case['seller_id']),true)){throw new AuthorizationException('Staff cannot decide their own order case.');}
            if((int)$case['assigned_to']!==$actorId&&!in_array('admin',$user['roles'],true)){throw new AuthorizationException('Claim the case before changing its status.');}
            $allowed=array('open'=>array('under_review','rejected'),'under_review'=>array('resolved','rejected'),'resolved'=>array(),'rejected'=>array());
            if(!in_array($next,$allowed[$case['status']],true)){throw new CatalogValidationException('This case status transition is not permitted.');}
            Store::statement($pdo,'UPDATE disputes SET status=?,updated_at=UTC_TIMESTAMP() WHERE id=?',array($next,$caseId));
            self::history($pdo,$caseId,$actorId,$case['status'],$next,$note);
            foreach(array_unique(array((int)$case['buyer_id'],(int)$case['seller_id'])) as $recipient){MarketplaceAccess::notify($pdo,$recipient,'dispute_status',array('dispute_id'=>$caseId,'status'=>$next));}
        });
    }

    private static function caseRow(PDO $pdo,int $id,bool $lock): array
    {
        $case=Store::one($pdo,'SELECT d.*,o.buyer_id,o.seller_id FROM disputes d INNER JOIN orders o ON o.id=d.order_id WHERE d.id=?'.($lock?' FOR UPDATE':''),array($id));
        if($case===null){throw new CatalogValidationException('Case was not found.');} return $case;
    }

    private static function access(array $case,int $userId,array $roles): void
    {
        if(in_array($userId,array((int)$case['buyer_id'],(int)$case['seller_id']),true)||in_array('admin',$roles,true)){return;}
        if(in_array('support',$roles,true)&&($case['assigned_to']===null||(int)$case['assigned_to']===$userId)){return;}
        throw new AuthorizationException('Case access was denied.');
    }

    private static function assertOpen(array $case): void
    {
        if(!in_array($case['status'],array('open','under_review'),true)){throw new CatalogValidationException('This case is closed.');}
    }

    private static function history(PDO $pdo,int $id,int $actor,?string $old,string $new,string $note): void
    {
        Store::statement($pdo,'INSERT INTO dispute_status_history (dispute_id,actor_id,old_status,new_status,note,created_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP())',array($id,$actor,$old,$new,$note));
        (new AuditLogRepository())->insert($pdo,$actor,'dispute.status_changed','dispute',$id,array('old_status'=>$old,'new_status'=>$new,'note'=>$note));
    }
}
