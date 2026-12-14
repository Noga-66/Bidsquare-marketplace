<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Database\Database;
use BidSquare\Repositories\AuditLogRepository;
use BidSquare\Support\Logger;
use PDO;
use RuntimeException;
use Throwable;

final class ProductImageService
{
    private $database;
    private $directory;
    private $logger;
    private $storageVerified;

    public function __construct(Database $database, string $directory, ?Logger $logger = null, bool $storageVerified = false)
    {
        $this->database = $database;
        $this->directory = rtrim($directory, DIRECTORY_SEPARATOR);
        $this->logger = $logger;
        $this->storageVerified = $storageVerified;
    }

    public function upload(int $actorId, int $productId, array $upload, bool $admin = false): int
    {
        if (!$this->storageVerified) { throw new CatalogValidationException('Image uploads are disabled until runtime identity and private storage permissions are verified and approved.'); }
        if (!isset($upload['error'], $upload['tmp_name']) || (int) $upload['error'] !== UPLOAD_ERR_OK
            || !is_string($upload['tmp_name']) || !is_uploaded_file($upload['tmp_name'])) {
            throw new CatalogValidationException('The image upload did not complete.');
        }
        $metadata = ProductImageValidator::inspect($upload['tmp_name']);
        $fileName = bin2hex(random_bytes(32)) . '.' . $metadata['extension'];
        $target = $this->directory . DIRECTORY_SEPARATOR . $fileName;
        $moved = false;
        $pdo = $this->database->connect();
        $pdo->beginTransaction();
        try {
            $status = $this->lockEditableListing($pdo, $actorId, $productId, $admin);
            $positionsStatement = $pdo->prepare('SELECT position FROM product_images WHERE product_id = :product ORDER BY position FOR UPDATE');
            $positionsStatement->execute(array(':product' => $productId));
            $used = array_map('intval', $positionsStatement->fetchAll(PDO::FETCH_COLUMN));
            $position = null;
            for ($candidate = 1; $candidate <= 5; $candidate++) {
                if (!in_array($candidate, $used, true)) { $position = $candidate; break; }
            }
            if ($position === null) { throw new CatalogValidationException('A product can have at most five images.'); }

            $this->ensurePrivateDirectory();
            if (!move_uploaded_file($upload['tmp_name'], $target)) {
                throw new RuntimeException('Image storage is unavailable.');
            }
            $moved = true;
            $insert = $pdo->prepare(
                'INSERT INTO product_images (product_id, stored_name, position, mime_type, byte_size, width, height, created_at) '
                . 'VALUES (:product, :stored_name, :position, :mime_type, :byte_size, :width, :height, UTC_TIMESTAMP())'
            );
            $insert->execute(array(
                ':product' => $productId,
                ':stored_name' => $fileName,
                ':position' => $position,
                ':mime_type' => $metadata['mime_type'],
                ':byte_size' => $metadata['byte_size'],
                ':width' => $metadata['width'],
                ':height' => $metadata['height'],
            ));
            $imageId = (int) $pdo->lastInsertId();
            if ($status === 'approved') {
                $pending = $pdo->prepare(
                    'UPDATE products SET status = "pending_review", submitted_at = UTC_TIMESTAMP(), '
                    . 'reviewed_at = NULL, reviewed_by = NULL, moderation_note = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id'
                );
                $pending->execute(array(':id' => $productId));
            }
            (new AuditLogRepository())->insert($pdo, $actorId, 'catalog.product_image_added', 'product', $productId, array('image_id' => $imageId));
            $pdo->commit();
            return $imageId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($moved && is_file($target) && !is_link($target)) { @unlink($target); }
            throw $exception;
        }
    }

    public function storageVerified(): bool { return $this->storageVerified; }

    public function remove(int $actorId, int $productId, int $imageId, bool $admin = false): void
    {
        if (!$this->storageVerified) { throw new CatalogValidationException('Image changes are disabled until private storage permissions are verified and approved.'); }
        $pdo = $this->database->connect();
        $pdo->beginTransaction();
        $path = null;
        try {
            $status = $this->lockEditableListing($pdo, $actorId, $productId, $admin);
            $image = $pdo->prepare('SELECT stored_name FROM product_images WHERE id = :image AND product_id = :product FOR UPDATE');
            $image->execute(array(':image' => $imageId, ':product' => $productId));
            $fileName = $image->fetchColumn();
            if (!is_string($fileName)) { throw new CatalogValidationException('Image was not found.'); }
            $path = $this->safeStoredPath($fileName);
            $delete = $pdo->prepare('DELETE FROM product_images WHERE id = :image AND product_id = :product');
            $delete->execute(array(':image' => $imageId, ':product' => $productId));
            if ($status === 'approved') {
                $pending = $pdo->prepare(
                    'UPDATE products SET status = "pending_review", submitted_at = UTC_TIMESTAMP(), '
                    . 'reviewed_at = NULL, reviewed_by = NULL, moderation_note = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id'
                );
                $pending->execute(array(':id' => $productId));
            }
            (new AuditLogRepository())->insert($pdo, $actorId, 'catalog.product_image_removed', 'product', $productId, array('image_id' => $imageId));
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $exception;
        }
        if ($path !== null && is_file($path) && !is_link($path) && !@unlink($path) && $this->logger !== null) {
            $this->logger->warning('Product image cleanup failed after metadata removal.', array('exception_class' => 'FilesystemOperationFailed'));
        }
    }

    private function lockEditableListing(PDO $pdo, int $actorId, int $productId, bool $admin): string
    {
        MarketplaceAccess::user($pdo, $actorId, [$admin ? 'admin' : 'seller']);
        $lock = $pdo->prepare('SELECT seller_id,status,reserved_quantity FROM products WHERE id=? FOR UPDATE');
        $lock->execute([$productId]);
        $row = $lock->fetch();
        if (!$row || (!$admin && (int) $row['seller_id'] !== $actorId)) {
            throw new CatalogValidationException('Choose one of your own listings.');
        }
        if ($admin) { ProductListingService::assertSeller($pdo, (int) $row['seller_id']); }
        $allowed = ['draft', 'rejected', 'approved'];
        if ($admin) { $allowed[] = 'pending_review'; }
        if (!in_array($row['status'], $allowed, true) || (int) $row['reserved_quantity'] !== 0) {
            throw new CatalogValidationException('Images are locked by the listing status or reserved stock.');
        }
        ProductListingService::assertAuctionEditable($pdo, $productId);
        return $row['status'];
    }

    public function publicImage(int $imageId): ?array
    {
        $statement = $this->database->connect()->prepare(
            'SELECT pi.stored_name, pi.mime_type, pi.byte_size, p.id AS product_id, p.category_id FROM product_images pi '
            . 'INNER JOIN products p ON p.id = pi.product_id '
            . 'INNER JOIN users u ON u.id = p.seller_id INNER JOIN categories c ON c.id = p.category_id '
            . 'WHERE pi.id = :id AND p.status = "approved" AND u.status = "active" AND c.is_active = 1 '
            . 'AND EXISTS (SELECT 1 FROM user_roles sur INNER JOIN roles sr ON sr.id = sur.role_id WHERE sur.user_id = u.id AND sr.name = "seller") LIMIT 1'
        );
        $statement->execute(array(':id' => $imageId));
        $row = $statement->fetch();
        if (!is_array($row)) { return null; }
        try { MarketplaceAccess::category($this->database->connect(), (int)$row['category_id']); }
        catch (CatalogValidationException $exception) { return null; }
        return $this->readStoredImage($row);
    }

    public function sellerImage(int $sellerId, int $imageId): ?array
    {
        $pdo = $this->database->connect();
        ProductListingService::assertSeller($pdo, $sellerId);
        $statement = $pdo->prepare(
            'SELECT pi.stored_name, pi.mime_type, pi.byte_size FROM product_images pi '
            . 'INNER JOIN products p ON p.id = pi.product_id WHERE pi.id = :id AND p.seller_id = :seller LIMIT 1'
        );
        $statement->execute(array(':id' => $imageId, ':seller' => $sellerId));
        $row = $statement->fetch();
        return is_array($row) ? $this->readStoredImage($row) : null;
    }

    public function adminImage(int $adminId, int $imageId): ?array
    {
        $pdo = $this->database->connect();
        MarketplaceAccess::user($pdo, $adminId, ['admin'], false);
        $query = $pdo->prepare('SELECT pi.stored_name,pi.mime_type,pi.byte_size FROM product_images pi '
            . 'JOIN products p ON p.id=pi.product_id WHERE pi.id=? AND p.status IN ("draft","rejected","pending_review","approved")');
        $query->execute([$imageId]);
        $image = $query->fetch();
        return $image ? $this->readStoredImage($image) : null;
    }

    /** The moderation queue only shows pending listings from eligible sellers. */
    public function moderationImage(int $adminId, int $imageId): ?array
    {
        $pdo = $this->database->connect();
        CategoryService::assertAdmin($pdo, $adminId);
        $statement = $pdo->prepare(
            'SELECT pi.stored_name, pi.mime_type, pi.byte_size FROM product_images pi '
            . 'INNER JOIN products p ON p.id = pi.product_id INNER JOIN users u ON u.id = p.seller_id '
            . 'WHERE pi.id = :id AND p.status = "pending_review" AND u.status = "active" '
            . 'AND EXISTS (SELECT 1 FROM user_roles sur INNER JOIN roles sr ON sr.id = sur.role_id WHERE sur.user_id = u.id AND sr.name = "seller") LIMIT 1'
        );
        $statement->execute(array(':id' => $imageId));
        $row = $statement->fetch();
        return is_array($row) ? $this->readStoredImage($row) : null;
    }

    private function readStoredImage(array $row): ?array
    {
        $path = $this->safeStoredPath((string) $row['stored_name']);
        if (!is_file($path) || is_link($path)) { return null; }
        $size = filesize($path);
        if (!is_int($size) || $size !== (int) $row['byte_size'] || $size > 5000000) { return null; }
        try {
            $inspected = ProductImageValidator::inspect($path);
        } catch (RuntimeException $exception) {
            return null;
        }
        if ($inspected['mime_type'] !== $row['mime_type']) { return null; }
        $contents = file_get_contents($path);
        if (!is_string($contents)) { return null; }
        return array('contents' => $contents, 'mime_type' => $row['mime_type']);
    }

    public function sellerImages(int $sellerId, int $productId): array
    {
        $pdo = $this->database->connect();
        ProductListingService::assertSeller($pdo, $sellerId);
        $owner = $pdo->prepare('SELECT 1 FROM products WHERE id = :product AND seller_id = :seller LIMIT 1');
        $owner->execute(array(':product' => $productId, ':seller' => $sellerId));
        if ($owner->fetchColumn() === false) { throw new AuthorizationException('Listing access was denied.'); }
        return $this->metadata($pdo, $productId);
    }

    public function adminImages(int $adminId, int $productId): array
    {
        $pdo = $this->database->connect();
        MarketplaceAccess::user($pdo, $adminId, ['admin'], false);
        return $this->metadata($pdo, $productId);
    }

    private function metadata(PDO $pdo, int $productId): array
    {
        $statement = $pdo->prepare(
            'SELECT id, position, mime_type, byte_size, width, height FROM product_images '
            . 'WHERE product_id = :product ORDER BY position, id'
        );
        $statement->execute(array(':product' => $productId));
        return $statement->fetchAll();
    }

    private function ensurePrivateDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Image storage is unavailable.');
        }
        if (is_link($this->directory) || !is_writable($this->directory)) {
            throw new RuntimeException('Image storage is unavailable.');
        }
        $root = realpath($this->directory);
        if ($root === false || strpos($root, realpath(dirname($this->directory)) . DIRECTORY_SEPARATOR) !== 0) {
            throw new RuntimeException('Image storage path is unavailable.');
        }
    }

    private function safeStoredPath(string $fileName): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\.(?:jpg|png|webp)\z/', $fileName)) {
            throw new RuntimeException('Image storage metadata is invalid.');
        }
        $root = realpath($this->directory);
        if ($root === false) { throw new RuntimeException('Image storage is unavailable.'); }
        $path = $root . DIRECTORY_SEPARATOR . $fileName;
        if (is_link($path)) { throw new RuntimeException('Image storage metadata is invalid.'); }
        $resolved = realpath($path);
        if ($resolved !== false && dirname($resolved) !== $root) {
            throw new RuntimeException('Image storage metadata is invalid.');
        }
        return $path;
    }
}
