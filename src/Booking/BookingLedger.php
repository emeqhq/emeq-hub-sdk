<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Booking;

use Illuminate\Support\Collection;
use Qopli\SdkLaravel\Contracts\ResolvesAccountId;

class BookingLedger
{
    public function __construct(private readonly ResolvesAccountId $account) {}

    public function for(string $externalId): ?HubDocument
    {
        return $this->forExternalIds([$externalId])->get($externalId);
    }

    /**
     * @param  list<string>  $externalIds
     * @return Collection<string, HubDocument>
     */
    public function forExternalIds(array $externalIds): Collection
    {
        if ($externalIds === []) {
            return new Collection;
        }

        return HubDocument::forExternalIds($externalIds, $this->account->accountId());
    }
}
