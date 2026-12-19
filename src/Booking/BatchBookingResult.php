<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Booking;

final class BatchBookingResult
{
    public function __construct(
        public readonly string $module,
        public readonly string $id,
        public readonly BookingOutcome $outcome,
    ) {}
}
