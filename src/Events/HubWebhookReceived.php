<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Events;

use Qopli\SdkLaravel\Webhooks\HubWebhookEnvelope;

final class HubWebhookReceived
{
    public function __construct(
        public readonly HubWebhookEnvelope $envelope,
        public readonly ?string $eventId,
        public readonly ?string $requestId,
    ) {}
}
