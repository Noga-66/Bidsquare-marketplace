<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Database\Database;
use BidSquare\Config\AppConfig;
use BidSquare\Repositories\AuditLogRepository;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

final class AuctionService
{
    private $database;
    private $payments;

    public function __construct(Database $database, ?PaymentAvailability $payments = null)
    {
        $this->database = $database;
        $this->payments = $payments ?? new PaymentAvailability(AppConfig::fromEnvironment());
    }

    public function createAuction(int $sellerId, int $productId, array $input): int
    {
        $startsAt = self::parseUtcDate(isset($input['starts_at']) && is_string($input['starts_at']) ? $input['starts_at'] : '');
        $endsAt = self::parseUtcDate(isset($input['ends_at']) && is_string($input['ends_at']) ? $input['ends_at'] : '');
        $startingPrice = isset($input['starting_price']) && is_string($input['starting_price'])
            ? self::normalizeAmount($input['starting_price']) : null;
        $increment = isset($input['minimum_increment']) && is_string($input['minimum_increment'])
            ? self::normalizeAmount($input['minimum_increment']) : null;
        list($estimateLow, $estimateHigh) = self::estimateRange($input);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($startsAt === null || $endsAt === null || $startsAt <= $now || $endsAt <= $startsAt) {
            throw new CatalogValidationException('Use valid UTC dates and times; the auction must start in the future and end later.');
        }
        if ($startingPrice === null || $increment === null || self::amountCents($increment) < 1) {
            throw new CatalogValidationException('Enter a valid EGP starting price and positive minimum increment.');
        }

        return self::retryTransaction(function () use ($sellerId, $productId, $startsAt, $endsAt, $startingPrice, $increment, $estimateLow, $estimateHigh): int {
            $pdo = $this->database->connect();
            $pdo->beginTransaction();
            try {
                ProductListingService::assertSeller($pdo, $sellerId);
                $product = $pdo->prepare(
                    'SELECT purchase_type, status, stock_on_hand, reserved_quantity, delivery_option FROM products '
                    . 'WHERE id = :product AND seller_id = :seller FOR UPDATE'
                );
                $product->execute(array(':product' => $productId, ':seller' => $sellerId));
                $row = $product->fetch();
                if (!is_array($row) || $row['purchase_type'] !== 'auction' || (int) $row['stock_on_hand'] !== 1
                    || (int) $row['reserved_quantity'] !== 0 || !in_array($row['status'], array('draft', 'rejected'), true)) {
                    throw new CatalogValidationException('Auction terms can be added to an unsubmitted auction listing only.');
                }
                if ($row['delivery_option'] === 'pickup') {
                    throw new CatalogValidationException('Online auctions require delivery. Pickup-only auction checkout is unavailable.');
                }
                $exists = $pdo->prepare('SELECT 1 FROM auctions WHERE product_id = :product LIMIT 1');
                $exists->execute(array(':product' => $productId));
                if ($exists->fetchColumn() !== false) { throw new CatalogValidationException('Auction terms already exist for this listing.'); }
                self::assertFutureStart($pdo, $startsAt);

                $insert = $pdo->prepare(
                    'INSERT INTO auctions (product_id, starts_at, ends_at, starting_price, current_price, minimum_increment, '
                    . 'estimate_low, estimate_high, status, winner_user_id, finalized_at, created_at, updated_at) '
                    . 'VALUES (:product, :starts, :ends, :starting, :current, :increment, :estimate_low, :estimate_high, "scheduled", NULL, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
                );
                $insert->execute(array(
                    ':product' => $productId,
                    ':starts' => $startsAt->format('Y-m-d H:i:s'),
                    ':ends' => $endsAt->format('Y-m-d H:i:s'),
                    ':starting' => $startingPrice,
                    ':current' => $startingPrice,
                    ':increment' => $increment,
                    ':estimate_low' => $estimateLow,
                    ':estimate_high' => $estimateHigh,
                ));
                $auctionId = (int) $pdo->lastInsertId();
                (new AuditLogRepository())->insert($pdo, $sellerId, 'auction.created', 'auction', $auctionId, array('product_id' => $productId));
                $pdo->commit();
                return $auctionId;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $exception;
            }
        });
    }

    public function updateScheduledAuction(int $sellerId, int $productId, array $input): void
    {
        $startsAt = self::parseUtcDate(isset($input['starts_at']) && is_string($input['starts_at']) ? $input['starts_at'] : '');
        $endsAt = self::parseUtcDate(isset($input['ends_at']) && is_string($input['ends_at']) ? $input['ends_at'] : '');
        $startingPrice = isset($input['starting_price']) && is_string($input['starting_price'])
            ? self::normalizeAmount($input['starting_price']) : null;
        $increment = isset($input['minimum_increment']) && is_string($input['minimum_increment'])
            ? self::normalizeAmount($input['minimum_increment']) : null;
        list($estimateLow, $estimateHigh) = self::estimateRange($input);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($startsAt === null || $endsAt === null || $startsAt <= $now || $endsAt <= $startsAt
            || $startingPrice === null || $increment === null || self::amountCents($increment) < 1) {
            throw new CatalogValidationException('Use valid future UTC dates and valid EGP auction amounts.');
        }
        self::retryTransaction(function () use ($sellerId, $productId, $startsAt, $endsAt, $startingPrice, $increment, $estimateLow, $estimateHigh): void {
            $pdo = $this->database->connect();
            $pdo->beginTransaction();
            try {
                ProductListingService::assertSeller($pdo, $sellerId);
                $product = $pdo->prepare('SELECT purchase_type, status, delivery_option FROM products WHERE id = :product AND seller_id = :seller FOR UPDATE');
                $product->execute(array(':product' => $productId, ':seller' => $sellerId));
                $productRow = $product->fetch();
                if (!is_array($productRow) || $productRow['purchase_type'] !== 'auction'
                    || !in_array($productRow['status'], array('draft', 'rejected'), true)) {
                    throw new CatalogValidationException('Auction terms cannot be changed for this listing.');
                }
                if ($productRow['delivery_option'] === 'pickup') {
                    throw new CatalogValidationException('Online auctions require delivery. Pickup-only auction checkout is unavailable.');
                }
                ProductListingService::assertAuctionEditable($pdo, $productId);
                $auction = $pdo->prepare('SELECT id, status FROM auctions WHERE product_id = :product FOR UPDATE');
                $auction->execute(array(':product' => $productId));
                $auctionRow = $auction->fetch();
                if (!is_array($auctionRow) || $auctionRow['status'] !== 'scheduled') {
                    throw new CatalogValidationException('Only an unstarted scheduled auction can be changed.');
                }
                $bids = $pdo->prepare('SELECT COUNT(*) FROM bids WHERE auction_id = :auction');
                $bids->execute(array(':auction' => (int) $auctionRow['id']));
                if ((int) $bids->fetchColumn() !== 0) { throw new CatalogValidationException('An auction with bids cannot be rescheduled.'); }
                self::assertFutureStart($pdo, $startsAt);
                $update = $pdo->prepare(
                    'UPDATE auctions SET starts_at = :starts, ends_at = :ends, starting_price = :starting, '
                    . 'current_price = :current, minimum_increment = :increment, estimate_low = :estimate_low, '
                    . 'estimate_high = :estimate_high, updated_at = UTC_TIMESTAMP() WHERE id = :id'
                );
                $update->execute(array(
                    ':starts' => $startsAt->format('Y-m-d H:i:s'), ':ends' => $endsAt->format('Y-m-d H:i:s'),
                    ':starting' => $startingPrice, ':current' => $startingPrice, ':increment' => $increment,
                    ':estimate_low' => $estimateLow, ':estimate_high' => $estimateHigh, ':id' => (int) $auctionRow['id'],
                ));
                (new AuditLogRepository())->insert($pdo, $sellerId, 'auction.rescheduled', 'auction', (int) $auctionRow['id'], array('product_id' => $productId));
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $exception;
            }
        });
    }

    public function sellerAuctionForProduct(int $sellerId, int $productId): ?array
    {
        $pdo = $this->database->connect();
        ProductListingService::assertSeller($pdo, $sellerId);
        $statement = $pdo->prepare(
            'SELECT a.id, a.product_id, a.starts_at, a.ends_at, a.starting_price, a.current_price, '
            . 'a.minimum_increment, a.estimate_low, a.estimate_high, a.status, a.winner_user_id FROM auctions a '
            . 'INNER JOIN products p ON p.id = a.product_id WHERE a.product_id = :product AND p.seller_id = :seller LIMIT 1'
        );
        $statement->execute(array(':product' => $productId, ':seller' => $sellerId));
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    public function publicAuction(int $auctionId): ?array
    {
        if ($auctionId < 1) { return null; }
        $this->finalizeIfDue($auctionId);
        $statement = $this->database->connect()->prepare(
            'SELECT a.id, a.product_id, a.starts_at, a.ends_at, a.starting_price, a.current_price, '
            . 'a.minimum_increment, a.estimate_low, a.estimate_high, a.status, a.winner_user_id, p.seller_id, p.category_id, p.title, p.description, '
            . 'p.condition_label, p.delivery_option, c.name AS category_name, '
            . '(a.status IN ("scheduled", "active") AND a.starts_at <= UTC_TIMESTAMP() AND a.ends_at > UTC_TIMESTAMP() '
            . 'AND p.delivery_option <> "pickup") AS accepts_bids '
            . 'FROM auctions a INNER JOIN products p ON p.id = a.product_id '
            . 'INNER JOIN users u ON u.id = p.seller_id INNER JOIN categories c ON c.id = p.category_id '
            . 'WHERE a.id = :id AND p.status = "approved" AND p.purchase_type = "auction" '
            . 'AND u.status = "active" AND EXISTS (SELECT 1 FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id '
            . 'WHERE ur.user_id = u.id AND r.name = "seller") AND c.is_active = 1 LIMIT 1'
        );
        $statement->execute(array(':id' => $auctionId));
        $row = $statement->fetch();
        if (is_array($row)) {
            try { MarketplaceAccess::category($this->database->connect(), (int)$row['category_id']); }
            catch (CatalogValidationException $exception) { return null; }
            $row['accepts_bids'] = !empty($row['accepts_bids']) && $this->payments->simulationEnabled();
        }
        return is_array($row) ? $row : null;
    }

    public function participantAuction(int $viewerId, int $auctionId): ?array
    {
        $pdo = $this->database->connect();
        MarketplaceAccess::user($pdo, $viewerId, array('buyer','seller','admin'), false);
        return \BidSquare\Repositories\MarketplaceRepository::one($pdo,
            'SELECT a.*,p.seller_id,p.title,p.description,p.condition_label,p.delivery_option,c.name AS category_name, 0 AS accepts_bids FROM auctions a '
            . 'INNER JOIN products p ON p.id=a.product_id INNER JOIN categories c ON c.id=p.category_id '
            . 'WHERE a.id=? AND (p.seller_id=? OR EXISTS (SELECT 1 FROM bids b WHERE b.auction_id=a.id AND b.bidder_id=?) '
            . 'OR EXISTS(SELECT 1 FROM user_roles ur INNER JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND r.name="admin"))',
            array($auctionId,$viewerId,$viewerId,$viewerId));
    }

    public function bidHistory(int $auctionId, ?int $viewerId = null, int $page = 1): array
    {
        if ($this->publicAuction($auctionId) === null
            && ($viewerId === null || $this->participantAuction($viewerId,$auctionId) === null)) { return array(); }
        $statement = $this->database->connect()->prepare(
            'SELECT b.id, b.bidder_id, b.amount, b.created_at FROM bids b '
            . 'INNER JOIN auctions a ON a.id = b.auction_id INNER JOIN products p ON p.id = a.product_id '
            . 'WHERE b.auction_id = :auction ORDER BY b.id ASC LIMIT 100 OFFSET ' . ((max(1,min(100000,$page))-1)*100)
        );
        $statement->execute(array(':auction' => $auctionId));
        return $statement->fetchAll();
    }

    /** Total and newest accepted bids, independent of the selected history page. */
    public function bidActivity(int $auctionId, ?int $viewerId = null): array
    {
        if ($this->publicAuction($auctionId) === null
            && ($viewerId === null || $this->participantAuction($viewerId, $auctionId) === null)) {
            return array('bid_count' => 0, 'recent_bids' => array());
        }
        $pdo = $this->database->connect();
        $count = $pdo->prepare('SELECT COUNT(*) FROM bids WHERE auction_id = :auction');
        $count->execute(array(':auction' => $auctionId));
        $recent = $pdo->prepare('SELECT amount, created_at FROM bids WHERE auction_id = :auction ORDER BY id DESC LIMIT 10');
        $recent->execute(array(':auction' => $auctionId));
        return array('bid_count' => (int) $count->fetchColumn(), 'recent_bids' => $recent->fetchAll());
    }

    public function placeBid(int $bidderId, int $auctionId, string $amount): void
    {
        $this->payments->assertAvailable();
        self::retryTransaction(function () use ($bidderId, $auctionId, $amount): void {
            $this->placeBidOnce($bidderId, $auctionId, $amount);
        });
    }

    private function placeBidOnce(int $bidderId, int $auctionId, string $amount): void
    {
        $amount = self::normalizeAmount($amount);
        if ($amount === null || self::amountCents($amount) < 1) {
            throw new CatalogValidationException('Enter a valid positive EGP bid.');
        }
        $this->finalizeIfDue($auctionId);
        $pdo = $this->database->connect();
        $pdo->beginTransaction();
        try {
            MarketplaceAccess::user($pdo, $bidderId, array('buyer','seller'));

            $auction = $pdo->prepare(
                'SELECT a.id, a.product_id, a.starts_at, a.ends_at, a.current_price, a.minimum_increment, a.status, '
                . 'a.winner_user_id, p.seller_id, p.category_id, p.delivery_option, p.status AS product_status, u.status AS seller_status, c.is_active '
                . 'FROM auctions a INNER JOIN products p ON p.id = a.product_id '
                . 'INNER JOIN users u ON u.id = p.seller_id INNER JOIN categories c ON c.id = p.category_id '
                . 'WHERE a.id = :id FOR UPDATE'
            );
            $auction->execute(array(':id' => $auctionId));
            $row = $auction->fetch();
            if (!is_array($row) || $row['product_status'] !== 'approved' || $row['seller_status'] !== 'active'
                || (int) $row['is_active'] !== 1 || $row['status'] === 'cancelled') {
                throw new CatalogValidationException('This auction is not available for bidding.');
            }
            if ((int) $row['seller_id'] === $bidderId) { throw new AuthorizationException('Sellers cannot bid on their own auctions.'); }
            if ($row['delivery_option'] === 'pickup') {
                throw new CatalogValidationException('Bidding is unavailable for pickup-only auctions because online pickup checkout is not supported.');
            }
            try { MarketplaceAccess::user($pdo, (int) $row['seller_id'], array('seller')); }
            catch (AuthorizationException $exception) { throw new CatalogValidationException('This auction is not available for bidding.'); }
            MarketplaceAccess::category($pdo, (int)$row['category_id']);

            $time = $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
            $now = new DateTimeImmutable((string) $time, new DateTimeZone('UTC'));
            $startsAt = new DateTimeImmutable((string) $row['starts_at'], new DateTimeZone('UTC'));
            $endsAt = new DateTimeImmutable((string) $row['ends_at'], new DateTimeZone('UTC'));
            if ($now < $startsAt || $now >= $endsAt || !in_array($row['status'], array('scheduled', 'active'), true)) {
                throw new CatalogValidationException('This auction is not currently accepting bids.');
            }
            if ($row['status'] === 'scheduled') {
                $activate = $pdo->prepare('UPDATE auctions SET status = "active", updated_at = UTC_TIMESTAMP() WHERE id = :id AND status = "scheduled"');
                $activate->execute(array(':id' => $auctionId));
            }
            $minimum = self::formatCents(self::amountCents((string) $row['current_price']) + self::amountCents((string) $row['minimum_increment']));
            if (self::amountCents($minimum) > \BidSquare\Support\Money::MAX_CENTS) { throw new CatalogValidationException('This auction has reached the maximum supported EGP amount.'); }
            if (self::amountCents($amount) < self::amountCents($minimum)) {
                throw new CatalogValidationException('Your bid must be at least EGP ' . $minimum . '.');
            }

            $insert = $pdo->prepare('INSERT INTO bids (auction_id, bidder_id, amount, created_at) VALUES (:auction, :bidder, :amount, UTC_TIMESTAMP())');
            $insert->execute(array(':auction' => $auctionId, ':bidder' => $bidderId, ':amount' => $amount));
            $bidId = (int) $pdo->lastInsertId();
            $update = $pdo->prepare('UPDATE auctions SET current_price = :amount, winner_user_id = :bidder, status = "active", updated_at = UTC_TIMESTAMP() WHERE id = :id');
            $update->execute(array(':amount' => $amount, ':bidder' => $bidderId, ':id' => $auctionId));
            if ($row['winner_user_id'] !== null && (int) $row['winner_user_id'] !== $bidderId) {
                self::notify($pdo, (int) $row['winner_user_id'], 'auction_outbid', array('auction_id' => $auctionId, 'bid_id' => $bidId));
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $exception;
        }
    }

    public function finalizeIfDue(int $auctionId): bool
    {
        if ($auctionId < 1) { return false; }
        $due = $this->database->connect()->prepare(
            'SELECT 1 FROM auctions WHERE id = :id AND status IN ("scheduled", "active") AND ends_at <= UTC_TIMESTAMP() LIMIT 1'
        );
        $due->execute(array(':id' => $auctionId));
        if ($due->fetchColumn() === false) { return false; }
        return $this->finalizeOne($auctionId);
    }

    /** The dashboard refreshes auctions involving its seller or bidders. The worker covers all. */
    public function finalizeDue(int $limit = 50, ?int $participantId = null): int
    {
        $limit = max(1, min(200, $limit));
        $statement = $this->database->connect()->prepare(
            'SELECT a.id FROM auctions a WHERE a.status IN ("scheduled", "active") AND a.ends_at <= UTC_TIMESTAMP() '
            . ($participantId === null ? '' :
                'AND (EXISTS (SELECT 1 FROM products p WHERE p.id=a.product_id AND p.seller_id=?) '
                . 'OR EXISTS (SELECT 1 FROM bids b WHERE b.auction_id=a.id AND b.bidder_id=?)) ')
            . 'ORDER BY a.ends_at, a.id LIMIT ' . $limit
        );
        $statement->execute($participantId === null ? [] : [$participantId, $participantId]);
        $count = 0;
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if ($this->finalizeOne((int) $id)) { $count++; }
        }
        return $count;
    }

    private function finalizeOne(int $auctionId): bool
    {
        return self::retryTransaction(function () use ($auctionId): bool {
            return $this->finalizeOneOnce($auctionId);
        });
    }

    private function finalizeOneOnce(int $auctionId): bool
    {
        $pdo = $this->database->connect();
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT product_id, status, ends_at FROM auctions WHERE id = :id FOR UPDATE');
            $lock->execute(array(':id' => $auctionId));
            $auction = $lock->fetch();
            if (!is_array($auction) || !in_array($auction['status'], array('scheduled', 'active'), true)
                || new DateTimeImmutable((string) $auction['ends_at'], new DateTimeZone('UTC')) > new DateTimeImmutable((string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn(), new DateTimeZone('UTC'))) {
                $pdo->commit();
                return false;
            }
            $product = $pdo->prepare('SELECT p.id, p.title, p.seller_id, p.status, u.status AS seller_status FROM products p INNER JOIN users u ON u.id = p.seller_id WHERE p.id = :id FOR UPDATE');
            $product->execute(array(':id' => (int) $auction['product_id']));
            $productRow = $product->fetch();
            $leader = $pdo->prepare('SELECT bidder_id, amount FROM bids WHERE auction_id = :id ORDER BY amount DESC, id DESC LIMIT 1');
            $leader->execute(array(':id' => $auctionId));
            $winner = $leader->fetch();
            $winnerActive = false;
            if (is_array($winner)) {
                $eligible = $pdo->prepare('SELECT status FROM users WHERE id = :id FOR UPDATE');
                $eligible->execute(array(':id' => (int) $winner['bidder_id']));
                $winnerActive = $eligible->fetchColumn() === 'active';
            }
            $sellerEligible = false;
            if (is_array($productRow) && $productRow['seller_status'] === 'active') {
                try { MarketplaceAccess::user($pdo, (int) $productRow['seller_id'], array('seller')); $sellerEligible = true; }
                catch (AuthorizationException $exception) { /* Keep bids and financial history when selling access is removed. */ }
            }
            $isUnsold = !is_array($winner) || !is_array($productRow) || $productRow['status'] !== 'approved'
                || !$sellerEligible || !$winnerActive;
            $status = $isUnsold ? 'unsold' : 'awaiting_payment';
            $update = $pdo->prepare(
                'UPDATE auctions SET status = :status, winner_user_id = :winner, finalized_at = UTC_TIMESTAMP(), '
                . 'updated_at = UTC_TIMESTAMP() WHERE id = :id AND status IN ("scheduled", "active")'
            );
            $update->bindValue(':status', $status, PDO::PARAM_STR);
            $update->bindValue(':winner', $isUnsold ? null : (int) $winner['bidder_id'], $isUnsold ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $update->bindValue(':id', $auctionId, PDO::PARAM_INT);
            $update->execute();
            if ($isUnsold && is_array($productRow)) {
                $archive = $pdo->prepare('UPDATE products SET status = "archived", updated_at = UTC_TIMESTAMP() WHERE id = :id AND status = "approved"');
                $archive->execute(array(':id' => (int) $auction['product_id']));
            } elseif (!$isUnsold) {
                $orderId = OrderService::winningOrder($pdo, $auctionId, $auction, $productRow, $winner);
                self::notify($pdo, (int) $winner['bidder_id'], 'auction_ended_winner', array('auction_id' => $auctionId, 'order_id' => $orderId));
                self::notify($pdo, (int) $productRow['seller_id'], 'auction_ended', array('auction_id' => $auctionId, 'order_id' => $orderId));
            }
            (new AuditLogRepository())->insert($pdo, null, 'auction.finalized', 'auction', $auctionId, array('status' => $status));
            $pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $exception;
        }
    }

    /** Consider only eligible auctions with recipients still awaiting their one ending-soon alert. */
    public function notifyEndingSoon(int $limit = 100): int
    {
        $limit = max(1, min(200, $limit));
        $pdo = $this->database->connect();
        $categories = array_map('intval', array_column((new CategoryService($this->database))->publicCategories(), 'id'));
        if (!$categories) { return 0; }
        $pendingRecipient = self::pendingEndingSoonRecipient();
        $auctions = $pdo->prepare(
            'SELECT a.id FROM auctions a INNER JOIN products p ON p.id = a.product_id '
            . 'INNER JOIN users seller ON seller.id = p.seller_id '
            . 'WHERE a.status IN ("scheduled", "active") AND a.ends_at > UTC_TIMESTAMP() '
            . 'AND a.ends_at <= UTC_TIMESTAMP() + INTERVAL 1 HOUR '
            . 'AND p.status = "approved" AND p.purchase_type = "auction" AND p.delivery_option <> "pickup" '
            . 'AND seller.status = "active" AND EXISTS (SELECT 1 FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id '
            . 'WHERE ur.user_id = seller.id AND r.name = "seller") AND p.category_id IN (' . implode(',', $categories) . ') '
            . 'AND (EXISTS (SELECT 1 FROM watchlist w INNER JOIN users recipient ON recipient.id = w.user_id '
            . 'WHERE w.product_id = p.id AND ' . $pendingRecipient . ') '
            . 'OR EXISTS (SELECT 1 FROM bids b INNER JOIN users recipient ON recipient.id = b.bidder_id '
            . 'WHERE b.auction_id = a.id AND ' . $pendingRecipient . ')) '
            . 'ORDER BY a.ends_at, a.id LIMIT :lim'
        );
        $auctions->bindValue(':lim', $limit, PDO::PARAM_INT);
        $auctions->execute();
        $ids = $auctions->fetchAll(PDO::FETCH_COLUMN);
        $sent = 0;
        foreach ($ids as $id) {
            $sent += self::retryTransaction(function () use ($id): int {
                return $this->notifyEndingSoonAuctionOnce((int) $id);
            });
        }
        return $sent;
    }

    private function notifyEndingSoonAuctionOnce(int $auctionId): int
    {
        $pdo = $this->database->connect();
        $pdo->beginTransaction();
        try {
            // Serialize all service callers on the auction, independently of the CLI worker lock.
            $lock = $pdo->prepare(
                'SELECT a.product_id, a.status, a.ends_at, p.seller_id, p.category_id, p.status AS product_status, '
                . 'p.purchase_type, p.delivery_option, seller.status AS seller_status, '
                . '(a.ends_at > UTC_TIMESTAMP() AND a.ends_at <= UTC_TIMESTAMP() + INTERVAL 1 HOUR) AS ending_soon '
                . 'FROM auctions a INNER JOIN products p ON p.id = a.product_id '
                . 'INNER JOIN users seller ON seller.id = p.seller_id WHERE a.id = :auction FOR UPDATE'
            );
            $lock->execute(array(':auction' => $auctionId));
            $row = $lock->fetch();
            if (!is_array($row) || !in_array($row['status'], array('scheduled', 'active'), true)
                || !(int) $row['ending_soon'] || $row['product_status'] !== 'approved'
                || $row['purchase_type'] !== 'auction' || $row['delivery_option'] === 'pickup'
                || $row['seller_status'] !== 'active') {
                $pdo->commit();
                return 0;
            }
            try { MarketplaceAccess::category($pdo, (int) $row['category_id']); }
            catch (CatalogValidationException $exception) { $pdo->commit(); return 0; }
            try { MarketplaceAccess::user($pdo, (int) $row['seller_id'], array('seller')); }
            catch (AuthorizationException $exception) { $pdo->commit(); return 0; }

            // UNION deduplicates users who both watch and bid. Current reads follow the auction lock.
            $audience = $pdo->prepare(
                'SELECT recipient.id FROM users recipient INNER JOIN ('
                . 'SELECT w.user_id FROM watchlist w WHERE w.product_id = :product '
                . 'UNION SELECT b.bidder_id AS user_id FROM bids b WHERE b.auction_id = :bid_auction'
                . ') audience ON audience.user_id = recipient.id '
                . 'INNER JOIN auctions a ON a.id = :alert_auction '
                . 'WHERE ' . self::pendingEndingSoonRecipient() . ' ORDER BY recipient.id FOR UPDATE'
            );
            $audience->execute(array(':product' => (int) $row['product_id'],
                ':bid_auction' => $auctionId, ':alert_auction' => $auctionId));
            $recipients = $audience->fetchAll(PDO::FETCH_COLUMN);
            // Waiting for recipient locks must not deliver an alert for an auction that has ended.
            if ($row['ends_at'] <= (string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn()) {
                $pdo->commit();
                return 0;
            }
            foreach ($recipients as $userId) {
                self::notify($pdo, (int) $userId, 'auction_ending_soon', array(
                    'auction_id' => $auctionId, 'product_id' => (int) $row['product_id'], 'ends_at' => $row['ends_at'],
                ));
            }
            $pdo->commit();
            return count($recipients);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $exception;
        }
    }

    /** Shared predicate for the auction selector and the locked recipient query; aliases are fixed. */
    private static function pendingEndingSoonRecipient(): string
    {
        return 'recipient.status = "active" AND NOT EXISTS (SELECT 1 FROM notifications n '
            . 'WHERE n.user_id = recipient.id AND n.type = "auction_ending_soon" '
            . 'AND JSON_UNQUOTE(JSON_EXTRACT(n.payload, \'$.auction_id\')) = CAST(a.id AS CHAR))';
    }

    private static function notify(PDO $pdo, int $userId, string $type, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) { throw new CatalogValidationException('Notification could not be prepared.'); }
        $insert = $pdo->prepare('INSERT INTO notifications (user_id, type, payload, created_at) VALUES (:user, :type, :payload, UTC_TIMESTAMP())');
        $insert->execute(array(':user' => $userId, ':type' => $type, ':payload' => $json));
    }

    /** Retry only after the inner transaction has rolled back; no external side effects occur there. */
    private static function retryTransaction(callable $work)
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try { return $work(); }
            catch (\PDOException $error) {
                if ($attempt >= 2 || !in_array((int)($error->errorInfo[1] ?? 0), array(1205,1213), true)) { throw $error; }
            }
        }
        throw new \RuntimeException('Auction transaction could not complete.');
    }

    private static function assertFutureStart(PDO $pdo, DateTimeImmutable $startsAt): void
    {
        $now = new DateTimeImmutable((string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn(), new DateTimeZone('UTC'));
        if ($startsAt <= $now) {
            throw new CatalogValidationException('The auction must start in the future. Choose a later start time.');
        }
    }

    private static function parseUtcDate(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d H:i:s') !== $value) { return null; }
        return $date;
    }

    private static function normalizeAmount(string $amount): ?string
    {
        $amount = trim($amount);
        if (!preg_match('/\A(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?\z/', $amount)) { return null; }
        $parts = explode('.', $amount, 2);
        return $parts[0] . '.' . str_pad(isset($parts[1]) ? $parts[1] : '', 2, '0');
    }

    private static function estimateRange(array $input): array
    {
        $values = array();
        foreach (array('estimate_low', 'estimate_high') as $field) {
            $raw = $input[$field] ?? '';
            if (!is_string($raw)) {
                throw new CatalogValidationException('Enter valid EGP estimates with at most two decimal places.');
            }
            $value = trim($raw) === '' ? null : self::normalizeAmount($raw);
            if (trim($raw) !== '' && $value === null) {
                throw new CatalogValidationException('Enter valid EGP estimates with at most two decimal places.');
            }
            $values[] = $value;
        }
        if (($values[0] === null) !== ($values[1] === null)
            || ($values[0] !== null && self::amountCents($values[1]) < self::amountCents($values[0]))) {
            throw new CatalogValidationException('Enter both estimate values, with the high estimate at least the low estimate.');
        }
        return $values;
    }

    private static function amountCents(string $amount): int
    {
        list($whole, $fraction) = explode('.', $amount, 2);
        return ((int) $whole * 100) + (int) $fraction;
    }

    private static function formatCents(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
