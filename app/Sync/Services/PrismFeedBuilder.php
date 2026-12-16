<?php

namespace App\Sync\Services;

use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Sync\AthleteDisplayName;
use App\Sync\Models\PrismExerciseFamily;
use App\Sync\Models\PrismInterferenceDismissal;
use App\Sync\Models\PrismPreference;
use App\Sync\Models\PrismProgram;
use App\Sync\Models\PrismProgramCell;
use App\Sync\Models\PrismProgramComment;
use App\Sync\Models\PrismProgramDestination;
use Illuminate\Support\Carbon;

/**
 * Builds a gym's Prism feed: the rows of each asked-for stream changed since a cursor, and the next cursor.
 *
 * Each stream has one query and one row mapper. The cursor is the latest `updated_at` (and, for the streams
 * that send tombstones, `deleted_at`) over the gym's rows in the asked-for streams only, never earlier than
 * `since`, and now when those streams hold no rows.
 */
class PrismFeedBuilder
{
    public function __construct(private readonly GymExerciseRecordService $gymExercises) {}

    /**
     * @param  list<PrismFeedStream>  $streams
     * @return array{cursor: string, sections: array<string, mixed>}
     */
    public function build(string $gymId, ?Carbon $since, array $streams): array
    {
        $sections = [];
        foreach ($streams as $stream) {
            $sections[$stream->value] = $this->rows($stream, $gymId, $since);
        }

        $maxInstant = null;
        foreach ($streams as $stream) {
            foreach ($this->latestChanges($stream, $gymId) as $raw) {
                if ($raw === null) {
                    continue;
                }
                $instant = Carbon::parse($raw);
                if ($maxInstant === null || $instant->gt($maxInstant)) {
                    $maxInstant = $instant;
                }
            }
        }

        if ($since !== null && ($maxInstant === null || $since->gt($maxInstant))) {
            $cursorInstant = $since;
        } else {
            $cursorInstant = $maxInstant ?? now();
        }

        return [
            'cursor' => $cursorInstant->toIso8601String(),
            'sections' => $sections,
        ];
    }

    private function rows(PrismFeedStream $stream, string $gymId, ?Carbon $since): mixed
    {
        return match ($stream) {
            PrismFeedStream::Programs => $this->programs($gymId, $since),
            PrismFeedStream::Cells => $this->cells($gymId, $since),
            PrismFeedStream::Exercises => $this->exercises($gymId, $since),
            PrismFeedStream::Preferences => $this->preferences($gymId, $since),
            PrismFeedStream::Dismissals => $this->dismissals($gymId, $since),
            PrismFeedStream::Destinations => $this->destinations($gymId, $since),
            PrismFeedStream::Comments => $this->comments($gymId, $since),
            PrismFeedStream::ExerciseFamilies => $this->exerciseFamilies($gymId, $since),
        };
    }

    /**
     * The raw latest `updated_at` and, for streams whose tombstones count, latest `deleted_at` of the gym's rows.
     *
     * @return list<mixed>
     */
    private function latestChanges(PrismFeedStream $stream, string $gymId): array
    {
        return match ($stream) {
            PrismFeedStream::Programs => [
                PrismProgram::where('gym_id', $gymId)->max('updated_at'),
            ],
            PrismFeedStream::Cells => [
                PrismProgramCell::where('gym_id', $gymId)->max('updated_at'),
                PrismProgramCell::where('gym_id', $gymId)->whereNotNull('deleted_at')->max('deleted_at'),
            ],
            PrismFeedStream::Exercises => [
                Exercise::withTrashed()->where('gym_id', $gymId)->max('updated_at'),
                Exercise::onlyTrashed()->where('gym_id', $gymId)->whereNotNull('deleted_at')->max('deleted_at'),
            ],
            PrismFeedStream::Preferences => [
                PrismPreference::where('gym_id', $gymId)->max('updated_at'),
            ],
            PrismFeedStream::Dismissals => [
                PrismInterferenceDismissal::where('gym_id', $gymId)->max('updated_at'),
                PrismInterferenceDismissal::where('gym_id', $gymId)->whereNotNull('deleted_at')->max('deleted_at'),
            ],
            PrismFeedStream::Destinations => [
                PrismProgramDestination::where('gym_id', $gymId)->max('updated_at'),
                PrismProgramDestination::where('gym_id', $gymId)->whereNotNull('deleted_at')->max('deleted_at'),
            ],
            PrismFeedStream::Comments => [
                PrismProgramComment::withTrashed()->where('gym_id', $gymId)->max('updated_at'),
            ],
            PrismFeedStream::ExerciseFamilies => [
                PrismExerciseFamily::where('gym_id', $gymId)->max('updated_at'),
                PrismExerciseFamily::where('gym_id', $gymId)->whereNotNull('deleted_at')->max('deleted_at'),
            ],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function programs(string $gymId, ?Carbon $since): array
    {
        $query = PrismProgram::where('gym_id', $gymId);
        if ($since !== null) {
            $query->where('updated_at', '>=', $since);
        }

        return $query->get()->map(function (PrismProgram $program) {
            return [
                'program_uuid' => $program->program_uuid,
                'name' => $program->name,
                'week_count' => (int) $program->week_count,
                'start_date' => $program->start_date === null ? null : substr((string) $program->start_date, 0, 10),
                'archived_at' => $program->archived_at?->toIso8601String(),
                'tab_position' => $program->tab_position,
                'updated_at' => $program->updated_at->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cells(string $gymId, ?Carbon $since): array
    {
        $query = PrismProgramCell::where('gym_id', $gymId);
        if ($since !== null) {
            $query->where('updated_at', '>=', $since);
        }

        return $query->get()->map(function (PrismProgramCell $cell) {
            return [
                'program_uuid' => $cell->program_uuid,
                'cell_id' => $cell->cell_id,
                'workout_uuid' => $cell->workout_uuid,
                'text' => $cell->text,
                'deleted_at' => $cell->deleted_at?->toIso8601String(),
                'updated_at' => $cell->updated_at->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * The gym's rows of exercises, tombstones included.
     *
     * @return list<array<string, mixed>>
     */
    private function exercises(string $gymId, ?Carbon $since): array
    {
        $query = Exercise::withTrashed()
            ->where('gym_id', $gymId)
            ->with(['aliases' => fn ($query) => $query->orderBy('id')]);
        if ($since !== null) {
            $query->where('updated_at', '>=', $since);
        }
        $rows = $query->orderBy('id')->get();
        $standardIds = $this->gymExercises->idsOverLiveStandard($rows);

        return $rows->map(function (Exercise $row) use ($standardIds) {
            return [
                'exercise_id' => $row->canonical_name,
                'record' => $this->gymExercises->feedRecord($row, isset($standardIds[$row->canonical_name])),
                'deleted_at' => ($row->deleted_at ?? $row->retired_at)?->toIso8601String(),
                'updated_at' => $row->updated_at->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * @return array{data: mixed, updated_at: string}|null
     */
    private function preferences(string $gymId, ?Carbon $since): ?array
    {
        $query = PrismPreference::where('gym_id', $gymId);
        if ($since !== null) {
            $query->where('updated_at', '>=', $since);
        }
        $preference = $query->first();

        return $preference ? [
            'data' => $preference->data,
            'updated_at' => $preference->updated_at->toIso8601String(),
        ] : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dismissals(string $gymId, ?Carbon $since): array
    {
        $query = PrismInterferenceDismissal::where('gym_id', $gymId);
        if ($since !== null) {
            $query->where('updated_at', '>=', $since);
        }

        return $query->get()->map(function (PrismInterferenceDismissal $dismissal) {
            return [
                'resolution_key' => $dismissal->resolution_key,
                'deleted_at' => $dismissal->deleted_at?->toIso8601String(),
                'updated_at' => $dismissal->updated_at->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * Publish links, tombstones included.
     *
     * @return list<array<string, mixed>>
     */
    private function destinations(string $gymId, ?Carbon $since): array
    {
        $query = PrismProgramDestination::where('gym_id', $gymId)->with('linkedBy:id,name');
        if ($since !== null) {
            $query->where('updated_at', '>=', $since);
        }

        return $query->get()->map(function (PrismProgramDestination $destination) {
            return [
                'program_uuid' => $destination->program_uuid,
                'type' => $destination->type,
                'spreadsheet_id' => $destination->spreadsheet_id,
                'sheet_id' => $destination->sheet_id,
                'title' => $destination->title,
                'momence_track' => $destination->momence_track,
                'momence_cycle_prefix' => $destination->momence_cycle_prefix,
                'momence_bridge_prefix' => $destination->momence_bridge_prefix,
                'momence_bridge_weeks' => $destination->momence_bridge_weeks,
                'linked_by' => $destination->linkedBy === null ? null : [
                    'id' => $destination->linkedBy->id,
                    'name' => $destination->linkedBy->name,
                ],
                'linked_at' => $destination->linked_at?->toIso8601String(),
                'deleted_at' => $destination->deleted_at?->toIso8601String(),
                'updated_at' => $destination->updated_at->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * Comments on workouts, tombstones included, with whose they are (`source`) and the author's full name. An
     * athlete comment never carries the athlete's email, and is named by the one name rule's first two
     * rules (#186): null for an athlete with neither name, so Prism keeps its own label. `summary` is the stored thumbs-and-swaps object, or
     * null (#183).
     *
     * @return list<array<string, mixed>>
     */
    private function comments(string $gymId, ?Carbon $since): array
    {
        $query = PrismProgramComment::withTrashed()->where('gym_id', $gymId)->with('author:id,name,email');
        if ($since !== null) {
            $query->where('updated_at', '>=', $since);
        }

        return $query->get()->map(function (PrismProgramComment $comment) {
            $isAthleteComment = $comment->source === PrismProgramComment::SOURCE_ATHLETE;

            return [
                'uuid' => $comment->uuid,
                'program_uuid' => $comment->program_uuid,
                'workout_uuid' => $comment->workout_uuid,
                'body' => $comment->body,
                'summary' => $comment->summary,
                'source' => $isAthleteComment ? PrismProgramComment::SOURCE_ATHLETE : PrismProgramComment::SOURCE_COACH,
                'author_name' => $isAthleteComment
                    ? AthleteDisplayName::plain($comment->author?->name, $comment->reported_name)
                    : $comment->author?->name,
                'author_signed_in' => ! $isAthleteComment || AthleteDisplayName::signedIn($comment->author?->name),
                'author_email' => $isAthleteComment ? null : $comment->author?->email,
                'created_at' => $comment->created_at->toIso8601String(),
                'deleted_at' => $comment->deleted_at?->toIso8601String(),
                'updated_at' => $comment->updated_at->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * Names, limits and tombstones.
     *
     * @return list<array<string, mixed>>
     */
    private function exerciseFamilies(string $gymId, ?Carbon $since): array
    {
        $query = PrismExerciseFamily::where('gym_id', $gymId);
        if ($since !== null) {
            $query->where('updated_at', '>=', $since);
        }

        return $query->get()->map(function (PrismExerciseFamily $family) {
            return [
                'family_id' => $family->family_id,
                'name' => $family->name,
                'weekly_limit' => $family->weekly_limit,
                'program_limit' => $family->program_limit,
                'min_weeks_between' => $family->min_weeks_between,
                'deleted_at' => $family->deleted_at?->toIso8601String(),
                'updated_at' => $family->updated_at->toIso8601String(),
            ];
        })->values()->all();
    }
}
