<?php
declare(strict_types=1);

namespace BidSquare\Repositories;

use PDO;

final class AuditLogRepository
{
    public function insert(PDO $pdo, ?int $actorUserId, string $action, string $entityType, ?int $entityId, array $metadata): void
    {
        $json = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new \RuntimeException('Audit metadata could not be encoded.');
        }
        $statement = $pdo->prepare(
            'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, metadata_json, created_at) '
            . 'VALUES (:actor, :action, :entity_type, :entity_id, :metadata, UTC_TIMESTAMP())'
        );
        $statement->bindValue(':actor', $actorUserId, $actorUserId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $statement->bindValue(':action', $action, PDO::PARAM_STR);
        $statement->bindValue(':entity_type', $entityType, PDO::PARAM_STR);
        $statement->bindValue(':entity_id', $entityId, $entityId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $statement->bindValue(':metadata', $json, PDO::PARAM_STR);
        $statement->execute();
    }
}
