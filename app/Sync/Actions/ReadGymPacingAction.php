<?php

namespace App\Sync\Actions;

use App\Sync\Models\PrismPreference;

class ReadGymPacingAction
{
    /**
     * A gym's pace overrides as Prism stored them: the `pacing` key of the gym's Prism preferences blob, unchanged,
     * or null when the gym stored none. Athlete reads it with the track programs, so a block's pacing there uses the
     * gym's paces, as Prism's does; it normalizes the shape itself (pace's `normalizePacingOverrides`), so Logger
     * passes it through without reading it.
     *
     * The blob is decoded from the stored JSON, not through the model's array cast, so an object stays an object
     * (an empty `{}` is not turned into `[]`).
     */
    public function execute(string $gymId): ?object
    {
        $json = PrismPreference::query()->where('gym_id', $gymId)->toBase()->value('data');
        if (! is_string($json)) {
            return null;
        }

        $pacing = json_decode($json)->pacing ?? null;

        return is_object($pacing) && get_object_vars($pacing) !== [] ? $pacing : null;
    }
}
