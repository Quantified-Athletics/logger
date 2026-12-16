<?php

namespace App\Sync;

/**
 * The `summary` of an athlete comment (#183): the feedback's thumbs and that day's personalized swaps, as data
 * Prism turns into one line under the comment. Built only from a feedback row's `reactions` and `context`, with no
 * database access, so the one-time migration's inlined copy follows the same rule. Nothing about the athlete's
 * body (regions, reasons, intensity, tags, rules, notes) is ever read into it.
 *
 * - `reactions`: the reactions map in ascending numeric slot-index order, each `{ name, reaction }` with the
 *   trimmed name the athlete saw; an entry with an empty name or a reaction other than `up`/`down` is left out.
 * - `personalized`: `context.movements` in ascending `slotIndex` order, each with `personalized === true` and a
 *   trimmed `originalName` that is non-empty and differs from the trimmed `name`, as `{ from, to }`.
 *
 * Null when both lists are empty; otherwise both keys are present.
 */
final class AthleteCommentSummary
{
    /**
     * @param  array<array-key, mixed>|null  $reactions  The feedback's `reactions` map, keyed by slot index.
     * @param  array<string, mixed>|null  $context  The feedback's `context`.
     * @return array{reactions: list<array{name: string, reaction: string}>, personalized: list<array{from: string, to: string}>}|null
     */
    public static function fromFeedback(?array $reactions, ?array $context): ?array
    {
        $thumbs = self::reactions($reactions ?? []);
        $swaps = self::personalized($context['movements'] ?? []);

        if ($thumbs === [] && $swaps === []) {
            return null;
        }

        return ['reactions' => $thumbs, 'personalized' => $swaps];
    }

    /**
     * @param  array<array-key, mixed>  $reactions
     * @return list<array{name: string, reaction: string}>
     */
    private static function reactions(array $reactions): array
    {
        uksort($reactions, fn ($a, $b): int => (int) $a <=> (int) $b);

        $listed = [];
        foreach ($reactions as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $name = self::trimmed($entry['exerciseName'] ?? null);
            $reaction = $entry['reaction'] ?? null;
            if ($name === '' || ! in_array($reaction, ['up', 'down'], true)) {
                continue;
            }
            $listed[] = ['name' => $name, 'reaction' => $reaction];
        }

        return $listed;
    }

    /**
     * @return list<array{from: string, to: string}>
     */
    private static function personalized(mixed $movements): array
    {
        return array_map(fn (array $movement): array => [
            'from' => self::trimmed($movement['originalName'] ?? null),
            'to' => self::trimmed($movement['name'] ?? null),
        ], self::swappedMovements($movements));
    }

    /**
     * The movements that count as personalized swaps, whole, in ascending `slotIndex` order: `personalized === true`
     * and a trimmed `originalName` that is non-empty and differs from the trimmed `name`. The feedback email (#186)
     * lists the same movements, with their reasons.
     *
     * @return list<array<string, mixed>>
     */
    public static function swappedMovements(mixed $movements): array
    {
        if (! is_array($movements)) {
            return [];
        }

        $movements = array_values(array_filter($movements, 'is_array'));
        usort($movements, fn (array $a, array $b): int => (int) ($a['slotIndex'] ?? 0) <=> (int) ($b['slotIndex'] ?? 0));

        return array_values(array_filter($movements, function (array $movement): bool {
            $from = self::trimmed($movement['originalName'] ?? null);

            return ($movement['personalized'] ?? false) === true
                && $from !== ''
                && $from !== self::trimmed($movement['name'] ?? null);
        }));
    }

    private static function trimmed(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
