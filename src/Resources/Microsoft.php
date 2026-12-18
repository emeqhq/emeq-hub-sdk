<?php

declare(strict_types=1);

namespace Emeq\HubSdk\Resources;

use Emeq\HubSdk\Exceptions\HubException;
use Emeq\HubSdk\Http\Request\Microsoft\SendMailRequest;

class Microsoft extends Resource
{
    /**
     * @param  array<string, mixed>  $message
     * @return string Hub's request id for the accepted send
     */
    public function sendMail(array $message, string $idempotencyKey, ?string $accountId = null): string
    {
        $response = $this->connector->send(new SendMailRequest(
            message: $message,
            accountId: $this->resolveAccountId($accountId),
            idempotencyKey: $idempotencyKey,
        ));

        $requestId = $this->json($response->json())['request_id'] ?? null;

        if (! is_string($requestId)) {
            throw new HubException(
                'Expected a request_id from Hub.',
                error: 'invalid_response',
                category: 'PROVIDER_ERROR',
            );
        }

        return $requestId;
    }
}
