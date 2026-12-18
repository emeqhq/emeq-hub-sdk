<?php

declare(strict_types=1);

namespace Emeq\HubSdk\Http\Request\Microsoft;

use Emeq\HubSdk\Http\Concerns\HasAccountIdHeader;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;

class SendMailRequest extends Request implements HasBody
{
    use HasAccountIdHeader;
    use HasJsonBody;

    protected Method $method = Method::POST;

    /** @param  array<string, mixed>  $message */
    public function __construct(
        private readonly array $message,
        private readonly string $accountId,
        private readonly string $idempotencyKey,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/microsoft/mail/send';
    }

    /** @return array<string, string> */
    protected function defaultHeaders(): array
    {
        return [
            ...$this->accountIdHeaders($this->accountId),
            'Idempotency-Key' => $this->idempotencyKey,
        ];
    }

    /** @return array<string, mixed> */
    protected function defaultBody(): array
    {
        return $this->message;
    }
}
