<?php

namespace App\Sync\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A comment on a Prism workout. Removal is a soft delete: the trashed row is the tombstone the changes feed
 * sends, and an undo restores it, so any read that must see removals asks `withTrashed()`.
 */
class PrismProgramComment extends Model
{
    use SoftDeletes;

    /** A comment a coach wrote in Prism. */
    public const SOURCE_COACH = 'coach';

    /** A comment made from an athlete's feedback. */
    public const SOURCE_ATHLETE = 'athlete';

    /** Longest comment body accepted, in characters; matches Prism's validateCommentBody. */
    public const MAX_BODY_LENGTH = 5000;

    protected $table = 'prism_program_comments';

    protected $fillable = [
        'gym_id',
        'program_uuid',
        'uuid',
        'workout_uuid',
        'body',
        'summary',
        'author_user_id',
        'reported_name',
        'device_id',
        'source',
        'removed_by_user_id',
        'deleted_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'source' => self::SOURCE_COACH,
    ];

    protected function casts(): array
    {
        return [
            'deleted_at' => 'datetime',
            'removed_by_user_id' => 'integer',
            'summary' => 'array',
        ];
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class, 'gym_id', 'id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    public function removedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by_user_id');
    }
}
