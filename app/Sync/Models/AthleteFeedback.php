<?php

namespace App\Sync\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An athlete's feedback on one day's track, kept per device (#179). `user_id` is null until someone signs in
 * on the device. `reported_name` is the first name the athlete sent with it (#186), never
 * merged into a user's name; `gym_id` and `workout_uuid` are resolved by Logger, never taken from the client.
 */
class AthleteFeedback extends Model
{
    protected $table = 'athlete_feedback';

    protected $fillable = [
        'device_id',
        'user_id',
        'reported_name',
        'gym_id',
        'program_uuid',
        'workout_id',
        'workout_uuid',
        'date',
        'track',
        'comment',
        'reactions',
        'context',
        'emailed_at',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'reactions' => 'array',
            'context' => 'array',
            'emailed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }
}
