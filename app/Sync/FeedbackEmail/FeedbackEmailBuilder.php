<?php

namespace App\Sync\FeedbackEmail;

use App\Sync\AthleteCommentSummary;
use App\Sync\AthleteDisplayName;
use Carbon\CarbonImmutable;

/**
 * Builds the feedback email's subject (#186, E5) and sections (E6) from facts already read, with no database or
 * mail access. The sections come in E6's order: the comment, Liked, Didn't like, Personalized today, the workout,
 * who, the history line and, last, the raw data, each left out when it has nothing to say (the raw data never is).
 * The thumbs and the swaps follow the athlete comment summary's rules (`AthleteCommentSummary`).
 */
final class FeedbackEmailBuilder
{
    /** About how many characters of the comment the subject quotes. */
    private const COMMENT_START_LENGTH = 40;

    /** How many characters of the device id the email shows for an athlete who isn't signed in. */
    private const SHORT_DEVICE_ID_LENGTH = 8;

    /** The raw data's fields, in the order the JSON lists them. */
    private const RAW_FIELDS = [
        'date', 'track', 'device_id', 'user_id', 'program_uuid', 'workout_id', 'workout_uuid', 'reported_name',
        'comment', 'reactions', 'context',
    ];

    public static function build(FeedbackEmailFacts $facts): FeedbackEmailContent
    {
        $feedback = $facts->feedback;
        $name = AthleteDisplayName::of($facts->userName, self::stringOrNull($feedback['reported_name'] ?? null));
        $thumbs = self::thumbs($feedback['reactions'] ?? null);
        $comment = trim((string) ($feedback['comment'] ?? ''));

        $sections = array_values(array_filter([
            $comment !== '' ? new FeedbackEmailSection('comment', null, [$comment]) : null,
            self::listSection('liked', 'Liked', $thumbs['up']),
            self::listSection('disliked', "Didn't like", $thumbs['down']),
            self::listSection('personalized', 'Personalized today', self::personalizedLines($feedback['context'] ?? null)),
            self::listSection('workout', 'Workout', self::workoutLines($facts)),
            new FeedbackEmailSection('who', 'Athlete', self::whoLines($facts, $name)),
            new FeedbackEmailSection('history', null, [
                self::historyLine($facts->isSignedIn(), $facts->historyCount, $facts->lastOtherDate),
            ]),
            self::rawSection($feedback),
        ]));

        return new FeedbackEmailContent(
            subject: self::subject($name, $feedback, $thumbs, $comment, $facts->alreadyEmailed),
            athleteName: $name,
            sections: $sections,
        );
    }

    /**
     * The comment's start for the subject: whitespace runs made one space, cut at about 40 characters on a word
     * boundary (hard, for one long word) with `…` when cut.
     */
    public static function commentStart(string $comment): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $comment));
        if (mb_strlen($text) <= self::COMMENT_START_LENGTH) {
            return $text;
        }

        $head = mb_substr($text, 0, self::COMMENT_START_LENGTH + 1);
        $lastSpace = mb_strrpos($head, ' ');
        $cut = $lastSpace !== false && $lastSpace > 0
            ? mb_substr($head, 0, $lastSpace)
            : mb_substr($text, 0, self::COMMENT_START_LENGTH);

        return rtrim($cut).'…';
    }

    /**
     * The history line (E6.6): counted by athlete when signed in, else by device, this feedback included.
     */
    public static function historyLine(bool $signedIn, int $count, ?string $lastOtherDate): string
    {
        $who = $signedIn ? 'athlete' : 'device';
        if ($count <= 1) {
            return "First feedback from this {$who}";
        }

        $line = self::ordinal($count)." feedback from this {$who}";
        $last = $lastOtherDate !== null ? self::formatDate($lastOtherDate, 'D M j, Y') : null;

        return $last !== null ? "{$line}, last on {$last}" : $line;
    }

    /**
     * Why a movement was swapped, in words: `"{region}: {status}"` (status left off when unset), `"goal: {label}"`,
     * `"intensity {direction}"`, joined by `, `; null when none is set.
     *
     * @param  array<string, mixed>  $movement
     */
    public static function reasonWords(array $movement): ?string
    {
        $region = self::stringOrNull($movement['triggerRegion'] ?? null);
        $status = self::stringOrNull($movement['triggerStatus'] ?? null);
        $goal = self::stringOrNull($movement['goalLabel'] ?? null);
        $direction = self::stringOrNull($movement['triggerDirection'] ?? null);

        $words = array_values(array_filter([
            $region !== null ? ($status !== null ? "{$region}: {$status}" : $region) : null,
            $goal !== null ? "goal: {$goal}" : null,
            $direction !== null ? "intensity {$direction}" : null,
        ]));

        return $words !== [] ? implode(', ', $words) : null;
    }

    /**
     * @param  array<string, mixed>  $feedback
     * @param  array{up: list<string>, down: list<string>}  $thumbs
     */
    private static function subject(string $name, array $feedback, array $thumbs, string $comment, bool $alreadyEmailed): string
    {
        $emoji = match (true) {
            $thumbs['up'] !== [] && $thumbs['down'] === [] => '👍 ',
            $thumbs['down'] !== [] && $thumbs['up'] === [] => '👎 ',
            default => '',
        };
        $track = self::stringOrNull($feedback['track'] ?? null) ?? '';
        $date = (string) ($feedback['date'] ?? '');
        $when = trim(ucfirst($track).' '.(self::formatDate($date, 'D M j') ?? $date));
        $quote = $comment !== '' ? ': "'.self::commentStart($comment).'"' : '';

        return ($alreadyEmailed ? 'Updated: ' : '')."{$emoji}{$name} · {$when}{$quote}";
    }

    /**
     * @return array{up: list<string>, down: list<string>}
     */
    private static function thumbs(mixed $reactions): array
    {
        $listed = AthleteCommentSummary::fromFeedback(is_array($reactions) ? $reactions : null, null)['reactions'] ?? [];
        $byReaction = ['up' => [], 'down' => []];
        foreach ($listed as $thumb) {
            $byReaction[$thumb['reaction']][] = $thumb['name'];
        }

        return $byReaction;
    }

    /**
     * @return list<string>
     */
    private static function personalizedLines(mixed $context): array
    {
        $movements = is_array($context) ? ($context['movements'] ?? null) : null;

        return array_map(function (array $movement): string {
            $line = trim((string) $movement['originalName']).' → '.trim((string) ($movement['name'] ?? ''));
            $reason = self::reasonWords($movement);

            return $reason !== null ? "{$line} ({$reason})" : $line;
        }, AthleteCommentSummary::swappedMovements($movements));
    }

    /**
     * @return list<string>
     */
    private static function workoutLines(FeedbackEmailFacts $facts): array
    {
        $context = $facts->feedback['context'] ?? null;
        $title = is_array($context) ? self::stringOrNull($context['programDayName'] ?? null) : null;
        $program = self::stringOrNull($facts->programName);
        $weekDay = preg_match('/^w(\d+)d(\d+)$/', (string) ($facts->feedback['workout_id'] ?? ''), $match) === 1
            ? "Week {$match[1]}, Day {$match[2]}"
            : null;

        return array_values(array_filter([
            $program !== null ? "Program: {$program}" : null,
            $weekDay,
            $title !== null ? "Workout: {$title}" : null,
        ]));
    }

    /**
     * @return list<string>
     */
    private static function whoLines(FeedbackEmailFacts $facts, string $name): array
    {
        if ($facts->isSignedIn()) {
            $email = self::stringOrNull($facts->userEmail);

            return $email !== null ? [$name, $email] : [$name];
        }

        $deviceId = (string) ($facts->feedback['device_id'] ?? '');

        return [$name, 'Device '.mb_substr($deviceId, 0, self::SHORT_DEVICE_ID_LENGTH)];
    }

    /**
     * The whole feedback as pretty-printed JSON, as is for the text copy and HTML-escaped for the HTML `<pre>`.
     * `reactions` is a map keyed by slot index, so it stays a JSON object even when its keys run 0, 1, 2….
     *
     * @param  array<string, mixed>  $feedback
     */
    private static function rawSection(array $feedback): FeedbackEmailSection
    {
        $raw = [];
        foreach (self::RAW_FIELDS as $field) {
            $raw[$field] = $feedback[$field] ?? null;
        }
        if (is_array($raw['reactions'])) {
            $raw['reactions'] = (object) $raw['reactions'];
        }

        $json = (string) json_encode(
            $raw,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        return new FeedbackEmailSection('raw', 'Raw data', [$json], htmlspecialchars($json, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /**
     * @param  list<string>  $lines
     */
    private static function listSection(string $key, string $heading, array $lines): ?FeedbackEmailSection
    {
        return $lines !== [] ? new FeedbackEmailSection($key, $heading, $lines) : null;
    }

    private static function formatDate(string $date, string $format): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $date) !== 1) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));

        return $parsed !== null ? $parsed->format($format) : null;
    }

    private static function ordinal(int $number): string
    {
        $suffix = match (true) {
            in_array($number % 100, [11, 12, 13], true) => 'th',
            $number % 10 === 1 => 'st',
            $number % 10 === 2 => 'nd',
            $number % 10 === 3 => 'rd',
            default => 'th',
        };

        return "{$number}{$suffix}";
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }
}
