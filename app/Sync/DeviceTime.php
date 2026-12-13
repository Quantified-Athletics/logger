<?php

namespace App\Sync;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * A time a device sends (#176): an ISO 8601 instant, read as the same instant in the app time zone. Laravel
 * stores a Carbon's wall-clock digits and reads them back in the app time zone, so only a time in that zone
 * stores digits that match every time Logger makes itself (`now()`, `created_at`).
 */
final class DeviceTime
{
    /**
     * An instant already parsed (a `CarbonImmutable` in UTC, say) is moved to the app time zone the same way.
     */
    public static function parse(string|DateTimeInterface $value): Carbon
    {
        return Carbon::parse($value)->setTimezone(config('app.timezone'));
    }
}
