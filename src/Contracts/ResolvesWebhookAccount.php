<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Contracts;

interface ResolvesWebhookAccount
{
    public function prepare(string $accountId): bool;
}
