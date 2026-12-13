<?php

namespace App\Sync;

use Illuminate\Support\Carbon;

/**
 * A time a device sends (#176): an ISO 8601 instant, read as the same instant in the app time zone. Laravel
 * stores a Carbon's wall-clock digits and reads them back in the app time zone, so only a time in that zone
 * stores digits that match every time Logger makes itself (`now()`, `created_at`).
 */
final class DeviceTime
{
    public static function parse(string $value): Carbon
    {
        return Carbon::parse($value)->setTimezone(config('app.timezone'));
    }
}
