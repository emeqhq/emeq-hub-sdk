<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Http\Request\Identity;

use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;

class ExchangeIdentityCodeRequest extends Request implements HasBody
{
    use HasJsonBody;

    protected Method $method = Method::POST;

    public function __construct(
        private readonly string $code,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/identity/exchange';
    }

    /** @return array<string, mixed> */
    protected function defaultBody(): array
    {
        return ['code' => $this->code];
    }
}
