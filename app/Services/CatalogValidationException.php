<?php
declare(strict_types=1);

namespace BidSquare\Services;

use RuntimeException;

final class CatalogValidationException extends RuntimeException
{
    private $field;

    public function __construct(string $message, string $field = '')
    {
        parent::__construct($message);
        $this->field = $field;
    }

    public function field(): string
    {
        return $this->field;
    }
}
