<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Repositories\MarketplaceRepository as Store;
use PDO;

final class MarketplaceAccess
{
    public static function user(PDO $pdo, int $id, array $roles = array(), bool $lock = true): array
    {
        $user = Store::one($pdo, 'SELECT id, status FROM users WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), array($id));
        if ($user === null || $user['status'] !== 'active') {
            throw new AuthorizationException('Active account access is required.');
        }
        if ($pdo->inTransaction()) {
            // A row-lock wait can outlive this transaction's original repeatable-read snapshot.
            // Read current memberships without locking the shared administrator-role mutex.
            $roleIds = array_map('intval', array_column(Store::all($pdo,
                'SELECT role_id FROM user_roles WHERE user_id = ? LOCK IN SHARE MODE', array($id)), 'role_id'));
            $user['roles'] = $roleIds ? array_column(Store::all($pdo,
                'SELECT name FROM roles WHERE id IN (' . implode(',', $roleIds) . ')'), 'name') : array();
        } else {
            $user['roles'] = array_column(Store::all($pdo,
                'SELECT r.name FROM roles r INNER JOIN user_roles ur ON ur.role_id = r.id WHERE ur.user_id = ?', array($id)), 'name');
        }
        if ($roles && !array_intersect($roles, $user['roles'])) {
            throw new AuthorizationException('You do not have permission for this action.');
        }
        return $user;
    }

    public static function text(array $input, string $key, int $min, int $max): string
    {
        $text = isset($input[$key]) && is_string($input[$key]) ? trim($input[$key]) : '';
        if (!preg_match('//u', $text)) { throw new CatalogValidationException('Enter valid text for ' . $key . '.'); }
        $length = preg_match_all('/./us', $text);
        if ($length < $min || $length > $max) {
            throw new CatalogValidationException(ucfirst(str_replace('_', ' ', $key)) . ' must have ' . $min . ' to ' . $max . ' characters.');
        }
        return $text;
    }

    public static function notify(PDO $pdo, int $userId, string $type, array $payload): void
    {
        Store::statement($pdo, 'INSERT INTO notifications (user_id, type, payload, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())',
            array($userId, $type, json_encode($payload, JSON_THROW_ON_ERROR)));
    }

    public static function category(PDO $pdo, int $id): void
    {
        $seen = array();
        while ($id > 0) {
            if (isset($seen[$id])) { throw new CatalogValidationException('Category is unavailable.'); }
            $seen[$id] = true;
            $row = Store::one($pdo, 'SELECT parent_id, is_active FROM categories WHERE id = ?' . ($pdo->inTransaction() ? ' LOCK IN SHARE MODE' : ''), array($id));
            if ($row === null || (int) $row['is_active'] !== 1) { throw new CatalogValidationException('Category is unavailable.'); }
            $id = (int) $row['parent_id'];
        }
    }
}
