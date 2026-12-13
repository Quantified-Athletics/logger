<?php

namespace Tests\Unit\Sync;

use App\Sync\DeviceTime;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\RunsInProductionTimeZone;
use Tests\TestCase;

/**
 * S1 (#176): a device's ISO 8601 instant becomes the same instant in the app time zone, so its digits match
 * every other time Logger stores. These run in production's time zone (Los Angeles).
 */
class DeviceTimeTest extends TestCase
{
    use RunsInProductionTimeZone;

    #[Test]
    public function a_december_utc_instant_reads_in_pacific_standard_time(): void
    {
        $time = DeviceTime::parse('2026-12-13T03:54:23.777Z');

        $this->assertSame('2026-12-12 19:54:23.777', $time->format('Y-m-d H:i:s.v'));
        $this->assertSame('-08:00', $time->format('P'));
        $this->assertSame('America/Los_Angeles', $time->getTimezone()->getName());
    }

    #[Test]
    public function a_july_utc_instant_reads_in_pacific_daylight_time(): void
    {
        $time = DeviceTime::parse('2026-07-13T03:54:23.000Z');

        $this->assertSame('2026-07-12 20:54:23', $time->format('Y-m-d H:i:s'));
        $this->assertSame('-07:00', $time->format('P'));
    }

    #[Test]
    public function the_instant_never_moves(): void
    {
        $time = DeviceTime::parse('2026-12-13T03:54:23.777Z');

        $this->assertSame(1797134063, $time->getTimestamp());
        $this->assertSame('2026-12-13T03:54:23.777Z', $time->copy()->utc()->format('Y-m-d\TH:i:s.v\Z'));
    }

    #[Test]
    public function an_instant_with_its_own_offset_keeps_its_instant(): void
    {
        $time = DeviceTime::parse('2026-12-12T22:54:23.500+03:00');

        $this->assertSame('2026-12-12 11:54:23.500', $time->format('Y-m-d H:i:s.v'));
        $this->assertSame('-08:00', $time->format('P'));
    }

    #[Test]
    public function a_logger_cursor_with_its_offset_reads_back_unchanged(): void
    {
        $cursor = '2026-12-12T19:54:23-08:00';

        $this->assertSame($cursor, DeviceTime::parse($cursor)->toIso8601String());
    }

    #[Test]
    public function milliseconds_are_kept(): void
    {
        $this->assertSame(777, DeviceTime::parse('2026-12-13T03:54:23.777Z')->millisecond);
    }

    #[Test]
    public function an_instant_already_parsed_moves_to_the_app_time_zone_without_changing_the_original(): void
    {
        $parsed = CarbonImmutable::parse('2026-12-12T18:04:11.532Z')->utc();

        $time = DeviceTime::parse($parsed);

        $this->assertSame('2026-12-12 10:04:11.532', $time->format('Y-m-d H:i:s.v'));
        $this->assertSame($parsed->getTimestamp(), $time->getTimestamp());
        $this->assertSame('UTC', $parsed->getTimezone()->getName());
    }
}
