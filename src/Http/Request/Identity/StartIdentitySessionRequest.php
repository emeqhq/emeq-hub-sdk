<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Http\Request\Identity;

use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;

class StartIdentitySessionRequest extends Request implements HasBody
{
    use HasJsonBody;

    protected Method $method = Method::POST;

    public function __construct(
        private readonly string $provider,
        private readonly string $returnUrl,
        private readonly string $state,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/identity/'.rawurlencode($this->provider).'/sessions';
    }

    /** @return array<string, mixed> */
    protected function defaultBody(): array
    {
        return [
            'return_url' => $this->returnUrl,
            'state' => $this->state,
        ];
    }
}
