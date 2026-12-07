<?php

namespace App\Sync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrismExerciseFamily extends Model
{
    protected $table = 'prism_exercise_families';

    protected $fillable = [
        'gym_id',
        'family_id',
        'name',
        'weekly_limit',
        'program_limit',
        'min_weeks_between',
        'device_id',
        'deleted_at',
    ];

    protected function casts(): array
    {
        return [
            'weekly_limit' => 'integer',
            'program_limit' => 'integer',
            'min_weeks_between' => 'integer',
            'deleted_at' => 'datetime',
        ];
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class, 'gym_id', 'id');
    }
}
