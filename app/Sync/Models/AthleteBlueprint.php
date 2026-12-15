<?php

namespace App\Sync\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AthleteBlueprint extends Model
{
    protected $table = 'athlete_blueprints';

    protected $fillable = [
        'user_id',
        'blueprint_data',
        'device_id',
    ];

    protected function casts(): array
    {
        return [
            'blueprint_data' => 'array',
        ];
    }

    /**
     * Whether the athlete answered Athlete's onboarding: an intensity, confirmed days or a goal. The same rule as
     * Athlete's `deriveHasExistingBlueprint`; a blueprint holding only a first name has no answers.
     */
    public function hasOnboardingAnswers(): bool
    {
        $data = $this->blueprint_data ?? [];

        return ($data['intensity'] ?? null) !== null
            || ($data['availabilityConfirmed'] ?? false) === true
            || ! empty($data['goals']);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
