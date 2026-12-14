<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Repositories\AuditLogRepository;
use BidSquare\Support\Money;
use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use PDO;

final class OrderService extends TransactionalService
{
    private $payments;

    public function __construct(Database $database, ?PaymentAvailability $payments = null)
    {
        parent::__construct($database);
        $this->payments = $payments ?? new PaymentAvailability(AppConfig::fromEnvironment());
    }

    public function paymentsAvailable(): bool { return $this->payments->simulationEnabled(); }

    public function regions(): array
    {
        return Store::all($this->database->connect(), 'SELECT id, name, fee FROM delivery_regions WHERE is_active = 1 ORDER BY name');
    }

    public function checkout(int $buyerId, array $input): int
    {
        $this->payments->assertAvailable();
        $lines = $input['quantities'] ?? array();
        if (!is_array($lines) || !$lines || count($lines) > 20) {
            throw new CatalogValidationException('Select between one and twenty fixed-price products.');
        }
        $quantities = array();
        foreach ($lines as $id => $quantity) {
            if (!preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $id) || !is_string($quantity)
                || !preg_match('/\A[1-9][0-9]{0,5}\z/', $quantity)) {
                throw new CatalogValidationException('Select valid products and whole quantities from 1 to 999999.');
            }
            $quantities[(int) $id] = (int) $quantity;
        }
        ksort($quantities, SORT_NUMERIC);
        // Expire affected orders before taking product locks; unrelated orders cannot starve this checkout.
        $this->expireForProducts(array_keys($quantities));
        return $this->transaction(function (PDO $pdo) use ($buyerId, $input, $quantities): int {
            MarketplaceAccess::user($pdo, $buyerId, array('buyer','seller'));
            $started = (string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
            $address = self::address($pdo, $input);
            $products = array(); $sellerId = null; $subtotal = 0;
            foreach ($quantities as $id => $quantity) {
                $product = Store::one($pdo, 'SELECT p.*, u.status AS seller_status FROM products p INNER JOIN users u ON u.id = p.seller_id WHERE p.id = ? FOR UPDATE', array($id));
                if ($product === null || $product['purchase_type'] !== 'fixed' || $product['status'] !== 'approved'
                    || $product['seller_status'] !== 'active' || (int) $product['seller_id'] === $buyerId
                    || (int) $product['stock_on_hand'] - (int) $product['reserved_quantity'] < $quantity) {
                    throw new CatalogValidationException('A selected product is unavailable or has insufficient stock.');
                }
                if ($product['delivery_option'] === 'pickup') {
                    throw new CatalogValidationException('This listing is pickup only and cannot be bought online.');
                }
                try { MarketplaceAccess::user($pdo, (int) $product['seller_id'], array('seller')); }
                catch (AuthorizationException $exception) { throw new CatalogValidationException('A selected seller is unavailable.'); }
                MarketplaceAccess::category($pdo, (int) $product['category_id']);
                if ($sellerId !== null && $sellerId !== (int) $product['seller_id']) {
                    throw new CatalogValidationException('Each checkout must contain products from one seller.');
                }
                $sellerId = (int) $product['seller_id'];
                $line = Money::cents((string) $product['price']) * $quantity;
                $subtotal += $line;
                Money::decimal($subtotal);
                $products[] = array($product, $quantity, $line);
            }
            $deadline = gmdate('Y-m-d H:i:s', strtotime($started . ' UTC') + 900);
            $orderId = self::insertOrder($pdo, $buyerId, (int) $sellerId, null, $subtotal, $address, $deadline);
            foreach ($products as $entry) {
                list($product, $quantity, $line) = $entry;
                self::insertItem($pdo, $orderId, $product, null, $quantity, (string) $product['price'], Money::decimal($line));
                Store::statement($pdo, 'UPDATE products SET reserved_quantity = reserved_quantity + ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', array($quantity, (int) $product['id']));
                Store::statement($pdo, 'INSERT INTO stock_reservations (order_id, product_id, quantity, status, expires_at, updated_at) VALUES (?, ?, ?, "active", ?, UTC_TIMESTAMP())', array($orderId, (int) $product['id'], $quantity, $deadline));
            }
            self::issueAttempt($pdo, $orderId);
            (new AuditLogRepository())->insert($pdo, $buyerId, 'order.reserved', 'order', $orderId, array());
            return $orderId;
        });
    }

    /** Called only inside the auction finalizer's existing auction/product transaction. */
    public static function winningOrder(PDO $pdo, int $auctionId, array $auction, array $product, array $winner): int
    {
        $existing = Store::one($pdo, 'SELECT id FROM orders WHERE auction_id = ?', array($auctionId));
        if ($existing !== null) { return (int) $existing['id']; }
        $deadline = gmdate('Y-m-d H:i:s', strtotime($auction['ends_at'] . ' UTC') + 86400);
        $address = array('fee' => '0.00', 'region_name' => '', 'recipient_name' => '', 'phone' => '', 'address_snapshot' => '', 'confirmed' => 0);
        $id = self::insertOrder($pdo, (int) $winner['bidder_id'], (int) $product['seller_id'], $auctionId,
            Money::cents((string) $winner['amount']), $address, $deadline);
        $product['id'] = (int) $auction['product_id'];
        self::insertItem($pdo, $id, $product, $auctionId, 1, (string) $winner['amount'], (string) $winner['amount']);
        return $id;
    }

    public function confirmAuctionAddress(int $buyerId, int $orderId, array $input): void
    {
        $this->payments->assertAvailable();
        $this->expireOne($orderId);
        $this->transaction(function (PDO $pdo) use ($buyerId, $orderId, $input): void {
            MarketplaceAccess::user($pdo, $buyerId, array('buyer','seller'));
            $order = self::lockedOrder($pdo, $orderId);
            if ((int) $order['buyer_id'] !== $buyerId || $order['purchase_type'] !== 'auction'
                || $order['status'] !== 'pending_payment') { throw new AuthorizationException('Address changes were denied.'); }
            self::assertBeforeDeadline($pdo, $order);
            $address = self::address($pdo, $input);
            self::assertBeforeDeadline($pdo, $order);
            Store::statement($pdo, 'UPDATE orders SET delivery_fee = ?, total = ?, region_name = ?, recipient_name = ?, phone = ?, address_snapshot = ?, address_confirmed = 1, updated_at = UTC_TIMESTAMP() WHERE id = ?',
                array($address['fee'], Money::decimal(Money::cents($order['subtotal']) + Money::cents($address['fee'])), $address['region_name'], $address['recipient_name'], $address['phone'], $address['address_snapshot'], $orderId));
            // An issued key always refers to an immutable quoted amount; invalidate it on address/fee changes.
            Store::statement($pdo, 'UPDATE payment_attempts SET status = "expired", completed_at = UTC_TIMESTAMP() WHERE order_id = ? AND status = "issued"', array($orderId));
            self::issueAttempt($pdo, $orderId);
            (new AuditLogRepository())->insert($pdo, $buyerId, 'order.address_confirmed', 'order', $orderId, array());
        });
    }

    public function newAttempt(int $buyerId, int $orderId): void
    {
        $this->payments->assertAvailable();
        $this->expireOne($orderId);
        $this->transaction(function (PDO $pdo) use ($buyerId, $orderId): void {
            MarketplaceAccess::user($pdo, $buyerId, array('buyer','seller'));
            $order = self::lockedOrder($pdo, $orderId);
            if ((int) $order['buyer_id'] !== $buyerId) { throw new AuthorizationException('Payment access was denied.'); }
            if ($order['status'] !== 'pending_payment' || (int)$order['address_confirmed'] !== 1) {
                throw new CatalogValidationException('This order cannot accept a new payment attempt.');
            }
            self::assertBeforeDeadline($pdo, $order);
            self::issueAttempt($pdo, $orderId);
        });
    }

    public function pay(int $buyerId, int $orderId, string $key, string $outcome): string
    {
        $this->payments->assertAvailable();
        if (!preg_match('/\A[a-f0-9]{64}\z/', $key) || !in_array($outcome, array('success','failure'), true)) {
            throw new CatalogValidationException('Choose a valid simulated payment attempt and outcome.');
        }
        $this->expireOne($orderId);
        return $this->transaction(function (PDO $pdo) use ($buyerId, $orderId, $key, $outcome): string {
            MarketplaceAccess::user($pdo, $buyerId, array('buyer','seller'));
            $order = self::lockedOrder($pdo, $orderId);
            if ((int) $order['buyer_id'] !== $buyerId) { throw new AuthorizationException('Payment access was denied.'); }
            $attempt = Store::one($pdo, 'SELECT id, status, amount FROM payment_attempts WHERE order_id = ? AND idempotency_key = ? FOR UPDATE', array($orderId, $key));
            if ($attempt === null) { throw new CatalogValidationException('Payment key was not issued for this order.'); }
            if ($attempt['status'] !== 'issued') { return $attempt['status']; }
            if ($order['status'] !== 'pending_payment' || (int) $order['address_confirmed'] !== 1
                || Money::cents($attempt['amount']) !== Money::cents($order['total'])) {
                throw new CatalogValidationException('This order is not payable.');
            }
            self::assertBeforeDeadline($pdo, $order);
            $seller = Store::one($pdo, 'SELECT status FROM users WHERE id = ? FOR UPDATE', array((int) $order['seller_id']));
            if ($seller === null || $seller['status'] !== 'active') { throw new CatalogValidationException('Seller is unavailable. Contact support.'); }
            try { MarketplaceAccess::user($pdo, (int) $order['seller_id'], array('seller')); }
            catch (AuthorizationException $exception) { throw new CatalogValidationException('Seller is unavailable. Contact support.'); }
            // Lock waits must not allow even a failed auction attempt after the original deadline.
            self::assertBeforeDeadline($pdo, $order);
            $success = $outcome === 'success';
            if ($order['purchase_type'] === 'fixed') {
                self::settleReservations($pdo, $orderId, $success, $order);
            } elseif ($success) {
                $auction = Store::one($pdo, 'SELECT status FROM auctions WHERE id = ? FOR UPDATE', array((int)$order['auction_id']));
                if ($auction === null || $auction['status'] !== 'awaiting_payment') { throw new CatalogValidationException('Auction payment is unavailable.'); }
                Store::one($pdo, 'SELECT p.id FROM products p INNER JOIN auctions a ON a.product_id = p.id WHERE a.id = ? FOR UPDATE', array((int)$order['auction_id']));
                self::assertBeforeDeadline($pdo, $order);
                Store::statement($pdo, 'UPDATE auctions SET status = "sold", updated_at = UTC_TIMESTAMP() WHERE id = ? AND status = "awaiting_payment"', array((int) $order['auction_id']));
                Store::statement($pdo, 'UPDATE products p INNER JOIN auctions a ON a.product_id = p.id SET p.status = "sold", p.updated_at = UTC_TIMESTAMP() WHERE a.id = ?', array((int) $order['auction_id']));
            }
            $status = $success ? 'paid' : ($order['purchase_type'] === 'fixed' ? 'payment_failed' : 'pending_payment');
            Store::statement($pdo, 'UPDATE orders SET status = ?, paid_at = IF(? = 1, UTC_TIMESTAMP(), paid_at), updated_at = UTC_TIMESTAMP() WHERE id = ?', array($status, $success ? 1 : 0, $orderId));
            $result = $success ? 'succeeded' : 'failed';
            Store::statement($pdo, 'UPDATE payment_attempts SET status = ?, completed_at = UTC_TIMESTAMP() WHERE id = ?', array($result, (int) $attempt['id']));
            if ($status !== 'pending_payment') {
                Store::statement($pdo, 'UPDATE payment_attempts SET status = "expired", completed_at = UTC_TIMESTAMP() WHERE order_id = ? AND status = "issued"', array($orderId));
            }
            MarketplaceAccess::notify($pdo, $buyerId, 'payment_' . $result, array('order_id' => $orderId));
            if ($success) { MarketplaceAccess::notify($pdo, (int) $order['seller_id'], 'order_paid', array('order_id' => $orderId)); }
            (new AuditLogRepository())->insert($pdo, $buyerId, 'payment.' . $result, 'order', $orderId, array('attempt_id' => (int) $attempt['id'], 'simulation' => true));
            return $result;
        });
    }

    /** Only the maintenance worker processes unrelated accounts. */
    public function expireDue(int $limit = 50, ?int $participantId = null): int
    {
        $rows = Store::all($this->database->connect(),
            'SELECT id FROM orders WHERE status = "pending_payment" AND payment_deadline_at <= UTC_TIMESTAMP() '
            . ($participantId === null ? '' : 'AND (buyer_id = ? OR seller_id = ?) ')
            . 'ORDER BY payment_deadline_at, id LIMIT ' . max(1, min(200, $limit)),
            $participantId === null ? [] : [$participantId, $participantId]);
        $count = 0;
        foreach ($rows as $row) { if ($this->expireOne((int) $row['id'])) { $count++; } }
        return $count;
    }

    /** Bounded lazy stock cleanup. Never call while holding a checkout/product transaction. */
    public function expireForProducts(array $productIds): int
    {
        if (!$productIds || count($productIds) > 20) {
            throw new CatalogValidationException('Select between one and twenty fixed-price products.');
        }
        foreach ($productIds as $productId) {
            if (!is_int($productId) || $productId < 1 || $productId > 999999999999999999) {
                throw new CatalogValidationException('Select valid products.');
            }
        }
        $productIds = array_values(array_unique($productIds));
        sort($productIds, SORT_NUMERIC);
        $pdo = $this->database->connect();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Product expiry must run before the checkout transaction.');
        }
        $count = 0;
        foreach (self::expiredProductOrders($pdo, $productIds, 20) as $row) {
            // expireOne locks order, then its reservations, then every product in ID order.
            if ($this->expireOne((int) $row['id'])) { $count++; }
        }
        if (self::expiredProductOrders($pdo, $productIds, 1)) {
            throw new CatalogValidationException('Stock availability is being refreshed. Please reload checkout and try again.');
        }
        return $count;
    }

    private static function expiredProductOrders(PDO $pdo, array $productIds, int $limit): array
    {
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        return Store::all($pdo, 'SELECT o.id FROM orders o WHERE o.status = "pending_payment" '
            . 'AND o.payment_deadline_at <= UTC_TIMESTAMP() AND EXISTS ('
            . 'SELECT 1 FROM stock_reservations r WHERE r.order_id = o.id AND r.status = "active" '
            . 'AND r.product_id IN (' . $placeholders . ')) '
            . 'ORDER BY o.payment_deadline_at, o.id LIMIT ' . $limit, $productIds);
    }

    public function expireOne(int $orderId): bool
    {
        return $this->transaction(function (PDO $pdo) use ($orderId): bool {
            $order = Store::one($pdo, 'SELECT * FROM orders WHERE id = ? FOR UPDATE', array($orderId));
            if ($order === null || $order['status'] !== 'pending_payment'
                || $order['payment_deadline_at'] > (string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn()) { return false; }
            if ($order['purchase_type'] === 'fixed') { self::settleReservations($pdo, $orderId, false); }
            else {
                Store::statement($pdo, 'UPDATE auctions SET status = "ended", updated_at = UTC_TIMESTAMP() WHERE id = ? AND status = "awaiting_payment"', array((int) $order['auction_id']));
                Store::statement($pdo, 'UPDATE products p INNER JOIN auctions a ON a.product_id = p.id SET p.status = "archived", p.updated_at = UTC_TIMESTAMP() WHERE a.id = ? AND p.status <> "sold"', array((int) $order['auction_id']));
            }
            Store::statement($pdo, 'UPDATE orders SET status = "expired", updated_at = UTC_TIMESTAMP() WHERE id = ?', array($orderId));
            Store::statement($pdo, 'UPDATE payment_attempts SET status = "expired", completed_at = UTC_TIMESTAMP() WHERE order_id = ? AND status = "issued"', array($orderId));
            MarketplaceAccess::notify($pdo, (int) $order['buyer_id'], 'order_expired', array('order_id' => $orderId));
            (new AuditLogRepository())->insert($pdo, null, 'order.expired', 'order', $orderId, array());
            return true;
        });
    }

    public function detail(int $userId, int $orderId): array
    {
        $pdo = $this->database->connect();
        $user = MarketplaceAccess::user($pdo, $userId, array(), false);
        $order = Store::one($pdo, 'SELECT * FROM orders WHERE id = ?', array($orderId));
        $roles = $user['roles'];
        if (in_array('support',$roles,true) && !in_array('admin',$roles,true)
            && Store::one($pdo,'SELECT id FROM disputes WHERE order_id = ? AND (assigned_to IS NULL OR assigned_to = ?)',array($orderId,$userId)) === null) {
            $roles = array_diff($roles,array('support'));
        }
        self::assertVisible($order, $userId, $roles);
        $this->expireOne($orderId);
        $order = Store::one($pdo, 'SELECT * FROM orders WHERE id = ?', array($orderId));
        $order['items'] = Store::all($pdo, 'SELECT * FROM order_items WHERE order_id = ? ORDER BY id', array($orderId));
        $order['shipment'] = Store::one($pdo, 'SELECT * FROM shipments WHERE order_id = ?', array($orderId));
        $order['attempts'] = Store::all($pdo, 'SELECT * FROM payment_attempts WHERE order_id = ? ORDER BY id DESC LIMIT 30', array($orderId));
        $order['can_pay'] = $userId === (int) $order['buyer_id'] && (bool) array_intersect(array('buyer','seller'), $user['roles']);
        $order['review'] = Store::one($pdo, 'SELECT id, rating, body, status FROM reviews WHERE order_id = ?', array($orderId));
        $order['can_review'] = $order['can_pay'] && $order['status'] === 'completed' && $order['review'] === null;
        $order['case'] = Store::one($pdo, 'SELECT id FROM disputes WHERE order_id = ?', array($orderId));
        return $order;
    }

    public function listing(int $userId, int $page = 1, bool $includeNext = false): array
    {
        $pdo = $this->database->connect();
        $user = MarketplaceAccess::user($pdo, $userId, array(), false);
        $this->expireDue(20, $userId);
        $staff = in_array('admin',$user['roles'],true);
        $support = in_array('support',$user['roles'],true);
        $offset = (max(1, min(100000, $page)) - 1) * 30;
        $orders = Store::all($pdo, 'SELECT id, buyer_id, seller_id, purchase_type, status, total, payment_deadline_at, created_at, '
            . 'EXISTS(SELECT 1 FROM reviews r WHERE r.order_id = orders.id) AS review_recorded FROM orders '
            . ($staff ? '' : 'WHERE (buyer_id = ? OR seller_id = ?' . ($support ? ' OR EXISTS (SELECT 1 FROM disputes d WHERE d.order_id = orders.id AND (d.assigned_to IS NULL OR d.assigned_to = ?))' : '') . ') ') . 'ORDER BY id DESC LIMIT ' . ($includeNext ? 31 : 30) . ' OFFSET ' . $offset,
            $staff ? array() : ($support ? array($userId,$userId,$userId) : array($userId,$userId)));
        foreach ($orders as &$order) {
            $order['can_review'] = (int) $order['buyer_id'] === $userId
                && (bool) array_intersect(array('buyer','seller'), $user['roles'])
                && $order['status'] === 'completed' && !(int) $order['review_recorded'];
        }
        unset($order);
        return $orders;
    }

    public function ship(int $sellerId, int $orderId, array $input): void
    {
        $carrier = MarketplaceAccess::text($input, 'carrier', 2, 100);
        $tracking = MarketplaceAccess::text($input, 'tracking_number', 2, 160);
        $this->transaction(function (PDO $pdo) use ($sellerId, $orderId, $carrier, $tracking): void {
            MarketplaceAccess::user($pdo, $sellerId, array('seller'));
            $order = self::lockedOrder($pdo, $orderId);
            if ((int) $order['seller_id'] !== $sellerId || !in_array($order['status'], array('paid','shipped'), true)) {
                throw new AuthorizationException('Shipment changes were denied.');
            }
            Store::statement($pdo, 'INSERT INTO shipments (order_id, carrier, tracking_number, shipped_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE carrier = VALUES(carrier), tracking_number = VALUES(tracking_number), updated_at = UTC_TIMESTAMP()', array($orderId, $carrier, $tracking));
            Store::statement($pdo, 'UPDATE orders SET status = "shipped", updated_at = UTC_TIMESTAMP() WHERE id = ?', array($orderId));
            MarketplaceAccess::notify($pdo, (int) $order['buyer_id'], 'order_shipped', array('order_id' => $orderId));
            (new AuditLogRepository())->insert($pdo, $sellerId, 'order.shipped', 'order', $orderId, array());
        });
    }

    public function complete(int $buyerId, int $orderId): void
    {
        $this->transaction(function (PDO $pdo) use ($buyerId, $orderId): void {
            MarketplaceAccess::user($pdo, $buyerId, array('buyer','seller'));
            $order = self::lockedOrder($pdo, $orderId);
            if ((int) $order['buyer_id'] !== $buyerId || $order['status'] !== 'shipped') { throw new AuthorizationException('Delivery confirmation was denied.'); }
            Store::statement($pdo, 'UPDATE orders SET status = "completed", completed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?', array($orderId));
            Store::statement($pdo, 'UPDATE shipments SET delivered_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE order_id = ?', array($orderId));
            MarketplaceAccess::notify($pdo, (int) $order['seller_id'], 'order_completed', array('order_id' => $orderId));
            (new AuditLogRepository())->insert($pdo, $buyerId, 'order.completed', 'order', $orderId, array());
        });
    }

    private static function assertVisible(?array $order, int $userId, array $roles): void
    {
        if ($order === null || ((int) $order['buyer_id'] !== $userId && (int) $order['seller_id'] !== $userId
            && !array_intersect(array('admin','support'), $roles))) { throw new AuthorizationException('Order access was denied.'); }
    }

    private static function lockedOrder(PDO $pdo, int $id): array
    {
        $order = Store::one($pdo, 'SELECT * FROM orders WHERE id = ? FOR UPDATE', array($id));
        if ($order === null) { throw new CatalogValidationException('Order was not found.'); }
        return $order;
    }

    private static function assertBeforeDeadline(PDO $pdo, array $order): void
    {
        if ($order['payment_deadline_at'] <= (string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn()) {
            throw new CatalogValidationException('The original payment deadline has passed.');
        }
    }

    private static function address(PDO $pdo, array $input): array
    {
        $regionId = isset($input['region_id']) && is_string($input['region_id']) && ctype_digit($input['region_id']) ? (int) $input['region_id'] : 0;
        $region = Store::one($pdo, 'SELECT name, fee FROM delivery_regions WHERE id = ? AND is_active = 1 LOCK IN SHARE MODE', array($regionId));
        if ($region === null) { throw new CatalogValidationException('Choose an active Egyptian delivery region. Checkout is unavailable until approved fees are configured.'); }
        $phone = MarketplaceAccess::text($input, 'phone', 8, 30);
        if (!preg_match('/\A[+0-9() -]{8,30}\z/', $phone) || preg_match_all('/[0-9]/', $phone) < 8) {
            throw new CatalogValidationException('Enter a valid delivery phone number with at least eight digits.');
        }
        return array('fee' => $region['fee'], 'region_name' => $region['name'],
            'recipient_name' => MarketplaceAccess::text($input, 'recipient_name', 2, 100), 'phone' => $phone,
            'address_snapshot' => MarketplaceAccess::text($input, 'address', 10, 1000), 'confirmed' => 1);
    }

    private static function insertOrder(PDO $pdo, int $buyer, int $seller, ?int $auction, int $subtotal, array $address, string $deadline): int
    {
        Store::statement($pdo, 'INSERT INTO orders (buyer_id,seller_id,auction_id,purchase_type,status,subtotal,delivery_fee,total,region_name,recipient_name,phone,address_snapshot,address_confirmed,payment_deadline_at,created_at,updated_at) VALUES (?,?,?,?,"pending_payment",?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())',
            array($buyer,$seller,$auction,$auction === null ? 'fixed' : 'auction',Money::decimal($subtotal),$address['fee'],Money::decimal($subtotal + Money::cents($address['fee'])),$address['region_name'],$address['recipient_name'],$address['phone'],$address['address_snapshot'],$address['confirmed'],$deadline));
        return (int) $pdo->lastInsertId();
    }

    private static function insertItem(PDO $pdo, int $order, array $product, ?int $auction, int $quantity, string $price, string $total): void
    {
        Store::statement($pdo, 'INSERT INTO order_items (order_id,product_id,auction_id,purchase_type,title_snapshot,quantity,unit_price,line_total) VALUES (?,?,?,?,?,?,?,?)',
            array($order,(int) $product['id'],$auction,$auction === null ? 'fixed' : 'auction',$product['title'],$quantity,$price,$total));
    }

    private static function issueAttempt(PDO $pdo, int $orderId): string
    {
        $issued = Store::one($pdo, 'SELECT idempotency_key FROM payment_attempts WHERE order_id = ? AND status = "issued" ORDER BY id DESC LIMIT 1', array($orderId));
        if ($issued !== null) { return $issued['idempotency_key']; }
        $key = bin2hex(random_bytes(32));
        Store::statement($pdo, 'INSERT INTO payment_attempts (order_id,idempotency_key,amount,status,created_at) SELECT id,?,total,"issued",UTC_TIMESTAMP() FROM orders WHERE id = ?', array($key,$orderId));
        return $key;
    }

    private static function settleReservations(PDO $pdo, int $orderId, bool $consume, ?array $order = null): void
    {
        $reservations = Store::all($pdo, 'SELECT * FROM stock_reservations WHERE order_id = ? AND status = "active" ORDER BY product_id FOR UPDATE', array($orderId));
        if ($consume && !$reservations) { throw new \RuntimeException('Missing active reservation.'); }
        foreach ($reservations as $reservation) {
            Store::one($pdo, 'SELECT id FROM products WHERE id = ? FOR UPDATE', array((int)$reservation['product_id']));
        }
        if ($order !== null) { self::assertBeforeDeadline($pdo, $order); }
        foreach ($reservations as $reservation) {
            $product = Store::one($pdo, 'SELECT stock_on_hand,reserved_quantity FROM products WHERE id = ? FOR UPDATE', array((int) $reservation['product_id']));
            $quantity = (int) $reservation['quantity'];
            if ($product === null || (int) $product['reserved_quantity'] < $quantity || (int) $product['stock_on_hand'] < $quantity) {
                throw new \RuntimeException('Reservation consistency violation.');
            }
            Store::statement($pdo, 'UPDATE products SET reserved_quantity = reserved_quantity - ?, stock_on_hand = stock_on_hand - ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', array($quantity,$consume ? $quantity : 0,(int) $reservation['product_id']));
            Store::statement($pdo, 'UPDATE stock_reservations SET status = ?,updated_at = UTC_TIMESTAMP() WHERE id = ?', array($consume ? 'consumed' : 'released',(int) $reservation['id']));
        }
    }
}
