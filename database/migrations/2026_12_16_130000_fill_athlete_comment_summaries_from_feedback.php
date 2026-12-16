<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * One-time fill of athlete comment summaries (#183): brings every feedback row with a gym and a workout in line
 * with the sync rule a feedback send now follows. Its athlete comment is found by uuid; one a coach removed
 * (`removed_by_user_id` set) is skipped. A row that qualifies (trimmed text, or a thumb the summary lists) gets its
 * comment created when missing, restored when the athlete's own earlier send had soft-deleted it, and its
 * `summary` set; a row that doesn't qualify is left alone, so personalization alone never makes a comment.
 * A comment whose `summary` and `deleted_at` are already right is not written, so it is safe to run twice.
 *
 * The rule, the summary builder (`App\Sync\AthleteCommentSummary`) and the uuid namespace are inlined so this still
 * runs if the app's classes change; the namespace must equal `athlete_feedback.comment_uuid_namespace`.
 *
 * Additive only: it inserts rows and fills `summary`, restoring only athlete-removed comments; `down()` leaves them.
 */
return new class extends Migration
{
    private const NAMESPACE = '0e3b37c0-59e5-4722-bb34-85cfa7c5b236';

    private const MAX_DEVICE_ID_LENGTH = 36;

    public function up(): void
    {
        DB::table('athlete_feedback')
            ->whereNotNull('gym_id')
            ->whereNotNull('workout_uuid')
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $this->fill($row);
                }
            });
    }

    public function down(): void
    {
        //
    }

    private function fill(object $row): void
    {
        $date = Carbon::parse($row->date)->format('Y-m-d');
        $uuid = Uuid::uuid5(self::NAMESPACE, "athlete-feedback:{$row->device_id}:{$date}:{$row->track}")->toString();

        $comment = DB::table('prism_program_comments')
            ->where('uuid', $uuid)
            ->where('source', 'athlete')
            ->first();
        if ($comment !== null && $comment->removed_by_user_id !== null) {
            return;
        }

        $body = trim((string) $row->comment);
        $summary = $this->summary($this->decoded($row->reactions), $this->decoded($row->context));
        if ($body === '' && ($summary['reactions'] ?? []) === []) {
            return;
        }

        $now = Carbon::now();
        $fields = [
            'gym_id' => $row->gym_id,
            'program_uuid' => $row->program_uuid,
            'workout_uuid' => $row->workout_uuid,
            'body' => $body,
            'summary' => $summary === null ? null : json_encode($summary),
            'author_user_id' => $row->user_id,
            'device_id' => strlen($row->device_id) <= self::MAX_DEVICE_ID_LENGTH ? $row->device_id : null,
            'source' => 'athlete',
            'removed_by_user_id' => null,
            'deleted_at' => null,
            'updated_at' => $now,
        ];

        if ($comment === null) {
            DB::table('prism_program_comments')->insert($fields + ['uuid' => $uuid, 'created_at' => $now]);

            return;
        }

        if ($comment->deleted_at !== null) {
            DB::table('prism_program_comments')->where('id', $comment->id)->update($fields);

            return;
        }

        if ($this->sortedKeys($this->decoded($comment->summary)) !== $this->sortedKeys($summary)) {
            DB::table('prism_program_comments')->where('id', $comment->id)->update([
                'summary' => $fields['summary'],
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * The inlined copy of `AthleteCommentSummary::fromFeedback` as of #183.
     *
     * @param  array<array-key, mixed>|null  $reactions
     * @param  array<string, mixed>|null  $context
     * @return array{reactions: list<array{name: string, reaction: string}>, personalized: list<array{from: string, to: string}>}|null
     */
    private function summary(?array $reactions, ?array $context): ?array
    {
        $reactions ??= [];
        uksort($reactions, fn ($a, $b): int => (int) $a <=> (int) $b);
        $thumbs = [];
        foreach ($reactions as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $name = $this->trimmed($entry['exerciseName'] ?? null);
            $reaction = $entry['reaction'] ?? null;
            if ($name === '' || ! in_array($reaction, ['up', 'down'], true)) {
                continue;
            }
            $thumbs[] = ['name' => $name, 'reaction' => $reaction];
        }

        $movements = $context['movements'] ?? [];
        $movements = is_array($movements) ? array_values(array_filter($movements, 'is_array')) : [];
        usort($movements, fn (array $a, array $b): int => (int) ($a['slotIndex'] ?? 0) <=> (int) ($b['slotIndex'] ?? 0));
        $swaps = [];
        foreach ($movements as $movement) {
            if (($movement['personalized'] ?? false) !== true) {
                continue;
            }
            $from = $this->trimmed($movement['originalName'] ?? null);
            $to = $this->trimmed($movement['name'] ?? null);
            if ($from === '' || $from === $to) {
                continue;
            }
            $swaps[] = ['from' => $from, 'to' => $to];
        }

        if ($thumbs === [] && $swaps === []) {
            return null;
        }

        return ['reactions' => $thumbs, 'personalized' => $swaps];
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function decoded(?string $json): ?array
    {
        if ($json === null) {
            return null;
        }
        $value = json_decode($json, true);

        return is_array($value) ? $value : null;
    }

    /**
     * MySQL hands a JSON object's keys back in its own order, so stored and built summaries compare without it.
     */
    private function sortedKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map($this->sortedKeys(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function trimmed(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
};
