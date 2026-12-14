<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\AuditLogRepository;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Support\EgyptianDeliverySchedule;
use PDO;

final class DeliveryScheduleService extends TransactionalService
{
    private $config;

    public function __construct(Database $database, AppConfig $config)
    {
        parent::__construct($database);
        $this->config = $config;
    }

    /** Read-only observation. Apply rechecks the administrator and every current row under locks. */
    public function plan(int $actorId): array
    {
        $this->assertLocalTarget();
        $pdo = $this->database->connect();
        MarketplaceAccess::user($pdo, $actorId, array('admin'), false);
        $regions = array();
        foreach (EgyptianDeliverySchedule::rates() as $name => $fee) {
            $existing = Store::one($pdo, 'SELECT id,name,fee,is_active FROM delivery_regions WHERE name=?', array($name));
            $regions[] = self::plannedRegion($name, $fee, $existing);
        }
        return array('mode' => 'plan', 'schedule' => EgyptianDeliverySchedule::ID, 'currency' => 'EGP',
            'actor_id' => $actorId, 'region_count' => count($regions), 'regions' => $regions);
    }

    /** Atomically updates only the 27 approved governorate names; order snapshots are never touched. */
    public function apply(int $actorId): array
    {
        $this->assertLocalTarget();
        $pdo = $this->database->connect();
        $lockName = 'bidsquare:delivery:' . substr(hash('sha256', strtolower($this->config->databaseName())), 0, 40);
        $acquire = Store::statement($pdo, 'SELECT GET_LOCK(?,0)', array($lockName));
        if ((string) $acquire->fetchColumn() !== '1') {
            throw new CatalogValidationException('Delivery configuration is busy. Review and retry later.');
        }
        try {
            return $this->transaction(function (PDO $pdo) use ($actorId): array {
                // Shares the administrator-membership lock used by role/status changes.
                Store::one($pdo, 'SELECT id FROM roles WHERE name="admin" FOR UPDATE');
                MarketplaceAccess::user($pdo, $actorId, array('admin'));
                $counts = array('inserted' => 0, 'updated' => 0, 'unchanged' => 0);
                foreach (EgyptianDeliverySchedule::rates() as $name => $fee) {
                    $existing = Store::one($pdo, 'SELECT id,name,fee,is_active FROM delivery_regions WHERE name=? FOR UPDATE', array($name));
                    $planned = self::plannedRegion($name, $fee, $existing);
                    if ($planned['action'] === 'conflict') {
                        throw new CatalogValidationException('A delivery region uses a collating but differently spelled name. Review the plan before applying.');
                    }
                    if ($planned['action'] === 'unchanged') {
                        $counts['unchanged']++;
                        continue;
                    }
                    if ($existing === null) {
                        Store::statement($pdo, 'INSERT INTO delivery_regions (name,fee,is_active,updated_at) VALUES (?,?,1,UTC_TIMESTAMP())', array($name, $fee));
                        $regionId = (int) $pdo->lastInsertId();
                        $counts['inserted']++;
                    } else {
                        $regionId = (int) $existing['id'];
                        Store::statement($pdo, 'UPDATE delivery_regions SET fee=?,is_active=1,updated_at=UTC_TIMESTAMP() WHERE id=?', array($fee, $regionId));
                        $counts['updated']++;
                    }
                    (new AuditLogRepository())->insert($pdo, $actorId, 'delivery.region_updated', 'delivery_region', $regionId,
                        array('schedule' => EgyptianDeliverySchedule::ID, 'name' => $name, 'currency' => 'EGP',
                            'before' => $existing, 'fee' => $fee, 'active' => 1));
                }
                return array('mode' => 'applied', 'schedule' => EgyptianDeliverySchedule::ID,
                    'currency' => 'EGP', 'actor_id' => $actorId, 'region_count' => 27, 'counts' => $counts);
            });
        } finally {
            $release = Store::statement($pdo, 'SELECT RELEASE_LOCK(?)', array($lockName));
            if ((string) $release->fetchColumn() !== '1') {
                throw new \RuntimeException('Delivery configuration lock cleanup failed.');
            }
        }
    }

    private function assertLocalTarget(): void
    {
        if (!in_array($this->config->environment(), array('local', 'test'), true)
            || $this->config->databaseName() !== 'bidsquare_test'
            || !in_array(strtolower($this->config->databaseHost()), array('127.0.0.1', 'localhost', '::1'), true)) {
            throw new AuthorizationException('This trial delivery schedule is restricted to the local/test bidsquare_test database.');
        }
        if ($this->database->connect()->query('SELECT DATABASE()')->fetchColumn() !== 'bidsquare_test') {
            throw new AuthorizationException('The active database is not the dedicated delivery-schedule target.');
        }
    }

    private static function plannedRegion(string $name, string $fee, ?array $existing): array
    {
        if ($existing === null) { $action = 'insert'; }
        elseif ($existing['name'] !== $name) { $action = 'conflict'; }
        elseif ((string) $existing['fee'] === $fee && (int) $existing['is_active'] === 1) { $action = 'unchanged'; }
        else { $action = 'update'; }
        return array('name' => $name, 'fee' => $fee, 'is_active' => 1, 'action' => $action, 'existing' => $existing);
    }
}
