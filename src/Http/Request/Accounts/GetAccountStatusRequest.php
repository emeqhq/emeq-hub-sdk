<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Http\Request\Accounts;

use Qopli\SdkLaravel\Http\Concerns\HasAccountIdHeader;
use Saloon\Enums\Method;
use Saloon\Http\Request;

class GetAccountStatusRequest extends Request
{
    use HasAccountIdHeader;

    protected Method $method = Method::GET;

    public function __construct(
        private readonly string $externalId,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/account';
    }

    /** @return array<string, string> */
    protected function defaultHeaders(): array
    {
        return $this->accountIdHeaders($this->externalId);
    }
}
