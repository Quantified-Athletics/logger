<?php

namespace App\Sync\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One recorded revision of a Prism day (#174): a `baseline` of the stored text the first time a day changes,
 * then an `upsert` or `removal` per change, with the commit Prism sent when it was well-formed. Written only
 * alongside a cells push; nothing reads it yet. "Stale" is derived, never stored: `base` differs from
 * `prior_fingerprint`, or an undo or redo's `expected` differs from `base`.
 *
 * @property int $id
 * @property string $gym_id
 * @property string $program_uuid
 * @property string $cell_id
 * @property string|null $workout_uuid
 * @property string $kind
 * @property string $text
 * @property string $fingerprint
 * @property string|null $prior_fingerprint
 * @property string|null $commit_id
 * @property \Illuminate\Support\Carbon|null $committed_at
 * @property string|null $source
 * @property string|null $base
 * @property string|null $expected
 * @property int|null $user_id
 * @property string|null $device_id
 * @property \Illuminate\Support\Carbon $created_at
 */
class PrismCellRevision extends Model
{
    public const UPDATED_AT = null;

    public const KIND_BASELINE = 'baseline';

    public const KIND_UPSERT = 'upsert';

    public const KIND_REMOVAL = 'removal';

    protected $table = 'prism_cell_revisions';

    /** Keeps the fractional seconds of the timestamp(6) columns, so a commit's milliseconds survive. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'gym_id',
        'program_uuid',
        'cell_id',
        'workout_uuid',
        'kind',
        'text',
        'fingerprint',
        'prior_fingerprint',
        'commit_id',
        'committed_at',
        'source',
        'base',
        'expected',
        'user_id',
        'device_id',
    ];

    protected function casts(): array
    {
        return [
            'committed_at' => 'datetime',
        ];
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class, 'gym_id', 'id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
