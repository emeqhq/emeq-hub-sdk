<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Exceptions;

use Throwable;

class UnsupportedCapability extends ValidationException
{
    /**
     * @param  array<string, list<string>>  $validationErrors
     * @param  list<string>  $unsupportedCapabilities
     * @param  list<string>  $allowedCapabilities
     */
    public function __construct(
        string $message,
        string $error = 'unsupported_capability',
        string $category = 'UNKNOWN_ERROR',
        ?string $requestId = null,
        ?int $status = null,
        ?Throwable $previous = null,
        ?int $retryAfter = null,
        ?bool $retryable = null,
        array $validationErrors = [],
        public readonly array $unsupportedCapabilities = [],
        public readonly array $allowedCapabilities = [],
    ) {
        parent::__construct($message, $error, $category, $requestId, $status, $previous, $retryAfter, $retryable, $validationErrors);
    }
}
