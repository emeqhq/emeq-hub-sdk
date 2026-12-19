<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Resources;

use Qopli\SdkLaravel\Http\Request\Mail\SendMailRequest;

class Mail extends Resource
{
    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    public function send(array $message, string $idempotencyKey, ?string $accountId = null): array
    {
        $response = $this->connector->send(new SendMailRequest(
            message: $message,
            accountId: $this->resolveAccountId($accountId),
            idempotencyKey: $idempotencyKey,
        ));

        return $this->json($response->json());
    }
}
