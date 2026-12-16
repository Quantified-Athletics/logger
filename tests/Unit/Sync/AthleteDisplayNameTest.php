<?php

namespace Tests\Unit\Sync;

use App\Sync\AthleteDisplayName;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * #186 S1, N3: one name rule for an athlete. The signed-in user's name; else the reported first name marked
 * "(not signed in)"; else "Anonymous athlete". Prism's feed takes the first two rules and null for the third.
 */
class AthleteDisplayNameTest extends TestCase
{
    #[Test]
    public function the_signed_in_users_name_wins_over_a_reported_name(): void
    {
        $this->assertSame('Sam Athlete', AthleteDisplayName::of('Sam Athlete', 'Sammy'));
        $this->assertSame('Sam Athlete', AthleteDisplayName::plain('Sam Athlete', 'Sammy'));
        $this->assertTrue(AthleteDisplayName::signedIn('Sam Athlete'));
    }

    #[Test]
    public function a_signed_out_athlete_with_a_reported_name_is_marked_not_signed_in(): void
    {
        $this->assertSame('Sam (not signed in)', AthleteDisplayName::of(null, 'Sam'));
        $this->assertSame('Sam', AthleteDisplayName::plain(null, 'Sam'), 'Prism shows the mark as its own icon');
        $this->assertFalse(AthleteDisplayName::signedIn(null));
    }

    #[Test]
    public function the_reported_name_is_trimmed(): void
    {
        $this->assertSame('Sam (not signed in)', AthleteDisplayName::of(null, '  Sam  '));
    }

    #[Test]
    public function neither_name_is_an_anonymous_athlete_and_null_for_the_feed(): void
    {
        $this->assertSame('Anonymous athlete', AthleteDisplayName::of(null, null));
        $this->assertNull(AthleteDisplayName::plain(null, null));
    }

    #[Test]
    public function blank_names_count_as_none(): void
    {
        $this->assertSame('Anonymous athlete', AthleteDisplayName::of('  ', ''));
        $this->assertNull(AthleteDisplayName::plain('', '   '));
        $this->assertFalse(AthleteDisplayName::signedIn('  '));
        $this->assertSame('Sam (not signed in)', AthleteDisplayName::of(' ', 'Sam'));
    }
}
