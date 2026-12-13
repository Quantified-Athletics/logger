<?php

namespace Tests\Unit\Sync\Prism;

use App\Sync\PrismCellCommit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * #174 S2: a pushed day's optional `commit` is kept only when it is whole and well formed; anything else reads
 * as no commit at all. It is never a reason to refuse the push.
 */
class PrismCellCommitTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function wellFormed(array $overrides = []): array
    {
        return array_merge([
            'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b',
            'at' => '2026-12-12T18:04:11.532Z',
            'source' => 'editor',
            'base' => '42e9ddb9d4d19fa1',
        ], $overrides);
    }

    #[Test]
    public function a_well_formed_commit_is_kept_with_expected_null_when_absent(): void
    {
        $this->assertSame([
            'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b',
            'at' => '2026-12-12T18:04:11.532Z',
            'source' => 'editor',
            'base' => '42e9ddb9d4d19fa1',
            'expected' => null,
        ], PrismCellCommit::fromPayload(self::wellFormed()));
    }

    #[Test]
    public function an_undo_or_redo_keeps_its_expected_fingerprint(): void
    {
        $commit = PrismCellCommit::fromPayload(self::wellFormed(['source' => 'undo', 'expected' => 'cbf29ce484222325']));

        $this->assertSame('cbf29ce484222325', $commit['expected']);
        $this->assertSame('undo', $commit['source']);
    }

    #[Test]
    public function hex_fingerprints_are_lowercased_and_unknown_keys_dropped(): void
    {
        $commit = PrismCellCommit::fromPayload(self::wellFormed([
            'base' => '42E9DDB9D4D19FA1',
            'expected' => 'CBF29CE484222325',
            'extra' => 'ignored',
        ]));

        $this->assertSame('42e9ddb9d4d19fa1', $commit['base']);
        $this->assertSame('cbf29ce484222325', $commit['expected']);
        $this->assertSame(['id', 'at', 'source', 'base', 'expected'], array_keys($commit));
    }

    #[Test]
    public function a_source_of_exactly_32_characters_is_kept(): void
    {
        $source = str_repeat('é', 32);

        $this->assertSame($source, PrismCellCommit::fromPayload(self::wellFormed(['source' => $source]))['source']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function notACommit(): array
    {
        return [
            'absent' => [null],
            'a string' => ['6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b'],
            'a number' => [42],
            'a list' => [['a', 'b']],
            'empty object' => [[]],
            'bad uuid' => [self::wellFormed(['id' => 'not-a-uuid'])],
            'id not a string' => [self::wellFormed(['id' => 123])],
            'missing id' => [array_diff_key(self::wellFormed(), ['id' => true])],
            'at without milliseconds' => [self::wellFormed(['at' => '2026-12-12T18:04:11Z'])],
            'at not UTC' => [self::wellFormed(['at' => '2026-12-12T18:04:11.532+01:00'])],
            'at an impossible date' => [self::wellFormed(['at' => '2026-13-40T18:04:11.532Z'])],
            'at not a string' => [self::wellFormed(['at' => 1765562651532])],
            'missing at' => [array_diff_key(self::wellFormed(), ['at' => true])],
            '40-char source' => [self::wellFormed(['source' => str_repeat('x', 40)])],
            '33-char source' => [self::wellFormed(['source' => str_repeat('x', 33)])],
            'source not a string' => [self::wellFormed(['source' => ['editor']])],
            'missing source' => [array_diff_key(self::wellFormed(), ['source' => true])],
            'non-hex base' => [self::wellFormed(['base' => 'zzzzzzzzzzzzzzzz'])],
            'short base' => [self::wellFormed(['base' => '42e9ddb9d4d19fa'])],
            'missing base' => [array_diff_key(self::wellFormed(), ['base' => true])],
            'non-hex expected' => [self::wellFormed(['expected' => 'not-a-fingerprint'])],
            'expected not a string' => [self::wellFormed(['expected' => 7])],
        ];
    }

    #[Test]
    #[DataProvider('notACommit')]
    public function anything_not_whole_and_well_formed_reads_as_no_commit(mixed $payload): void
    {
        $this->assertNull(PrismCellCommit::fromPayload($payload));
    }

    #[Test]
    public function an_explicit_null_expected_is_the_same_as_none(): void
    {
        $this->assertNull(PrismCellCommit::fromPayload(self::wellFormed(['expected' => null]))['expected']);
    }
}
