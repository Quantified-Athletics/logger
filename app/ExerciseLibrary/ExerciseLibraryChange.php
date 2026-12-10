<?php

namespace App\ExerciseLibrary;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One row of the library's append-only change history (#53): one applied op, its record before and
 * after (the shared camelCase shape), its reason, source and user. A row with a `gym_id` is a change to
 * that gym's own exercise record (#91), and its reason may be null; a row without one is standard
 * history. The row's `id` is the library version. A row is only ever created; updating or deleting one
 * throws.
 *
 * @property int $id
 * @property string $canonical_name
 * @property string|null $gym_id
 * @property string $op
 * @property array<string, mixed>|null $before
 * @property array<string, mixed> $after
 * @property string|null $into
 * @property string|null $reason
 * @property string $source
 * @property int|null $user_id
 */
class ExerciseLibraryChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['canonical_name', 'gym_id', 'op', 'before', 'after', 'into', 'reason', 'source', 'user_id'];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('The exercise library change history is append-only; a row cannot be updated.');
        });

        static::deleting(function (): never {
            throw new LogicException('The exercise library change history is append-only; a row cannot be deleted.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
        ];
    }

    /**
     * The library version: the latest row's id, 0 while the history is empty.
     */
    public static function currentVersion(): int
    {
        return (int) static::query()->max('id');
    }

    /**
     * What names this history for a cache: the latest row's id and when it was written, '0' while the
     * history is empty. The version alone is not enough: a database restored from a backup reuses ids, so
     * the same version can stand for another history, and a client's cached answer from before the restore
     * would be answered with a 304. One primary-key read.
     */
    public static function historyMark(): string
    {
        return self::state()['mark'];
    }

    /**
     * The version and its mark, read from the latest row at once so the two always name the same history.
     * A pull answers both; a client sends the mark back with its `since` (see `markAt()`).
     *
     * @return array{version: int, mark: string}
     */
    public static function state(): array
    {
        $latest = static::query()->orderByDesc('id')->first(['id', 'created_at']);

        return ['version' => (int) ($latest?->id ?? 0), 'mark' => self::markOf($latest)];
    }

    /**
     * The mark of the history at `$id`, or null when no row has that id. A client's mark that differs names
     * another history at the same version: the database was restored and the id reused.
     */
    public static function markAt(int $id): ?string
    {
        $row = static::query()->find($id, ['id', 'created_at']);

        return $row === null ? null : self::markOf($row);
    }

    private static function markOf(?self $row): string
    {
        // In UTC, so a change of the app's time zone never makes every mark another one.
        return $row === null ? '0' : $row->id.'@'.$row->created_at?->copy()->utc()->format('Y-m-d\TH:i:s.uP');
    }

    /**
     * Only the standard library's history: rows with no `gym_id` (#91). Every reader of the standard
     * history goes through this; the version alone stays over the whole table.
     *
     * @param  Builder<ExerciseLibraryChange>  $query
     * @return Builder<ExerciseLibraryChange>
     */
    public function scopeStandard(Builder $query): Builder
    {
        return $query->whereNull('gym_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
