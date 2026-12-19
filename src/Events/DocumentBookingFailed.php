<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Events;

use Qopli\SdkLaravel\Booking\BookingOutcome;

final class DocumentBookingFailed
{
    public function __construct(
        public readonly string $module,
        public readonly string $id,
        public readonly BookingOutcome $outcome,
        public readonly mixed $subject = null,
    ) {}
}
