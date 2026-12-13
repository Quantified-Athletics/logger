<?php

namespace App\Sync;

use App\Sync\Models\PrismCellRevision;
use Carbon\CarbonImmutable;

/**
 * What a pushed Prism day records in its history (#174), decided from the stored row, whether the day has a
 * revision yet, and the pushed entry. Pure: the action reads, asks here, and writes.
 *
 * A day with no row counts as an empty, live day, so an empty upsert to it records nothing and a removal of it
 * records the removal. A push records nothing when its text has the stored text's fingerprint and it doesn't
 * change whether the day is removed. Otherwise the day's first recorded change is preceded by a baseline of
 * the stored text, when that text isn't empty.
 *
 * @phpstan-import-type Commit from PrismCellCommit
 *
 * @phpstan-type StoredDay array{text: string, workout_uuid: string|null, removed: bool}
 * @phpstan-type PushedDay array{kind: 'upsert'|'removal', text: string, workout_uuid: string|null, commit: Commit|null}
 * @phpstan-type Revision array{kind: string, text: string, workout_uuid: string|null, fingerprint: string, prior_fingerprint: string|null, commit_id: string|null, committed_at: CarbonImmutable|null, source: string|null, base: string|null, expected: string|null}
 */
final class PrismCellRevisionPlan
{
    /**
     * @param  StoredDay|null  $stored
     * @param  PushedDay  $pushed
     * @return list<Revision>
     */
    public static function revisionsFor(?array $stored, bool $dayHasRevision, array $pushed): array
    {
        $storedText = $stored['text'] ?? '';
        $storedRemoved = $stored['removed'] ?? false;
        $pushedRemoves = $pushed['kind'] === PrismCellRevision::KIND_REMOVAL;
        $pushedText = $pushedRemoves ? '' : $pushed['text'];
        $storedFingerprint = PrismCellFingerprint::of($storedText);
        $pushedFingerprint = PrismCellFingerprint::of($pushedText);

        if ($pushedFingerprint === $storedFingerprint && $pushedRemoves === $storedRemoved) {
            return [];
        }

        $storedWorkoutUuid = $stored['workout_uuid'] ?? null;
        $revisions = [];

        if ($stored !== null && ! $dayHasRevision && $storedText !== '') {
            $revisions[] = self::revision(PrismCellRevision::KIND_BASELINE, $storedText, $storedWorkoutUuid, $storedFingerprint, null, null);
        }

        $revisions[] = self::revision(
            $pushedRemoves ? PrismCellRevision::KIND_REMOVAL : PrismCellRevision::KIND_UPSERT,
            $pushedText,
            empty($pushed['workout_uuid']) ? $storedWorkoutUuid : $pushed['workout_uuid'],
            $pushedFingerprint,
            $stored === null ? null : $storedFingerprint,
            $pushed['commit'],
        );

        return $revisions;
    }

    /**
     * The stored day once the push is written, as the cells write leaves it: an upsert keeps the stored
     * workout uuid unless it names one, and a removal blanks the text and the uuid.
     *
     * @param  StoredDay|null  $stored
     * @param  PushedDay  $pushed
     * @return StoredDay
     */
    public static function storedAfter(?array $stored, array $pushed): array
    {
        if ($pushed['kind'] === PrismCellRevision::KIND_REMOVAL) {
            return ['text' => '', 'workout_uuid' => null, 'removed' => true];
        }

        return [
            'text' => $pushed['text'],
            'workout_uuid' => empty($pushed['workout_uuid']) ? ($stored['workout_uuid'] ?? null) : $pushed['workout_uuid'],
            'removed' => false,
        ];
    }

    /**
     * @param  Commit|null  $commit
     * @return Revision
     */
    private static function revision(string $kind, string $text, ?string $workoutUuid, string $fingerprint, ?string $priorFingerprint, ?array $commit): array
    {
        return [
            'kind' => $kind,
            'text' => $text,
            'workout_uuid' => $workoutUuid,
            'fingerprint' => $fingerprint,
            'prior_fingerprint' => $priorFingerprint,
            'commit_id' => $commit['id'] ?? null,
            'committed_at' => $commit === null ? null : CarbonImmutable::parse($commit['at'])->utc(),
            'source' => $commit['source'] ?? null,
            'base' => $commit['base'] ?? null,
            'expected' => $commit['expected'] ?? null,
        ];
    }
}
