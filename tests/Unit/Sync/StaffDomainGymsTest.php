<?php

namespace Tests\Unit\Sync;

use App\Sync\StaffDomainGyms;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * S1 (#150): an e-mail address's domain, lower-cased and trimmed, picks the staff gym from
 * `prism_access.staff_domains`. Anything else has no gym.
 */
class StaffDomainGymsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['prism_access.staff_domains' => [
            'staff-one.example.test' => 'flagship',
            'staff-two.example.test' => 'the-cove',
        ]]);
    }

    #[Test]
    public function a_staff_domain_gives_its_gym(): void
    {
        $this->assertSame('flagship', StaffDomainGyms::gymFor('coach@staff-one.example.test'));
        $this->assertSame('the-cove', StaffDomainGyms::gymFor('coach@staff-two.example.test'));
    }

    #[Test]
    public function the_address_is_trimmed_and_compared_without_case(): void
    {
        $this->assertSame('flagship', StaffDomainGyms::gymFor('  Coach@STAFF-One.Example.Test '));
    }

    #[Test]
    public function another_domain_has_no_gym(): void
    {
        $this->assertNull(StaffDomainGyms::gymFor('athlete@other.example.test'));
        $this->assertNull(StaffDomainGyms::gymFor('coach@sub.staff-one.example.test'));
        $this->assertNull(StaffDomainGyms::gymFor('staff-one.example.test@other.example.test'));
    }

    #[Test]
    public function an_empty_or_malformed_address_has_no_gym(): void
    {
        $this->assertNull(StaffDomainGyms::gymFor(null));
        $this->assertNull(StaffDomainGyms::gymFor(''));
        $this->assertNull(StaffDomainGyms::gymFor('staff-one.example.test'));
        $this->assertNull(StaffDomainGyms::gymFor('coach@'));
    }

    #[Test]
    public function the_shipped_config_maps_the_two_staff_domains(): void
    {
        $shipped = require base_path('config/prism_access.php');

        $this->assertSame(
            ['trainflagship.com' => 'flagship', 'thecovefit.com' => 'the-cove'],
            $shipped['staff_domains'],
        );
    }
}
