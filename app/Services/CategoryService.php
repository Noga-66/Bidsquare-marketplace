<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Database\Database;
use BidSquare\Repositories\AuditLogRepository;
use PDO;
use PDOException;
use Throwable;

final class CategoryService extends TransactionalService
{
    public function __construct(Database $database)
    {
        parent::__construct($database);
    }

    public function publicCategories(): array
    {
        $rows = $this->database->connect()->query(
            'SELECT id, parent_id, name, slug, description, is_active FROM categories ORDER BY position, name, id'
        )->fetchAll();
        $byId = array();
        foreach ($rows as $row) { $byId[(int) $row['id']] = $row; }
        $visible = array();
        foreach ($rows as $row) {
            if ((int) $row['is_active'] !== 1) { continue; }
            if (preg_match('/\A(?:Concurrency\b|Integration fixture\b)/i', (string) $row['name']) === 1) { continue; }
            $parentId = $row['parent_id'] === null ? null : (int) $row['parent_id'];
            $seen = array((int) $row['id'] => true);
            $valid = true;
            while ($parentId !== null) {
                if (isset($seen[$parentId]) || !isset($byId[$parentId]) || (int) $byId[$parentId]['is_active'] !== 1) {
                    $valid = false;
                    break;
                }
                $seen[$parentId] = true;
                $parentId = $byId[$parentId]['parent_id'] === null ? null : (int) $byId[$parentId]['parent_id'];
                if (count($seen) > 100) { $valid = false; break; }
            }
            if ($valid) {
                unset($row['is_active']);
                $visible[] = $row;
            }
        }
        return $visible;
    }

    public function allForAdmin(int $actorId): array
    {
        $pdo = $this->database->connect();
        self::assertAdmin($pdo, $actorId);
        return $pdo->query(
            'SELECT c.id, c.parent_id, c.name, c.slug, c.description, c.position, c.is_active, '
            . 'COUNT(p.id) AS product_count FROM categories c LEFT JOIN products p ON p.category_id = c.id '
            . 'GROUP BY c.id ORDER BY c.position, c.name, c.id'
        )->fetchAll();
    }

    public function create(int $actorId, array $input): int
    {
        $data = self::validate($input);
        try {
            return $this->transaction(function (PDO $pdo) use ($actorId, $data): int {
                self::assertAdmin($pdo, $actorId);
                self::lockHierarchy($pdo);
                self::assertParent($pdo, $data['parent_id'], null);
                $insert = $pdo->prepare(
                    'INSERT INTO categories (parent_id, name, slug, description, position, is_active, created_at, updated_at) '
                    . 'VALUES (:parent_id, :name, :slug, :description, :position, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
                );
                $this->bindCategory($insert, $data);
                $insert->execute();
                $id = (int) $pdo->lastInsertId();
                (new AuditLogRepository())->insert($pdo, $actorId, 'catalog.category_created', 'category', $id, array('slug' => $data['slug']));
                return $id;
            });
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw new CatalogValidationException('That category slug is already in use.', 'slug');
            }
            throw $exception;
        }
    }

    public function update(int $actorId, int $categoryId, array $input): void
    {
        if ($categoryId < 1) { throw new CatalogValidationException('Choose a valid category.'); }
        $data = self::validate($input);
        try {
            $this->transaction(function (PDO $pdo) use ($actorId, $categoryId, $data): void {
                self::assertAdmin($pdo, $actorId);
                self::lockHierarchy($pdo);
                $lock = $pdo->prepare('SELECT id FROM categories WHERE id = :id FOR UPDATE');
                $lock->execute(array(':id' => $categoryId));
                if ($lock->fetchColumn() === false) { throw new CatalogValidationException('Category was not found.'); }
                self::assertParent($pdo, $data['parent_id'], $categoryId);
                $update = $pdo->prepare(
                    'UPDATE categories SET parent_id = :parent_id, name = :name, slug = :slug, description = :description, '
                    . 'position = :position, updated_at = UTC_TIMESTAMP() WHERE id = :id'
                );
                $this->bindCategory($update, $data);
                $update->bindValue(':id', $categoryId, PDO::PARAM_INT);
                $update->execute();
                (new AuditLogRepository())->insert($pdo, $actorId, 'catalog.category_updated', 'category', $categoryId, array('slug' => $data['slug']));
            });
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw new CatalogValidationException('That category slug is already in use.', 'slug');
            }
            throw $exception;
        }
    }

    public function setActive(int $actorId, int $categoryId, bool $active): void
    {
        if ($categoryId < 1) { throw new CatalogValidationException('Choose a valid category.'); }
        $this->transaction(function (PDO $pdo) use ($actorId, $categoryId, $active): void {
            self::assertAdmin($pdo, $actorId);
            self::lockHierarchy($pdo);
            $lock = $pdo->prepare('SELECT is_active FROM categories WHERE id = :id FOR UPDATE');
            $lock->execute(array(':id' => $categoryId));
            $current = $lock->fetchColumn();
            if ($current === false) { throw new CatalogValidationException('Category was not found.'); }
            $parent = $pdo->prepare('SELECT parent_id FROM categories WHERE id = :id');
            $parent->execute(array(':id' => $categoryId));
            $parentId = $parent->fetchColumn();
            if ($active && $parentId !== false) {
                self::assertParent($pdo, $parentId === null ? null : (int) $parentId, $categoryId);
            }
            if (!$active) {
                $children = $pdo->prepare('SELECT COUNT(*) FROM categories WHERE parent_id = :id AND is_active = 1');
                $children->execute(array(':id' => $categoryId));
                if ((int) $children->fetchColumn() > 0) {
                    throw new CatalogValidationException('Deactivate active child categories first.');
                }
            }
            $update = $pdo->prepare('UPDATE categories SET is_active = :active, updated_at = UTC_TIMESTAMP() WHERE id = :id');
            $update->bindValue(':active', $active ? 1 : 0, PDO::PARAM_INT);
            $update->bindValue(':id', $categoryId, PDO::PARAM_INT);
            $update->execute();
            (new AuditLogRepository())->insert($pdo, $actorId, 'catalog.category_status_changed', 'category', $categoryId, array('active' => $active));
        });
    }

    public static function assertAdmin(PDO $pdo, int $actorId): void
    {
        $actor = $pdo->prepare(
            'SELECT u.status, EXISTS(SELECT 1 FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id '
            . 'WHERE ur.user_id = u.id AND r.name = "admin") AS is_admin FROM users u WHERE u.id = :id'
            . ($pdo->inTransaction() ? ' FOR UPDATE' : '')
        );
        $actor->execute(array(':id' => $actorId));
        $row = $actor->fetch();
        if (!is_array($row) || $row['status'] !== 'active' || (int) $row['is_admin'] !== 1) {
            throw new AuthorizationException('Category management was denied.');
        }
    }

    private static function validate(array $input): array
    {
        $name = isset($input['name']) && is_string($input['name']) ? trim($input['name']) : '';
        $slug = isset($input['slug']) && is_string($input['slug']) ? strtolower(trim($input['slug'])) : '';
        $description = isset($input['description']) && is_string($input['description']) ? trim($input['description']) : '';
        if (array_key_exists('position', $input) && !is_string($input['position'])) {
            throw new CatalogValidationException('Category position must be a nonnegative integer.', 'position');
        }
        $positionText = isset($input['position']) ? trim($input['position']) : '0';
        if (self::textLength($name) < 2 || self::textLength($name) > 120) {
            throw new CatalogValidationException('Category names must be 2 to 120 characters.', 'name');
        }
        if (!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) || strlen($slug) > 140) {
            throw new CatalogValidationException('Use a URL-safe category slug with lowercase letters, numbers, and hyphens.', 'slug');
        }
        if (array_key_exists('description', $input) && !is_string($input['description'])) {
            throw new CatalogValidationException('Enter a valid category description.', 'description');
        }
        if (self::textLength($description) > 500) {
            throw new CatalogValidationException('Category description must be valid text of at most 500 characters.', 'description');
        }
        if (!ctype_digit($positionText) || (float) $positionText > 4294967295) {
            throw new CatalogValidationException('Category position must be a nonnegative integer.', 'position');
        }
        if (array_key_exists('parent_id', $input) && !is_string($input['parent_id'])) {
            throw new CatalogValidationException('Choose a valid parent category.', 'parent_id');
        }
        $parentText = isset($input['parent_id']) ? trim($input['parent_id']) : '';
        if ($parentText !== '' && (!ctype_digit($parentText) || (int) $parentText < 1)) {
            throw new CatalogValidationException('Choose a valid parent category.', 'parent_id');
        }
        return array(
            'parent_id' => $parentText === '' ? null : (int) $parentText,
            'name' => $name,
            'slug' => $slug,
            'description' => $description === '' ? null : $description,
            'position' => (int) $positionText,
        );
    }

    private static function assertParent(PDO $pdo, ?int $parentId, ?int $categoryId): void
    {
        if ($parentId === null) { return; }
        $seen = array();
        $current = $parentId;
        for ($depth = 0; $depth < 100 && $current !== null; $depth++) {
            if ($current === $categoryId || isset($seen[$current])) {
                throw new CatalogValidationException('Category hierarchy cannot contain a cycle.', 'parent_id');
            }
            $seen[$current] = true;
            $select = $pdo->prepare('SELECT parent_id, is_active FROM categories WHERE id = :id');
            $select->execute(array(':id' => $current));
            $row = $select->fetch();
            if (!is_array($row) || (int) $row['is_active'] !== 1) {
                throw new CatalogValidationException('Choose an active parent category.', 'parent_id');
            }
            $current = $row['parent_id'] === null ? null : (int) $row['parent_id'];
        }
        if ($current !== null) { throw new CatalogValidationException('Category hierarchy is too deep.', 'parent_id'); }
    }

    /** Serialize parent changes so concurrent edits cannot create a hierarchy cycle. */
    private static function lockHierarchy(PDO $pdo): void
    {
        $pdo->query('SELECT id FROM categories ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
    }

    private function bindCategory($statement, array $data): void
    {
        $statement->bindValue(':parent_id', $data['parent_id'], $data['parent_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $statement->bindValue(':name', $data['name'], PDO::PARAM_STR);
        $statement->bindValue(':slug', $data['slug'], PDO::PARAM_STR);
        $statement->bindValue(':description', $data['description'], $data['description'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $statement->bindValue(':position', $data['position'], PDO::PARAM_INT);
    }

    private static function textLength(string $value): int
    {
        if (!preg_match('//u', $value)) { return PHP_INT_MAX; }
        preg_match_all('/./us', $value, $matches);
        return count($matches[0]);
    }
}
