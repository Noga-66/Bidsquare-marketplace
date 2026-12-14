<?php
declare(strict_types=1);

namespace BidSquare\Repositories;

use PDO;

/** Small persistence primitive shared by transactional marketplace services. */
final class MarketplaceRepository
{
    public static function statement(PDO $pdo, string $sql, array $parameters = array()): \PDOStatement
    {
        $statement = $pdo->prepare($sql);
        foreach ($parameters as $key => $value) {
            $statement->bindValue(is_int($key) ? $key + 1 : $key, $value,
                $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR));
        }
        $statement->execute();
        return $statement;
    }

    public static function one(PDO $pdo, string $sql, array $parameters = array()): ?array
    {
        $row = self::statement($pdo, $sql, $parameters)->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function all(PDO $pdo, string $sql, array $parameters = array()): array
    {
        return self::statement($pdo, $sql, $parameters)->fetchAll(PDO::FETCH_ASSOC);
    }
}
