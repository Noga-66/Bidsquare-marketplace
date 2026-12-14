<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Database\Database;
use BidSquare\Repositories\AuditLogRepository;
use BidSquare\Support\ProductAttributes;
use PDO;
use PDOException;
use Throwable;

final class ProductListingService extends TransactionalService
{
    public function __construct(Database $database)
    {
        parent::__construct($database);
    }

    /** Keep the newest cards in order and use distinct listings for the other shelves. */
    public function homeSections(): array
    {
        $latest = $this->search(['sort'=>'newest']);
        $featured = array_slice($latest['items'], 0, 8);
        $seen = array_fill_keys(array_column($featured, 'id'), true);
        $unseen = static fn(array $item): bool => !isset($seen[$item['id']]);
        $auctions = $this->search(['type'=>'auction', 'sort'=>'most_bids'])['items'];
        $fixed = $this->search(['type'=>'fixed', 'sort'=>'most_watched', 'per_page'=>'48'])['items'];
        $picks = [];
        $remaining = [];
        foreach (array_filter($fixed, $unseen) as $item) {
            $category = $item['category_name'];
            if (!isset($picks[$category])) { $picks[$category] = $item; }
            else { $remaining[] = $item; }
            if (count($picks) === 4) { break; }
        }
        return [
            'listingTotal' => (int) $latest['total'],
            'featured' => $featured,
            'fixedItems' => array_slice(array_merge(array_values($picks), $remaining), 0, 4),
            'auctionItems' => array_slice(array_filter($auctions, $unseen), 0, 4),
        ];
    }

    public function search(array $filters, bool $includeConditions = false): array
    {
        $endingWithin = array_key_exists('ending_within', $filters) ? $filters['ending_within'] : '';
        $endingWindows = array('1d' => 1, '7d' => 7, '30d' => 30);
        if (!is_string($endingWithin) || ($endingWithin !== '' && !isset($endingWindows[$endingWithin]))) {
            throw new CatalogValidationException('Choose an ending window of one day, one week or one month.', 'ending_within');
        }
        $conditions = array(
            'p.status = "approved"', 'u.status = "active"', 'c.is_active = 1',
            'EXISTS (SELECT 1 FROM user_roles sur INNER JOIN roles sr ON sr.id = sur.role_id WHERE sur.user_id = u.id AND sr.name = "seller")',
            '(p.purchase_type = "fixed" OR a.status IN ("scheduled", "active"))',
        );
        $visibleCategories = array_map('intval', array_column((new CategoryService($this->database))->publicCategories(), 'id'));
        $conditions[] = $visibleCategories ? 'p.category_id IN (' . implode(',', $visibleCategories) . ')' : '1 = 0';
        $publicConditions = $conditions;
        $seller = isset($filters['seller_id']) && is_string($filters['seller_id']) && ctype_digit($filters['seller_id']) ? (int)$filters['seller_id'] : 0;
        $params = array();
        if ($seller > 0) { $conditions[] = 'p.seller_id = :seller_filter'; $params[':seller_filter'] = $seller; }
        $term = isset($filters['q']) && is_string($filters['q']) ? trim($filters['q']) : '';
        if ($term !== '') {
            if (!preg_match('//u', $term)) { throw new CatalogValidationException('Search text is not valid UTF-8.', 'q'); }
            if (self::textLength($term) > 100) { $term = self::truncateText($term, 100); }
            $term = str_replace(array('!', '%', '_'), array('!!', '!%', '!_'), $term);
            $conditions[] = "(p.title LIKE :title ESCAPE '!' OR p.description LIKE :description ESCAPE '!')";
            $params[':title'] = '%' . $term . '%';
            $params[':description'] = '%' . $term . '%';
        }
        $category = isset($filters['category_id']) && is_string($filters['category_id']) ? $filters['category_id'] : '';
        if ($category !== '' && ctype_digit($category) && (int) $category > 0) {
            // A parent category includes every active descendant (sub-categories are ints from the DB, so inlining is safe).
            $treeIds = self::categoryTreeIds($this->database, (int) $category);
            $conditions[] = 'p.category_id IN (' . implode(',', $treeIds) . ')';
        }
        $priceExpression = 'CASE WHEN p.purchase_type = "auction" THEN a.current_price ELSE p.price END';
        foreach (array('min_price', 'max_price') as $priceKey) {
            $priceText = isset($filters[$priceKey]) && is_string($filters[$priceKey]) ? trim($filters[$priceKey]) : '';
            if ($priceText !== '') {
                if (!preg_match('/\A(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?\z/', $priceText)) {
                    throw new CatalogValidationException('Enter a valid EGP price filter.', $priceKey);
                }
                $conditions[] = $priceExpression . ' ' . ($priceKey === 'min_price' ? '>=' : '<=') . ' :' . $priceKey;
                $params[':' . $priceKey] = self::normalizePrice($priceText);
            }
        }
        if (isset($params[':min_price'], $params[':max_price'])
            && self::comparePrices($params[':min_price'], $params[':max_price']) > 0) {
            throw new CatalogValidationException('Minimum price cannot exceed maximum price.');
        }
        foreach (array_keys(ProductAttributes::labels()) as $attrKey) {
            $attrText = isset($filters['attr_' . $attrKey]) && is_string($filters['attr_' . $attrKey]) ? trim($filters['attr_' . $attrKey]) : '';
            if ($attrText === '') { continue; }
            if (!preg_match('//u', $attrText)) { throw new CatalogValidationException('Filter text is not valid UTF-8.', 'attr_' . $attrKey); }
            $attrValue = ProductAttributes::validatedValue($attrKey, $attrText);
            if (ProductAttributes::isFreeText($attrKey)) {
                $escaped = str_replace(array('!', '%', '_'), array('!!', '!%', '!_'), $attrValue);
                $conditions[] = "EXISTS (SELECT 1 FROM product_attributes pa WHERE pa.product_id = p.id AND pa.attribute_key = :attr_key_{$attrKey} AND pa.attribute_value LIKE :attr_val_{$attrKey} ESCAPE '!')";
                $params[':attr_val_' . $attrKey] = '%' . $escaped . '%';
            } else {
                $conditions[] = "EXISTS (SELECT 1 FROM product_attributes pa WHERE pa.product_id = p.id AND pa.attribute_key = :attr_key_{$attrKey} AND pa.attribute_value = :attr_val_{$attrKey})";
                $params[':attr_val_' . $attrKey] = $attrValue;
            }
            $params[':attr_key_' . $attrKey] = $attrKey;
        }
        $type = isset($filters['type']) && is_string($filters['type']) ? $filters['type'] : '';
        if (in_array($type, array('fixed', 'auction'), true)) {
            $conditions[] = 'p.purchase_type = :purchase_type';
            $params[':purchase_type'] = $type;
        }
        if ($endingWithin !== '') {
            if ($type === 'fixed') {
                throw new CatalogValidationException('Ending within applies to auctions. Choose Auction or All listing types.', 'ending_within');
            }
            $conditions[] = 'p.purchase_type = "auction"';
            $conditions[] = 'a.ends_at > UTC_TIMESTAMP() AND a.ends_at <= TIMESTAMPADD(DAY, :ending_days, UTC_TIMESTAMP())';
            $params[':ending_days'] = $endingWindows[$endingWithin];
        }
        $condition = isset($filters['condition']) && is_string($filters['condition']) ? trim($filters['condition']) : '';
        if ($condition !== '') {
            if (!preg_match('//u', $condition) || self::textLength($condition) > 60) {
                throw new CatalogValidationException('Choose a condition of at most 60 characters.', 'condition');
            }
            $conditions[] = 'p.condition_label = :condition_label';
            $params[':condition_label'] = $condition;
        }
        $sorts = array(
            'newest' => 'p.created_at DESC, p.id DESC',
            'price_asc' => $priceExpression . ' ASC, p.id DESC',
            'price_desc' => $priceExpression . ' DESC, p.id DESC',
            'ending_soon' => '(a.ends_at IS NULL) ASC, a.ends_at ASC, p.id DESC',
            'most_bids' => '(SELECT COUNT(*) FROM bids bm WHERE bm.auction_id = a.id) DESC, p.created_at DESC, p.id DESC',
            'most_watched' => '(SELECT COUNT(*) FROM watchlist wm WHERE wm.product_id = p.id) DESC, p.created_at DESC, p.id DESC',
        );
        $sort = isset($filters['sort']) && is_string($filters['sort']) && isset($sorts[$filters['sort']])
            ? $filters['sort'] : 'newest';
        $pageText = isset($filters['page']) && is_string($filters['page']) ? $filters['page'] : '1';
        $page = ctype_digit($pageText) ? max(1, min(100000, (int) $pageText)) : 1;
        $perPageText = isset($filters['per_page']) && is_string($filters['per_page']) ? $filters['per_page'] : '12';
        $pageSize = in_array($perPageText, array('12', '24', '48'), true) ? (int) $perPageText : 12;
        $where = implode(' AND ', $conditions);
        $pdo = $this->database->connect();
        // Offer labels actually used by visible listings, independently of the active filters.
        $conditionOptions = array();
        if ($includeConditions) {
            $conditionQuery = $pdo->prepare(
                'SELECT DISTINCT p.condition_label FROM products p INNER JOIN users u ON u.id = p.seller_id '
                . 'INNER JOIN categories c ON c.id = p.category_id LEFT JOIN auctions a ON a.product_id = p.id '
                . 'WHERE ' . implode(' AND ', $publicConditions) . ' ORDER BY p.condition_label LIMIT 100'
            );
            $conditionQuery->execute();
            $conditionOptions = $conditionQuery->fetchAll(PDO::FETCH_COLUMN);
        }
        $count = $pdo->prepare(
            'SELECT COUNT(*) FROM products p INNER JOIN users u ON u.id = p.seller_id '
            . 'INNER JOIN categories c ON c.id = p.category_id LEFT JOIN auctions a ON a.product_id = p.id WHERE ' . $where
        );
        self::bindSearchParams($count, $params);
        $count->execute();
        $total = (int) $count->fetchColumn();
        $page = min($page, max(1, (int) ceil($total / $pageSize)));
        // Group buy-now listings before auctions across pages; keep the chosen sort within each type.
        $statement = $pdo->prepare(
            'SELECT p.id, p.seller_id, p.title, p.description, p.condition_label, p.purchase_type, p.price, p.delivery_option, '
            . 'a.id AS auction_id, a.current_price AS auction_current_price, a.starts_at AS auction_starts_at, a.ends_at AS auction_ends_at, a.status AS auction_status, a.estimate_low, a.estimate_high, p.created_at, '
            . '(a.status IN ("scheduled", "active") AND a.starts_at <= UTC_TIMESTAMP() AND a.ends_at > UTC_TIMESTAMP() AND p.delivery_option <> "pickup") AS auction_accepts_bids, '
            . '(SELECT COUNT(*) FROM bids bc WHERE bc.auction_id = a.id) AS bid_count, '
            . 'c.name AS category_name, (SELECT pi.id FROM product_images pi WHERE pi.product_id = p.id '
            . 'ORDER BY pi.position, pi.id LIMIT 1) AS image_id '
            . 'FROM products p INNER JOIN users u ON u.id = p.seller_id '
            . 'INNER JOIN categories c ON c.id = p.category_id LEFT JOIN auctions a ON a.product_id = p.id WHERE ' . $where
            . ' ORDER BY CASE WHEN p.purchase_type = "auction" THEN 1 ELSE 0 END ASC, '
            . $sorts[$sort] . ' LIMIT :limit OFFSET :offset'
        );
        self::bindSearchParams($statement, $params);
        $statement->bindValue(':limit', $pageSize, PDO::PARAM_INT);
        $statement->bindValue(':offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
        $statement->execute();
        $items = $statement->fetchAll();
        foreach ($items as &$item) { $item['demo_image_url'] = \BidSquare\Support\DemoAssets::url((int)$item['id']); }
        unset($item);
        return array('items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize, 'conditions' => $conditionOptions);
    }

    public function publicProduct(int $productId): ?array
    {
        if ($productId < 1) { return null; }
        $statement = $this->database->connect()->prepare(
            'SELECT p.id, p.seller_id, p.category_id, p.title, p.description, p.condition_label, p.purchase_type, '
            . 'p.status, p.price, p.delivery_option, (p.stock_on_hand - p.reserved_quantity) AS stock_on_hand, a.id AS auction_id, a.starting_price, a.current_price AS auction_current_price, a.estimate_low, a.estimate_high, '
            . 'a.minimum_increment, a.starts_at, a.ends_at, a.status AS auction_status, p.created_at, p.updated_at, c.name AS category_name, '
            . '(SELECT COUNT(*) FROM bids bc WHERE bc.auction_id = a.id) AS bid_count, '
            . '(a.status IN ("scheduled", "active") AND a.starts_at <= UTC_TIMESTAMP() AND a.ends_at > UTC_TIMESTAMP() AND p.delivery_option <> "pickup") AS auction_accepts_bids, '
            . '(SELECT pi.id FROM product_images pi WHERE pi.product_id = p.id ORDER BY pi.position, pi.id LIMIT 1) AS image_id '
            . 'FROM products p INNER JOIN categories c ON c.id = p.category_id '
            . 'INNER JOIN users u ON u.id = p.seller_id LEFT JOIN auctions a ON a.product_id = p.id '
            . 'WHERE p.id = :id AND p.status = "approved" AND u.status = "active" AND c.is_active = 1 '
            . 'AND EXISTS (SELECT 1 FROM user_roles sur INNER JOIN roles sr ON sr.id = sur.role_id WHERE sur.user_id = u.id AND sr.name = "seller") '
            . 'AND (p.purchase_type = "fixed" OR a.status IN ("scheduled", "active")) LIMIT 1'
        );
        $statement->execute(array(':id' => $productId));
        $row = $statement->fetch();
        if (!is_array($row)) { return null; }
        try { MarketplaceAccess::category($this->database->connect(), (int)$row['category_id']); }
        catch (CatalogValidationException $exception) { return null; }
        $images = $this->database->connect()->prepare(
            'SELECT id, position, mime_type, width, height FROM product_images WHERE product_id = :id ORDER BY position, id'
        );
        $images->execute(array(':id' => $productId));
        $row['images'] = $images->fetchAll();
        $row['demo_image_url'] = \BidSquare\Support\DemoAssets::url($productId);
        $row['attributes'] = ProductAttributes::forProduct($this->database->connect(), $productId);
        return $row;
    }

    public function sellerProduct(int $sellerId, int $productId): ?array
    {
        $pdo = $this->database->connect();
        self::assertSeller($pdo, $sellerId);
        $statement = $pdo->prepare(
            'SELECT p.*, c.name AS category_name FROM products p INNER JOIN categories c ON c.id = p.category_id '
            . 'WHERE p.id = :product AND p.seller_id = :seller LIMIT 1'
        );
        $statement->execute(array(':product' => $productId, ':seller' => $sellerId));
        $row = $statement->fetch();
        if (is_array($row)) {
            $terms = \BidSquare\Repositories\MarketplaceRepository::one($pdo,
                'SELECT status, (starts_at <= UTC_TIMESTAMP()) AS started FROM auctions WHERE product_id = ?', array($productId));
            $row['auction_locked'] = $terms !== null && ($terms['status'] !== 'scheduled' || (int)$terms['started'] === 1);
            $row['attributes'] = ProductAttributes::forProduct($pdo, $productId);
        }
        return is_array($row) ? $row : null;
    }

    public function adminProduct(int $adminId, int $productId): ?array
    {
        if ($productId < 1) { return null; }
        $pdo = $this->database->connect();
        CategoryService::assertAdmin($pdo, $adminId);
        $statement = $pdo->prepare(
            'SELECT p.*, c.name AS category_name, u.email AS seller_email, '
            . '(SELECT a.status FROM auctions a WHERE a.product_id = p.id LIMIT 1) AS auction_status, '
            . '(SELECT a.starts_at FROM auctions a WHERE a.product_id = p.id LIMIT 1) AS auction_starts_at '
            . 'FROM products p INNER JOIN categories c ON c.id = p.category_id '
            . 'INNER JOIN users u ON u.id = p.seller_id WHERE p.id = :product LIMIT 1'
        );
        $statement->execute(array(':product' => $productId));
        $row = $statement->fetch();
        if (!is_array($row)) { return null; }
        $terms = \BidSquare\Repositories\MarketplaceRepository::one($pdo,
            'SELECT status, (starts_at <= UTC_TIMESTAMP()) AS started FROM auctions WHERE product_id = ?', array($productId));
        $row['auction_locked'] = $terms !== null && ($terms['status'] !== 'scheduled' || (int)$terms['started'] === 1);
        $row['attributes'] = ProductAttributes::forProduct($pdo, $productId);
        return $row;
    }

    public function sellerProducts(int $sellerId): array
    {
        $pdo = $this->database->connect();
        self::assertSeller($pdo, $sellerId);
        $statement = $pdo->prepare(
            'SELECT p.id, p.title, p.purchase_type, p.status, p.price, p.stock_on_hand, p.reserved_quantity, '
            . 'p.updated_at, c.name AS category_name, '
            . 'EXISTS(SELECT 1 FROM auctions a WHERE a.product_id=p.id AND (a.status<>"scheduled" OR a.starts_at<=UTC_TIMESTAMP() '
            . 'OR EXISTS(SELECT 1 FROM bids b WHERE b.auction_id=a.id))) AS auction_locked FROM products p '
            . 'INNER JOIN categories c ON c.id = p.category_id WHERE p.seller_id = :seller '
            . 'ORDER BY p.updated_at DESC, p.id DESC LIMIT 200'
        );
        $statement->execute(array(':seller' => $sellerId));
        return $statement->fetchAll();
    }

    public function pendingReview(int $adminId): array
    {
        $pdo = $this->database->connect();
        CategoryService::assertAdmin($pdo, $adminId);
        $products = $pdo->query(
            'SELECT p.id, p.seller_id, p.title, p.description, p.condition_label, p.purchase_type, p.price, '
            . 'p.stock_on_hand, p.delivery_option, p.submitted_at, c.name AS category_name, '
            . 'a.id AS auction_id, a.status AS auction_status, a.starts_at, a.ends_at, a.starting_price, '
            . 'a.minimum_increment, a.estimate_low, a.estimate_high FROM products p '
            . 'INNER JOIN categories c ON c.id = p.category_id INNER JOIN users u ON u.id = p.seller_id '
            . 'LEFT JOIN auctions a ON a.product_id = p.id '
            . 'WHERE p.status = "pending_review" AND u.status = "active" '
            . 'AND EXISTS (SELECT 1 FROM user_roles sur INNER JOIN roles sr ON sr.id = sur.role_id WHERE sur.user_id = u.id AND sr.name = "seller") '
            . 'ORDER BY p.submitted_at, p.id LIMIT 200'
        )->fetchAll();
        if (!$products) { return array(); }

        // Fetch the bounded queue's private review metadata together, without exposing storage paths.
        $byId = array();
        foreach ($products as $index => $product) {
            $byId[(int) $product['id']] = $index;
            $products[$index]['images'] = array();
            $products[$index]['attributes'] = array();
        }
        $ids = array_keys($byId);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $images = $pdo->prepare('SELECT id, product_id, position, width, height FROM product_images '
            . 'WHERE product_id IN (' . $placeholders . ') ORDER BY product_id, position, id');
        $images->execute($ids);
        foreach ($images->fetchAll() as $image) {
            $products[$byId[(int) $image['product_id']]]['images'][] = $image;
        }
        $attributes = $pdo->prepare('SELECT product_id, attribute_key, attribute_value FROM product_attributes '
            . 'WHERE product_id IN (' . $placeholders . ')');
        $attributes->execute($ids);
        $labels = ProductAttributes::labels();
        foreach ($attributes->fetchAll() as $attribute) {
            if (isset($labels[$attribute['attribute_key']])) {
                $products[$byId[(int) $attribute['product_id']]]['attributes'][$attribute['attribute_key']] = $attribute['attribute_value'];
            }
        }
        return $products;
    }

    public function create(int $sellerId, array $input): int
    {
        return $this->createListing($sellerId, $input, null);
    }

    public function activeSellers(int $adminId): array
    {
        $pdo = $this->database->connect();
        MarketplaceAccess::user($pdo, $adminId, ['admin'], false);
        return $pdo->query('SELECT u.id,u.email FROM users u INNER JOIN user_roles ur ON ur.user_id=u.id '
            . 'INNER JOIN roles r ON r.id=ur.role_id WHERE u.status="active" AND r.name="seller" '
            . 'ORDER BY u.email LIMIT 100')->fetchAll();
    }

    public function adminCreate(int $adminId, int $sellerId, array $input): int
    {
        return $this->createListing($sellerId, $input, $adminId);
    }

    private function createListing(int $sellerId, array $input, ?int $adminId): int
    {
        $data = self::validateListing($input, null);
        $attributes = ProductAttributes::fromInput($input);
        $deliveryOption = self::deliveryOptionFrom($input);
        return $this->transaction(function (PDO $pdo) use ($sellerId, $adminId, $data, $attributes, $deliveryOption): int {
            if ($adminId !== null) {
                MarketplaceAccess::user($pdo, $adminId, ['admin']);
                if ($data['stock_on_hand'] < 1) {
                    throw new CatalogValidationException('Enter at least one item.', 'stock_on_hand');
                }
                try { self::assertSeller($pdo, $sellerId); }
                catch (AuthorizationException $error) {
                    throw new CatalogValidationException('Choose an active seller account.', 'seller_id');
                }
            } else {
                self::assertSeller($pdo, $sellerId);
            }
            self::assertActiveCategory($pdo, $data['category_id']);
            // Timed auctions need the owner's schedule before submission.
            $review = $adminId !== null && $data['purchase_type'] === 'fixed';
            $insert = $pdo->prepare(
                'INSERT INTO products (seller_id, category_id, title, description, condition_label, purchase_type, status, '
                . 'price, stock_on_hand, reserved_quantity, delivery_option, submitted_at, created_at, updated_at) VALUES '
                . '(:seller_id, :category_id, :title, :description, :condition_label, :purchase_type, :status, '
                . ':price, :stock, 0, :delivery_option, IF(:review=1, UTC_TIMESTAMP(), NULL), UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );
            self::bindListing($insert, $data);
            $insert->bindValue(':status', $review ? 'pending_review' : 'draft', PDO::PARAM_STR);
            $insert->bindValue(':review', (int) $review, PDO::PARAM_INT);
            $insert->bindValue(':delivery_option', $deliveryOption, PDO::PARAM_STR);
            $insert->bindValue(':seller_id', $sellerId, PDO::PARAM_INT);
            $insert->execute();
            $id = (int) $pdo->lastInsertId();
            ProductAttributes::replace($pdo, $id, $attributes);
            (new AuditLogRepository())->insert($pdo, $adminId ?? $sellerId,
                $adminId === null ? 'catalog.product_created' : 'catalog.product_admin_created', 'product', $id,
                ['seller_id' => $sellerId, 'purchase_type' => $data['purchase_type'], 'status' => $review ? 'pending_review' : 'draft']);
            return $id;
        });
    }

    public function update(int $sellerId, int $productId, array $input): void
    {
        if ($productId < 1) { throw new CatalogValidationException('Choose a valid listing.'); }
        $this->transaction(function (PDO $pdo) use ($sellerId, $productId, $input): void {
            self::assertSeller($pdo, $sellerId);
            $lock = $pdo->prepare('SELECT purchase_type, status, reserved_quantity FROM products WHERE id = :id AND seller_id = :seller FOR UPDATE');
            $lock->execute(array(':id' => $productId, ':seller' => $sellerId));
            $current = $lock->fetch();
            if (!is_array($current)) { throw new CatalogValidationException('Listing was not found.'); }
            if (!in_array($current['status'], array('draft', 'rejected', 'approved'), true)) {
                throw new CatalogValidationException('This listing cannot be edited in its current state.');
            }
            $data = self::validateListing($input, $current['purchase_type']);
            $attributes = ProductAttributes::fromInput($input);
            $deliveryOption = self::deliveryOptionFrom($input);
            if ($data['stock_on_hand'] < (int) $current['reserved_quantity']) {
                throw new CatalogValidationException('Stock cannot be lower than stock already reserved.', 'stock_on_hand');
            }
            self::assertActiveCategory($pdo, $data['category_id']);
            self::assertAuctionEditable($pdo, $productId);
            $nextStatus = $current['status'] === 'approved' ? 'pending_review' : $current['status'];
            $statement = $pdo->prepare(
                'UPDATE products SET category_id = :category_id, title = :title, description = :description, '
                . 'condition_label = :condition_label, price = :price, stock_on_hand = :stock, delivery_option = :delivery_option, status = :status, '
                . 'moderation_note = NULL, submitted_at = IF(:status_check = "pending_review", UTC_TIMESTAMP(), submitted_at), '
                . 'reviewed_at = IF(:status_reviewed_at = "pending_review", NULL, reviewed_at), '
                . 'reviewed_by = IF(:status_reviewed_by = "pending_review", NULL, reviewed_by), updated_at = UTC_TIMESTAMP() '
                . 'WHERE id = :id AND seller_id = :seller'
            );
            self::bindListing($statement, $data, false);
            $statement->bindValue(':delivery_option', $deliveryOption, PDO::PARAM_STR);
            $statement->bindValue(':status', $nextStatus, PDO::PARAM_STR);
            $statement->bindValue(':status_check', $nextStatus, PDO::PARAM_STR);
            $statement->bindValue(':status_reviewed_at', $nextStatus, PDO::PARAM_STR);
            $statement->bindValue(':status_reviewed_by', $nextStatus, PDO::PARAM_STR);
            $statement->bindValue(':id', $productId, PDO::PARAM_INT);
            $statement->bindValue(':seller', $sellerId, PDO::PARAM_INT);
            $statement->execute();
            ProductAttributes::replace($pdo, $productId, $attributes);
            (new AuditLogRepository())->insert($pdo, $sellerId, 'catalog.product_updated', 'product', $productId, array('status' => $nextStatus));
        });
    }

    public function adminUpdate(int $adminId, int $productId, array $input): void
    {
        if ($productId < 1) { throw new CatalogValidationException('Choose a valid listing.'); }
        $this->transaction(function (PDO $pdo) use ($adminId, $productId, $input): void {
            $pdo->query('SELECT id FROM roles WHERE name = "admin" FOR UPDATE')->fetchColumn();
            CategoryService::assertAdmin($pdo, $adminId);
            $lock = $pdo->prepare(
                'SELECT purchase_type, status, reserved_quantity, seller_id FROM products WHERE id = :id FOR UPDATE'
            );
            $lock->execute(array(':id' => $productId));
            $current = $lock->fetch();
            if (!is_array($current)) { throw new CatalogValidationException('Listing was not found.'); }
            if (!in_array($current['status'], array('draft', 'pending_review', 'rejected', 'approved'), true)) {
                throw new CatalogValidationException('This listing cannot be edited in its current state.');
            }
            if ((int) $current['reserved_quantity'] !== 0) {
                throw new CatalogValidationException('A listing with reserved stock cannot be edited.');
            }
            try { self::assertSeller($pdo, (int) $current['seller_id']); }
            catch (AuthorizationException $error) {
                throw new CatalogValidationException('The listing owner needs an active seller account.');
            }
            $data = self::validateListing($input, $current['purchase_type']);
            if ($current['purchase_type'] === 'fixed' && $data['stock_on_hand'] < 1) {
                throw new CatalogValidationException('Fixed-price stock must be at least one item.', 'stock_on_hand');
            }
            $attributes = ProductAttributes::fromInput($input);
            $deliveryOption = self::deliveryOptionFrom($input);
            self::assertActiveCategory($pdo, $data['category_id']);
            self::assertAuctionEditable($pdo, $productId);
            if ($current['purchase_type'] === 'auction') {
                $terms = $pdo->prepare('SELECT id FROM auctions WHERE product_id = ? AND status = "scheduled" AND starts_at > UTC_TIMESTAMP() FOR UPDATE');
                $terms->execute([$productId]);
                if (!$terms->fetchColumn()) {
                    throw new CatalogValidationException('The seller must schedule the auction before review.');
                }
            }
            $statement = $pdo->prepare(
                'UPDATE products SET category_id = :category_id, title = :title, description = :description, '
                . 'condition_label = :condition_label, price = :price, stock_on_hand = :stock, delivery_option = :delivery_option, '
                . 'status = "pending_review", moderation_note = NULL, submitted_at = UTC_TIMESTAMP(), reviewed_at = NULL, '
                . 'reviewed_by = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id'
            );
            self::bindListing($statement, $data, false);
            $statement->bindValue(':delivery_option', $deliveryOption, PDO::PARAM_STR);
            $statement->bindValue(':id', $productId, PDO::PARAM_INT);
            $statement->execute();
            ProductAttributes::replace($pdo, $productId, $attributes);
            (new AuditLogRepository())->insert($pdo, $adminId, 'catalog.product_admin_updated', 'product', $productId, array(
                'previous_status' => $current['status'],
                'new_status' => 'pending_review',
            ));
        });
    }

    public function adminArchive(int $adminId, int $productId, bool $confirmed): void
    {
        if ($productId < 1) { throw new CatalogValidationException('Choose a valid listing.'); }
        if (!$confirmed) { throw new CatalogValidationException('Confirm that this listing should be archived.'); }
        $this->transaction(function (PDO $pdo) use ($adminId, $productId): void {
            $pdo->query('SELECT id FROM roles WHERE name = "admin" FOR UPDATE')->fetchColumn();
            CategoryService::assertAdmin($pdo, $adminId);
            $lock = $pdo->prepare('SELECT seller_id, status, reserved_quantity FROM products WHERE id = :id FOR UPDATE');
            $lock->execute(array(':id' => $productId));
            $product = $lock->fetch();
            if (!is_array($product)) { throw new CatalogValidationException('Listing was not found.'); }
            if (!in_array($product['status'], array('draft', 'pending_review', 'rejected', 'approved'), true)) {
                throw new CatalogValidationException('This listing cannot be archived in its current state.');
            }
            if ((int) $product['reserved_quantity'] !== 0) {
                throw new CatalogValidationException('A listing with reserved stock cannot be archived.');
            }
            self::assertAuctionEditable($pdo, $productId);
            $cancel = $pdo->prepare(
                'UPDATE auctions SET status = "cancelled", finalized_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() '
                . 'WHERE product_id = :product AND status = "scheduled"'
            );
            $cancel->execute(array(':product' => $productId));
            $update = $pdo->prepare(
                'UPDATE products SET status = "archived", moderation_note = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id'
            );
            $update->execute(array(':id' => $productId));
            (new AuditLogRepository())->insert($pdo, $adminId, 'catalog.product_admin_archived', 'product', $productId, array(
                'seller_id' => (int) $product['seller_id'],
            ));
        });
    }

    public function submit(int $sellerId, int $productId): void
    {
        $this->transaction(function (PDO $pdo) use ($sellerId, $productId): void {
            self::assertSeller($pdo, $sellerId);
            $lock = $pdo->prepare('SELECT category_id, purchase_type, delivery_option, status FROM products WHERE id = :id AND seller_id = :seller FOR UPDATE');
            $lock->execute(array(':id' => $productId, ':seller' => $sellerId));
            $product = $lock->fetch();
            if (!is_array($product) || !in_array($product['status'], array('draft', 'rejected'), true)) {
                throw new CatalogValidationException('Only a draft or rejected listing can be submitted.');
            }
            self::assertActiveCategory($pdo, (int) $product['category_id']);
            if ($product['purchase_type'] === 'auction') {
                if ($product['delivery_option'] === 'pickup') {
                    throw new CatalogValidationException('Online auction purchases require delivery. Choose delivery or delivery and pickup.', 'delivery_option');
                }
                $auction = $pdo->prepare('SELECT id FROM auctions WHERE product_id = :product AND status = "scheduled" AND starts_at > UTC_TIMESTAMP() LIMIT 1');
                $auction->execute(array(':product' => $productId));
                if ($auction->fetchColumn() === false) {
                    throw new CatalogValidationException('Set up an auction with a future start time before submitting this listing.');
                }
            }
            $update = $pdo->prepare(
                'UPDATE products SET status = "pending_review", moderation_note = NULL, submitted_at = UTC_TIMESTAMP(), '
                . 'reviewed_at = NULL, reviewed_by = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id'
            );
            $update->execute(array(':id' => $productId));
            (new AuditLogRepository())->insert($pdo, $sellerId, 'catalog.product_submitted', 'product', $productId, array());
        });
    }

    /** Soft-archive an own listing while preserving the product and image history. */
    public function archive(int $sellerId, int $productId): void
    {
        if ($productId < 1) { throw new CatalogValidationException('Choose a valid listing.'); }
        $this->transaction(function (PDO $pdo) use ($sellerId, $productId): void {
            self::assertSeller($pdo, $sellerId);
            $lock = $pdo->prepare(
                'SELECT status, reserved_quantity FROM products WHERE id = :id AND seller_id = :seller FOR UPDATE'
            );
            $lock->execute(array(':id' => $productId, ':seller' => $sellerId));
            $product = $lock->fetch();
            if (!is_array($product)) { throw new CatalogValidationException('Listing was not found.'); }
            if (!in_array($product['status'], array('draft', 'pending_review', 'rejected', 'approved'), true)) {
                throw new CatalogValidationException('This listing cannot be archived in its current state.');
            }
            if ((int) $product['reserved_quantity'] !== 0) {
                throw new CatalogValidationException('A listing with reserved stock cannot be archived.');
            }
            self::assertAuctionEditable($pdo, $productId);
            $cancel = $pdo->prepare('UPDATE auctions SET status = "cancelled", finalized_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE product_id = :product AND status = "scheduled"');
            $cancel->execute(array(':product' => $productId));
            $update = $pdo->prepare(
                'UPDATE products SET status = "archived", moderation_note = NULL, updated_at = UTC_TIMESTAMP() '
                . 'WHERE id = :id AND seller_id = :seller'
            );
            $update->execute(array(':id' => $productId, ':seller' => $sellerId));
            (new AuditLogRepository())->insert($pdo, $sellerId, 'catalog.product_archived', 'product', $productId, array());
        });
    }

    public function moderate(int $adminId, int $productId, string $decision, string $note): void
    {
        if (!in_array($decision, array('approve', 'reject'), true)) { throw new CatalogValidationException('Choose approve or reject.'); }
        $note = trim($note);
        if (self::textLength($note) > 1000 || ($decision === 'reject' && self::textLength($note) < 5)) {
            throw new CatalogValidationException('A rejection note is required and must be at most 1000 characters.', 'note');
        }
        $this->transaction(function (PDO $pdo) use ($adminId, $productId, $decision, $note): void {
            CategoryService::assertAdmin($pdo, $adminId);
            $lock = $pdo->prepare(
                'SELECT p.seller_id, p.category_id, p.purchase_type, p.delivery_option, p.status, u.status AS seller_status, c.is_active '
                . 'FROM products p INNER JOIN users u ON u.id = p.seller_id '
                . 'INNER JOIN categories c ON c.id = p.category_id WHERE p.id = :id FOR UPDATE'
            );
            $lock->execute(array(':id' => $productId));
            $product = $lock->fetch();
            if (!is_array($product) || $product['status'] !== 'pending_review') {
                throw new CatalogValidationException('Listing is not awaiting review.');
            }
            if ($decision === 'approve' && ($product['seller_status'] !== 'active' || (int) $product['is_active'] !== 1)) {
                throw new CatalogValidationException('This listing is not eligible for approval.');
            }
            if ($decision === 'approve') { self::assertSeller($pdo, (int)$product['seller_id']); }
            if ($decision === 'approve') { MarketplaceAccess::category($pdo, (int)$product['category_id']); }
            if ($decision === 'approve' && $product['purchase_type'] === 'auction') {
                if ($product['delivery_option'] === 'pickup') {
                    throw new CatalogValidationException('Pickup-only auctions cannot be approved for online purchases.');
                }
                $auction = $pdo->prepare('SELECT 1 FROM auctions WHERE product_id = :product AND status = "scheduled" AND starts_at > UTC_TIMESTAMP() LIMIT 1');
                $auction->execute(array(':product' => $productId));
                if ($auction->fetchColumn() === false) {
                    throw new CatalogValidationException('The auction must have valid scheduled terms before approval.');
                }
            }
            $status = $decision === 'approve' ? 'approved' : 'rejected';
            $update = $pdo->prepare(
                'UPDATE products SET status = :status, moderation_note = :note, reviewed_at = UTC_TIMESTAMP(), '
                . 'reviewed_by = :admin, updated_at = UTC_TIMESTAMP() WHERE id = :id'
            );
            $update->bindValue(':status', $status, PDO::PARAM_STR);
            $update->bindValue(':note', $note === '' ? null : $note, $note === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $update->bindValue(':admin', $adminId, PDO::PARAM_INT);
            $update->bindValue(':id', $productId, PDO::PARAM_INT);
            $update->execute();
            (new AuditLogRepository())->insert($pdo, $adminId, 'catalog.product_' . $decision, 'product', $productId, array('note' => $note));
        });
    }

    public static function assertSeller(PDO $pdo, int $sellerId): void
    {
        MarketplaceAccess::user($pdo, $sellerId, array('seller'), $pdo->inTransaction());
    }

    private static function assertActiveCategory(PDO $pdo, int $categoryId): void
    {
        MarketplaceAccess::category($pdo, $categoryId);
        $statement = $pdo->prepare('SELECT is_active FROM categories WHERE id = :id');
        $statement->execute(array(':id' => $categoryId));
        if ((int) $statement->fetchColumn() !== 1) {
            throw new CatalogValidationException('Choose an active category.', 'category_id');
        }
    }

    private static function validateListing(array $input, ?string $requiredType): array
    {
        $title = isset($input['title']) && is_string($input['title']) ? trim($input['title']) : '';
        $description = isset($input['description']) && is_string($input['description']) ? trim($input['description']) : '';
        $condition = isset($input['condition_label']) && is_string($input['condition_label']) ? trim($input['condition_label']) : '';
        $type = isset($input['purchase_type']) && is_string($input['purchase_type']) ? $input['purchase_type'] : '';
        $categoryText = isset($input['category_id']) && is_string($input['category_id']) ? $input['category_id'] : '';
        $priceText = isset($input['price']) && is_string($input['price']) ? trim($input['price']) : '';
        $stockText = isset($input['stock_on_hand']) && is_string($input['stock_on_hand']) ? trim($input['stock_on_hand']) : '';
        if (!in_array($type, array('fixed', 'auction'), true) || ($requiredType !== null && $type !== $requiredType)) {
            throw new CatalogValidationException('Purchase type cannot be changed after creation.', 'purchase_type');
        }
        if ($type === 'auction' && self::deliveryOptionFrom($input) === 'pickup') {
            throw new CatalogValidationException('Online auction purchases require delivery. Choose delivery or delivery and pickup.', 'delivery_option');
        }
        if (self::textLength($title) < 3 || self::textLength($title) > 160) {
            throw new CatalogValidationException('Titles must be 3 to 160 characters.', 'title');
        }
        if (self::textLength($description) < 10 || self::textLength($description) > 10000) {
            throw new CatalogValidationException('Description must be 10 to 10000 characters.', 'description');
        }
        if (self::textLength($condition) < 2 || self::textLength($condition) > 60) {
            throw new CatalogValidationException('Condition must be 2 to 60 characters.', 'condition_label');
        }
        if (!ctype_digit($categoryText) || (int) $categoryText < 1) {
            throw new CatalogValidationException('Choose a category.', 'category_id');
        }
        $stockCanonical = ltrim($stockText, '0');
        if ($stockCanonical === '') { $stockCanonical = '0'; }
        if (!ctype_digit($stockText) || strlen($stockCanonical) > 10
            || (strlen($stockCanonical) === 10 && strcmp($stockCanonical, '2147483647') > 0)) {
            throw new CatalogValidationException('Stock must be a nonnegative whole number.', 'stock_on_hand');
        }
        $stock = (int) $stockCanonical;
        if ($type === 'fixed') {
            if (!preg_match('/\A(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?\z/', $priceText)) {
                throw new CatalogValidationException('Enter a valid EGP price with up to two decimal places.', 'price');
            }
            $price = self::normalizePrice($priceText);
        } else {
            if ($stock !== 1 || $priceText !== '') {
                throw new CatalogValidationException('Auction listings use one item and have no fixed price.', 'purchase_type');
            }
            $price = null;
            $stock = 1;
        }
        return array(
            'category_id' => (int) $categoryText,
            'title' => $title,
            'description' => $description,
            'condition_label' => $condition,
            'purchase_type' => $type,
            'price' => $price,
            'stock_on_hand' => $stock,
        );
    }

    private static function bindListing($statement, array $data, bool $includeType = true): void
    {
        $statement->bindValue(':category_id', $data['category_id'], PDO::PARAM_INT);
        $statement->bindValue(':title', $data['title'], PDO::PARAM_STR);
        $statement->bindValue(':description', $data['description'], PDO::PARAM_STR);
        $statement->bindValue(':condition_label', $data['condition_label'], PDO::PARAM_STR);
        if ($includeType) { $statement->bindValue(':purchase_type', $data['purchase_type'], PDO::PARAM_STR); }
        $statement->bindValue(':price', $data['price'], $data['price'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $statement->bindValue(':stock', $data['stock_on_hand'], PDO::PARAM_INT);
    }

    private static function bindSearchParams($statement, array $params): void
    {
        foreach ($params as $name => $value) {
            $statement->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
    }

    public static function assertAuctionEditable(PDO $pdo, int $productId): void
    {
        $auction = $pdo->prepare('SELECT id, status, starts_at FROM auctions WHERE product_id = :product FOR UPDATE');
        $auction->execute(array(':product' => $productId));
        $row = $auction->fetch();
        if (!is_array($row)) { return; }
        // The locking query can wait across the start time. MySQL/MariaDB fixes
        // UTC_TIMESTAMP() at statement start, so refresh it after the lock is held.
        $now = (string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        $bids = $pdo->prepare('SELECT id FROM bids WHERE auction_id = :auction LIMIT 1');
        $bids->execute(array(':auction' => (int)$row['id']));
        if ($row['status'] !== 'scheduled' || $row['starts_at'] <= $now || $bids->fetchColumn() !== false) {
            throw new CatalogValidationException('An auction listing cannot be changed or archived after its start or first bid.');
        }
    }

    private static function textLength(string $value): int
    {
        if (!preg_match('//u', $value)) { return PHP_INT_MAX; }
        preg_match_all('/./us', $value, $matches);
        return count($matches[0]);
    }

    private static function normalizePrice(string $price): string
    {
        $parts = explode('.', $price, 2);
        $whole = $parts[0];
        $fraction = isset($parts[1]) ? $parts[1] : '';
        return $whole . '.' . str_pad($fraction, 2, '0');
    }

    /** Returns the category id plus all active descendant ids (breadth-first, cycle-safe). */
    public static function categoryTreeIds(Database $database, int $rootId): array
    {
        $childrenOf = array();
        foreach ((new CategoryService($database))->publicCategories() as $row) {
            $parent = $row['parent_id'] === null ? 0 : (int) $row['parent_id'];
            $childrenOf[$parent][] = (int) $row['id'];
        }
        $ids = array($rootId);
        $queue = array($rootId);
        while ($queue) {
            $current = array_shift($queue);
            foreach ($childrenOf[$current] ?? array() as $child) {
                if (!in_array($child, $ids, true)) { $ids[] = $child; $queue[] = $child; }
            }
        }
        return array_map('intval', $ids);
    }

    private static function deliveryOptionFrom(array $input): string
    {
        if (array_key_exists('delivery_option', $input) && !is_string($input['delivery_option'])) {
            throw new CatalogValidationException('Choose a valid delivery option.', 'delivery_option');
        }
        $value = isset($input['delivery_option']) && is_string($input['delivery_option']) ? $input['delivery_option'] : 'delivery';
        if (!in_array($value, array('delivery', 'pickup', 'both'), true)) {
            throw new CatalogValidationException('Choose a valid delivery option.', 'delivery_option');
        }
        return $value;
    }

    private static function comparePrices(string $left, string $right): int
    {
        list($leftWhole, $leftFraction) = explode('.', $left, 2);
        list($rightWhole, $rightFraction) = explode('.', $right, 2);
        $leftWhole = ltrim($leftWhole, '0');
        $rightWhole = ltrim($rightWhole, '0');
        $leftWhole = $leftWhole === '' ? '0' : $leftWhole;
        $rightWhole = $rightWhole === '' ? '0' : $rightWhole;
        if (strlen($leftWhole) !== strlen($rightWhole)) { return strlen($leftWhole) < strlen($rightWhole) ? -1 : 1; }
        $wholeComparison = strcmp($leftWhole, $rightWhole);
        return $wholeComparison !== 0 ? ($wholeComparison < 0 ? -1 : 1) : strcmp($leftFraction, $rightFraction);
    }

    private static function truncateText(string $value, int $maxCharacters): string
    {
        preg_match_all('/./us', $value, $matches);
        return implode('', array_slice($matches[0], 0, $maxCharacters));
    }
}
