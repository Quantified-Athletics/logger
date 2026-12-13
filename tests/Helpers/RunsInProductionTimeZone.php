<?php

namespace Tests\Helpers;

/**
 * Production runs on `APP_TIMEZONE=America/Los_Angeles` while `phpunit.xml` forces UTC (#176). A test that
 * uses this trait runs in production's time zone, and PHP's default time zone is put back afterwards.
 */
trait RunsInProductionTimeZone
{
    private string $timeZoneBeforeProductionTimeZone;

    protected function setUpRunsInProductionTimeZone(): void
    {
        $this->timeZoneBeforeProductionTimeZone = date_default_timezone_get();

        config(['app.timezone' => 'America/Los_Angeles']);
        date_default_timezone_set('America/Los_Angeles');
    }

    protected function tearDownRunsInProductionTimeZone(): void
    {
        date_default_timezone_set($this->timeZoneBeforeProductionTimeZone);
    }
}
