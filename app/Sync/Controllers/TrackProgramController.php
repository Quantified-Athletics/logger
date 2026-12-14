<?php

namespace App\Sync\Controllers;

use App\Sync\Actions\ReadGymPacingAction;
use App\Sync\Controllers\Concerns\ValidatesGym;
use App\Sync\Models\PrismAthletePublication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class TrackProgramController
{
    use ValidatesGym;

    /**
     * A gym's current track programs, for Athlete without sign-in. The ETag hashes the sorted
     * current publication ids and the gym's pace overrides, so it is computed, and a 304 answered,
     * without loading `raw`; the 200 body is cached by ETag, so `raw` is read once per publish (or
     * pace change) rather than once per athlete. The body carries `pacing`, the gym's pace overrides
     * as Prism stored them, only when the gym has some.
     *
     * GET /api/sync/gyms/{gym}/track-programs
     */
    public function index(Request $request, string $gym, ReadGymPacingAction $readPacing): Response
    {
        $this->findGymOrFail($gym);

        $currentIds = PrismAthletePublication::query()
            ->currentForGym($gym)
            ->orderBy('prism_athlete_publications.id')
            ->pluck('prism_athlete_publications.id')
            ->all();

        $pacing = $readPacing->execute($gym);
        $pacingJson = $pacing === null ? '' : json_encode($pacing, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        $etag = hash('sha256', 'track-programs:'.$gym.':'.implode(',', $currentIds).':'.$pacingJson);

        $notModified = response()->noContent()->setEtag($etag);
        if ($notModified->isNotModified($request)) {
            return $notModified;
        }

        $body = Cache::remember('track-programs:'.$etag, now()->addDay(), fn (): string => $this->body($currentIds, $pacing));

        return JsonResponse::fromJsonString($body)->setEtag($etag);
    }

    /**
     * @param  list<int>  $publicationIds
     */
    private function body(array $publicationIds, ?object $pacing): string
    {
        // Sorted in PHP: an ORDER BY would make MySQL sort rows that each carry up to 2 MB of `raw`.
        $publications = PrismAthletePublication::query()
            ->whereIn('id', $publicationIds)
            ->get()
            ->sortBy([['track', 'asc'], ['start_date', 'asc'], ['id', 'asc']])
            ->values();

        $body = [
            'programs' => $publications->map(fn (PrismAthletePublication $publication): array => $this->program($publication))->all(),
        ];
        if ($pacing !== null) {
            $body['pacing'] = $pacing;
        }

        return json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @return array{publication_id: int, program_uuid: string, program_name: mixed, track: string, start_date: string, published_at: string, raw: mixed}
     */
    private function program(PrismAthletePublication $publication): array
    {
        $raw = json_decode($publication->getRawOriginal('raw'));

        return [
            'publication_id' => $publication->id,
            'program_uuid' => $publication->program_uuid,
            'program_name' => $raw->metadata->program_name ?? null,
            'track' => $publication->track,
            'start_date' => $publication->start_date->toDateString(),
            'published_at' => $publication->published_at->toIso8601String(),
            'raw' => $raw,
        ];
    }
}
