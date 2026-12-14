<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Config\AppConfig;

/** No real payment provider is integrated. Simulation is limited to local/test. */
final class PaymentAvailability
{
    public const UNAVAILABLE_MESSAGE = 'Online payments, checkout and bidding are currently unavailable. Please check back later.';

    private $simulationEnabled;

    public function __construct(AppConfig $config)
    {
        $this->simulationEnabled = in_array($config->environment(), array('local', 'test'), true);
    }

    public function simulationEnabled(): bool { return $this->simulationEnabled; }

    public function assertAvailable(): void
    {
        if (!$this->simulationEnabled) {
            throw new CatalogValidationException(self::UNAVAILABLE_MESSAGE);
        }
    }
}
