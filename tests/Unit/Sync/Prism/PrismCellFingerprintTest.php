<?php

namespace Tests\Unit\Sync\Prism;

use App\Sync\PrismCellFingerprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * #174 S1: a day's fingerprint is FNV-1a 64-bit over its UTF-8 bytes with trailing spaces, tabs, `\r` and
 * `\n` removed, as 16 lowercase hex digits. The vectors are the frozen spec's.
 */
class PrismCellFingerprintTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function vectors(): array
    {
        return [
            'empty' => ['', 'cbf29ce484222325'],
            'one line' => ['10 Back Squat', '42e9ddb9d4d19fa1'],
            'trailing whitespace' => ["10 Back Squat\n \n", '42e9ddb9d4d19fa1'],
            'markdown and non-ascii' => ["## EMOM 10\n8 [Front Squat]\nCafé – 5×3", '1286398c091c435a'],
        ];
    }

    #[Test]
    #[DataProvider('vectors')]
    public function it_matches_the_spec_vectors(string $text, string $expected): void
    {
        $this->assertSame($expected, PrismCellFingerprint::of($text));
    }

    #[Test]
    public function trailing_tabs_and_carriage_returns_are_ignored_but_leading_whitespace_is_not(): void
    {
        $this->assertSame(PrismCellFingerprint::of('10 Back Squat'), PrismCellFingerprint::of("10 Back Squat\t\r\n"));
        $this->assertNotSame(PrismCellFingerprint::of('10 Back Squat'), PrismCellFingerprint::of(' 10 Back Squat'));
    }

    #[Test]
    public function whitespace_only_text_has_the_empty_fingerprint(): void
    {
        $this->assertSame('cbf29ce484222325', PrismCellFingerprint::of(" \n\t\r\n"));
    }
}
