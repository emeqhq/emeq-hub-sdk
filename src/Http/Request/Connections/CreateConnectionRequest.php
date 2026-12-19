<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Http\Request\Connections;

use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;

class CreateConnectionRequest extends Request implements HasBody
{
    use HasJsonBody;

    protected Method $method = Method::POST;

    public function __construct(
        private readonly string|int $accountId,
        private readonly string $provider,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/connections';
    }

    /** @return array<string, mixed> */
    protected function defaultBody(): array
    {
        return [
            'account_id' => $this->accountId,
            'provider' => $this->provider,
        ];
    }
}
