<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Tests\Doubles;

use Qopli\SdkLaravel\Contracts\ResolvesAccountId;

final class FixedAccountId implements ResolvesAccountId
{
    public function __construct(private string $accountId = 'tenant-1') {}

    public function accountId(): string
    {
        return $this->accountId;
    }

    public function displayName(): ?string
    {
        return 'Tenant One';
    }
}
