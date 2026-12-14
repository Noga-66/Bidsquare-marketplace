<?php
declare(strict_types=1);

namespace BidSquare\Http;

use RuntimeException;

final class RequestBodyTooLargeException extends RuntimeException
{
    private $requestId;

    public function __construct(string $requestId)
    {
        parent::__construct('Request body exceeds the configured size limit.');
        $this->requestId = $requestId;
    }

    public function requestId(): string
    {
        return $this->requestId;
    }
}
