<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Database\Database;
use BidSquare\Repositories\AuditLogRepository;
use BidSquare\Repositories\MarketplaceRepository as Store;
use PDO;
use RuntimeException;

final class RoleAssignmentService extends TransactionalService
{
    public function __construct(Database $database)
    {
        parent::__construct($database);
    }

    public function assign(int $actorUserId, int $targetUserId, string $roleName): bool
    {
        if ($actorUserId < 1 || $targetUserId < 1 || !$this->validRole($roleName)) {
            throw new AuthorizationException('Role assignment was denied.');
        }
        return $this->transaction(function (PDO $pdo) use ($actorUserId, $targetUserId, $roleName): bool {
            if ($roleName === 'admin') {
                // Serialize administrator membership changes before taking user locks.
                $this->lockAdminRoleForMutation($pdo);
            }
            $actor = $pdo->prepare('SELECT status FROM users WHERE id = :id FOR UPDATE');
            $actor->execute(array(':id' => $actorUserId));
            if ($actor->fetchColumn() !== 'active' || !$this->hasRole($pdo, $actorUserId, 'admin')) {
                throw new AuthorizationException('Role assignment was denied.');
            }
            $this->assignWithinTransaction($pdo, $actorUserId, $targetUserId, $roleName);
            return true;
        });
    }

    public function revoke(int $actorUserId, int $targetUserId, string $roleName): bool
    {
        if ($actorUserId < 1 || $targetUserId < 1 || !$this->validRole($roleName)) {
            throw new AuthorizationException('Role assignment was denied.');
        }
        return $this->transaction(function (PDO $pdo) use ($actorUserId, $targetUserId, $roleName): bool {
            if ($roleName === 'admin') {
                // Serialize administrator membership changes before taking user locks.
                $this->lockAdminRoleForMutation($pdo);
            }
            $actor = $pdo->prepare('SELECT status FROM users WHERE id = :id FOR UPDATE');
            $actor->execute(array(':id' => $actorUserId));
            if ($actor->fetchColumn() !== 'active' || !$this->hasRole($pdo, $actorUserId, 'admin')) {
                throw new AuthorizationException('Role assignment was denied.');
            }
            $target = $pdo->prepare('SELECT status FROM users WHERE id = :id FOR UPDATE');
            $target->execute(array(':id' => $targetUserId));
            if ($target->fetchColumn() !== 'active') {
                throw new AuthorizationException('Role assignment was denied.');
            }
            $role = $pdo->prepare('SELECT id FROM roles WHERE name = :name LIMIT 1');
            $role->execute(array(':name' => $roleName));
            $roleId = $role->fetchColumn();
            if ($roleId === false) {
                throw new AuthorizationException('Role assignment was denied.');
            }
            if ($roleName === 'admin') {
                $count = (int) $pdo->query(
                    'SELECT COUNT(*) FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id INNER JOIN users u ON u.id = ur.user_id WHERE r.name = "admin" AND u.status = "active"'
                )->fetchColumn();
                if ($count <= 1) {
                    throw new AuthorizationException('The final administrator role cannot be revoked.');
                }
            }
            $delete = $pdo->prepare('DELETE FROM user_roles WHERE user_id = :user AND role_id = :role');
            $delete->execute(array(':user' => $targetUserId, ':role' => (int) $roleId));
            if ($delete->rowCount() === 1) {
                $this->invalidateUserSessions($pdo, $targetUserId);
                if ($roleName === 'seller') {
                    $this->suspendSellerListings($pdo, $actorUserId, $targetUserId);
                }
                (new AuditLogRepository())->insert(
                    $pdo,
                    $actorUserId,
                    'auth.role_revoked',
                    'user',
                    $targetUserId,
                    array('role' => $roleName)
                );
            }
            return true;
        });
    }

    /** First-admin provisioning is CLI-only and succeeds only when no admin role is assigned. */
    public function bootstrapFirstAdministrator(int $targetUserId): void
    {
        if ($targetUserId < 1) {
            throw new RuntimeException('Administrator provisioning was denied.');
        }
        $this->transaction(function (PDO $pdo) use ($targetUserId): void {
            // Serialize first-admin provisioning on the seeded admin role row.
            $adminRole = $pdo->prepare('SELECT id FROM roles WHERE name = "admin" FOR UPDATE');
            $adminRole->execute();
            if ($adminRole->fetchColumn() === false) {
                throw new RuntimeException('Administrator role is unavailable.');
            }
            $count = (int) $pdo->query(
                'SELECT COUNT(*) FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id WHERE r.name = "admin"'
            )->fetchColumn();
            if ($count !== 0) {
                throw new RuntimeException('An administrator is already assigned.');
            }
            $this->assignWithinTransaction($pdo, null, $targetUserId, 'admin');
        });
    }

    private function assignWithinTransaction(PDO $pdo, ?int $actorUserId, int $targetUserId, string $roleName): void
    {
        $target = $pdo->prepare('SELECT status FROM users WHERE id = :id FOR UPDATE');
        $target->execute(array(':id' => $targetUserId));
        if ($target->fetchColumn() !== 'active') {
            throw new AuthorizationException('Role assignment was denied.');
        }
        $role = $pdo->prepare('SELECT id FROM roles WHERE name = :name LIMIT 1');
        $role->execute(array(':name' => $roleName));
        $roleId = $role->fetchColumn();
        if ($roleId === false) {
            throw new AuthorizationException('Role assignment was denied.');
        }
        $insert = $pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role_id, created_at) VALUES (:user, :role, UTC_TIMESTAMP())');
        $insert->execute(array(':user' => $targetUserId, ':role' => (int) $roleId));
        if ($insert->rowCount() === 1) {
            $this->invalidateUserSessions($pdo, $targetUserId);
            (new AuditLogRepository())->insert(
                $pdo,
                $actorUserId,
                $actorUserId === null ? 'auth.first_admin_bootstrapped' : 'auth.role_assigned',
                'user',
                $targetUserId,
                array('role' => $roleName)
            );
        }
    }

    private function invalidateUserSessions(PDO $pdo, int $userId): void
    {
        $update = $pdo->prepare('UPDATE users SET auth_version = auth_version + 1, updated_at = UTC_TIMESTAMP() WHERE id = :id');
        $update->execute(array(':id' => $userId));
    }

    private function suspendSellerListings(PDO $pdo, int $actorUserId, int $sellerId): void
    {
        $auctions = Store::all($pdo,
            'SELECT a.id FROM auctions a INNER JOIN products p ON p.id = a.product_id '
            . 'WHERE p.seller_id = ? AND a.status IN ("scheduled", "active") ORDER BY a.id FOR UPDATE',
            array($sellerId));
        foreach ($auctions as $auction) {
            $auctionId = (int) $auction['id'];
            Store::statement($pdo,
                'UPDATE auctions SET status = "cancelled", finalized_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?',
                array($auctionId));
            // A bid may have committed while the auction lock was pending; use a current read.
            $bidders = Store::all($pdo, 'SELECT DISTINCT bidder_id FROM bids WHERE auction_id = ? LOCK IN SHARE MODE', array($auctionId));
            foreach ($bidders as $bidder) {
                MarketplaceAccess::notify($pdo, (int) $bidder['bidder_id'], 'auction_cancelled', array('auction_id' => $auctionId));
            }
            (new AuditLogRepository())->insert($pdo, $actorUserId, 'auction.cancelled', 'auction', $auctionId,
                array('reason' => 'seller_role_revoked'));
        }
        Store::statement($pdo,
            'UPDATE products SET status = "suspended", updated_at = UTC_TIMESTAMP() '
            . 'WHERE seller_id = ? AND status IN ("approved", "pending_review")', array($sellerId));
    }

    private function lockAdminRoleForMutation(PDO $pdo): void
    {
        $statement = $pdo->prepare('SELECT id FROM roles WHERE name = "admin" FOR UPDATE');
        $statement->execute();
        if ($statement->fetchColumn() === false) {
            throw new AuthorizationException('Role assignment was denied.');
        }
    }

    private function hasRole(PDO $pdo, int $userId, string $roleName): bool
    {
        $statement = $pdo->prepare(
            'SELECT 1 FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id '
            . 'WHERE ur.user_id = :user AND r.name = :role LIMIT 1'
        );
        $statement->execute(array(':user' => $userId, ':role' => $roleName));
        return $statement->fetchColumn() !== false;
    }

    private function validRole(string $roleName): bool
    {
        return in_array($roleName, array('buyer', 'seller', 'support', 'admin'), true);
    }
}
