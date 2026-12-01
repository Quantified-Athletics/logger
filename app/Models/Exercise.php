<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;
use App\ExerciseLibrary\ExerciseLogTypeMaterialiser;
use App\ExerciseLibrary\UtcMillisecondDateTime;
use App\Sync\Models\Gym;
use App\Services\ExerciseTypes\ExerciseTypeFactory;
use App\Services\ExerciseTypes\ExerciseTypeInterface;
use App\Services\ExerciseTypes\LogTypeTable;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

class Exercise extends Model
{
    use HasFactory, SoftDeletes, LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'description', 'canonical_name', 'user_id', 'gym_id', 'log_type', 'log_type_override', ...self::RECORD_FIELD_COLUMNS])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /**
     * The columns carrying the shared exercise record's fields beyond `canonical_name`, `name` and
     * `log_type`. Logger stores them and reads none of them.
     */
    public const RECORD_FIELD_COLUMNS = [
        'former_ids',
        'equipment',
        'primary_muscles',
        'core_muscles',
        'regions_loaded',
        'primary_movements',
        'core_movements',
        'motion',
        'modalities',
        'kinds',
        'laterality',
        'families',
        'category',
        'max_per_week',
        'repeat_cooldown',
        'suggestion_count',
        'suggestion_period',
        'video',
        'generator_eligible',
        'historic_reps',
        'modifier',
        'members',
        'bucket',
        'tags',
        'record_created_at',
    ];

    protected $fillable = [
        'name',
        'description',
        'canonical_name',
        'user_id',
        'gym_id',
        'log_type',
        'log_type_override',
        'show_in_feed',
        'retired_at',
        ...self::RECORD_FIELD_COLUMNS,
    ];

    /**
     * Set by a save whose PR family guard kept the stored log type as the override (#81), for the
     * library ops' report; null otherwise.
     *
     * @var array{id: string, kept: string, derived: string}|null
     */
    public ?array $keptLogType = null;

    /**
     * True on an in-memory copy of a gym row that carries one log's log type (`forLogOfType`, #80). Such a
     * copy is never saved or deleted: the gym row is never changed by a log.
     */
    public bool $carriesALogsLogType = false;

    protected $casts = [
        'log_type' => 'string',
        'log_type_override' => 'string',
        'show_in_feed' => 'boolean',
        'deleted_at' => 'datetime',
        'retired_at' => 'datetime',
        'former_ids' => 'array',
        'equipment' => 'array',
        'primary_muscles' => 'array',
        'core_muscles' => 'array',
        'regions_loaded' => 'array',
        'primary_movements' => 'array',
        'core_movements' => 'array',
        'modalities' => 'array',
        'kinds' => 'array',
        'families' => 'array',
        'historic_reps' => 'array',
        'members' => 'array',
        'tags' => 'array',
        'max_per_week' => 'integer',
        'repeat_cooldown' => 'integer',
        'suggestion_count' => 'integer',
        'generator_eligible' => 'boolean',
        'record_created_at' => UtcMillisecondDateTime::class,
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($exercise) {
            if (empty($exercise->canonical_name) && !empty($exercise->name)) {
                $exercise->canonical_name = static::generateUniqueCanonicalName($exercise->name, ownerId: $exercise->user_id);
            }
        });

        static::saving(function (Exercise $exercise) {
            static::refuseACopyCarryingALogsLogType($exercise);
            static::refuseTwoOwners($exercise);
            app(ExerciseLogTypeMaterialiser::class)->materialise($exercise);
        });

        static::saved(function (Exercise $exercise) {
            app(ExerciseLogTypeMaterialiser::class)->reresolveGymRowsOn($exercise);
        });

        static::deleted(function (Exercise $exercise) {
            app(ExerciseLogTypeMaterialiser::class)->reresolveGymRowsOn($exercise);
        });

        static::deleting(function ($exercise) {
            static::refuseACopyCarryingALogsLogType($exercise);

            // Soft delete all associated ExerciseAlias records
            $exercise->aliases()->each(function ($alias) {
                $alias->delete();
            });
        });
    }

    /**
     * A row belongs to a user, to a gym or to nobody (a standard exercise), never to both. The database
     * refuses it too: `owner_key` is NOT NULL and comes out null for a row with both.
     */
    protected static function refuseTwoOwners(Exercise $exercise): void
    {
        if ($exercise->user_id !== null && $exercise->gym_id !== null) {
            throw new \InvalidArgumentException('An exercise belongs to a user or to a gym, never to both.');
        }
    }

    protected static function refuseACopyCarryingALogsLogType(Exercise $exercise): void
    {
        if ($exercise->carriesALogsLogType) {
            throw new \LogicException("Exercise #{$exercise->id} carries a log's log type and is never written.");
        }
    }

    /**
     * This exercise as one of its logs is shown and edited (#80). A log on a gym row is read by its own
     * `lift_logs.log_type`, as the gym row has none of its own or one the log wasn't made with: the copy
     * carries the log's type in memory only and is never saved. Any other row, or a log with no type,
     * gets the exercise itself.
     */
    public function forLogOfType(?string $logType): self
    {
        if ($this->gym_id === null || $logType === null || $logType === '' || $logType === $this->log_type) {
            return $this;
        }

        $copy = clone $this;
        $copy->setAttribute('log_type', $logType);
        $copy->syncOriginalAttribute('log_type');
        $copy->carriesALogsLogType = true;

        return $copy;
    }

    /**
     * This exercise as a user's new log on it is shown, validated and saved (#80 S4). A gym row goes by that
     * user's most recently logged (`logged_at`) non-empty `lift_logs.log_type` on it, as an in-memory copy
     * (`forLogOfType`); with none, or on any other row, it is the exercise itself.
     */
    public function forNewLogBy(int $userId): self
    {
        if ($this->gym_id === null) {
            return $this;
        }

        $latestLogType = $this->liftLogs()
            ->where('user_id', $userId)
            ->whereNotNull('log_type')
            ->where('log_type', '!=', '')
            ->orderByDesc('logged_at')
            ->orderByDesc('id')
            ->value('log_type');

        return $this->forLogOfType($latestLogType);
    }

    public function liftLogs()
    {
        return $this->hasMany(LiftLog::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function aliases()
    {
        return $this->hasMany(ExerciseAlias::class);
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    /**
     * Standard exercises: the rows no user and no gym owns. The one place that says what standard
     * means; app code never asks for a null `user_id` itself. The conditions are grouped, so an
     * `orWhere` after the scope doesn't reach past them.
     */
    public function scopeStandard(Builder $query): Builder
    {
        return $query->where(function (Builder $standard) {
            $standard->whereNull('user_id')->whereNull('gym_id');
        });
    }

    /**
     * Standard exercises and the given user's own, grouped.
     */
    public function scopeStandardOrOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where(function (Builder $visible) use ($userId) {
            $visible->standard()->orWhere('user_id', $userId);
        });
    }

    /**
     * Every row a new lift can be logged on: all but the gyms'. `availableToUser` gives an admin the gyms'
     * rows too, for the admin exercise list, and an athlete the gym rows a synced log of theirs landed on;
     * whatever picks, matches or names an exercise for something new adds this.
     */
    public function scopeNotGymOwned(Builder $query): Builder
    {
        return $query->whereNull('gym_id');
    }

    /**
     * Exercises whose PRs reach the feed: those with `show_in_feed` on, and every gym row. A gym row has
     * no way to turn the flag on, and a synced log never changes it.
     */
    public function scopeShownInFeed(Builder $query): Builder
    {
        return $query->where(function (Builder $shown) {
            $shown->where('show_in_feed', true)->orWhereNotNull('gym_id');
        });
    }

    /**
     * The old name of `scopeStandard`.
     */
    public function scopeGlobal(Builder $query): Builder
    {
        return $query->standard();
    }

    public function scopeUserSpecific($query, $userId)
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Scope that applies user-specific exercise filtering based on preferences
     * 
     * Global exercises are shown if:
     * 1. User has show_global_exercises enabled, OR
     * 2. User has lift logs for that exercise (even if promoted to global)
     */
    public function scopeAvailableToUser($query, $userId = null, $showGlobal = null)
    {
        $userId = $userId ?? Auth::id();
        
        if (!$userId) {
            // If no user, show no exercises at all
            return $query->whereRaw('1 = 0'); // This will return no results
        }
        
        $user = User::find($userId);
        
        if (!$user) {
            // If user doesn't exist, show no exercises
            return $query->whereRaw('1 = 0'); // This will return no results
        }
        
        // Admin users see all exercises regardless of preference: standard rows, every user's rows
        // and every gym's rows
        if ($user->hasRole('Admin')) {
            return $query->where(function ($q) {
                $q->standard()
                  ->orWhereNotNull('user_id')
                  ->orWhereNotNull('gym_id');
            })->orderByRaw('user_id IS NULL ASC');
        }
        
        // Use provided showGlobal parameter or fall back to user preference
        $shouldShowGlobal = $showGlobal !== null ? $showGlobal : $user->shouldShowGlobalExercises();
        
        // A gym's row reaches a non-admin only when they have logged on it
        $gymRowTheyLogged = function ($gymQuery) use ($userId) {
            $gymQuery->whereNotNull('gym_id')
                     ->whereHas('liftLogs', function ($logQuery) use ($userId) {
                         $logQuery->where('user_id', $userId);
                     });
        };

        if ($shouldShowGlobal) {
            // Show standard + own exercises + gym exercises they have lift logs for
            return $query->where(function ($q) use ($userId, $gymRowTheyLogged) {
                $q->standardOrOwnedBy($userId)->orWhere($gymRowTheyLogged);
            })->orderByRaw('user_id IS NULL ASC');
        } else {
            // Show only user's own exercises + standard and gym exercises they have lift logs for
            // This ensures exercises that were promoted to global remain visible
            return $query->where(function ($q) use ($userId, $gymRowTheyLogged) {
                $q->where('user_id', $userId) // User's own exercises
                  ->orWhere(function ($subQuery) use ($userId) {
                      // Standard exercises that user has lift logs for
                      $subQuery->standard()
                               ->whereHas('liftLogs', function ($logQuery) use ($userId) {
                                   $logQuery->where('user_id', $userId);
                               });
                  })
                  ->orWhere($gymRowTheyLogged);
            })->orderBy('name', 'asc');
        }
    }

    /**
     * Scope to show all exercises without any filtering (for admin operations)
     */
    public function scopeWithoutUserFiltering($query)
    {
        return $query;
    }

    /**
     * The old name of `scopeStandard`.
     */
    public function scopeOnlyGlobal(Builder $query): Builder
    {
        return $query->standard();
    }

    /**
     * Scope to force showing only user-specific exercises for a given user
     */
    public function scopeOnlyUserSpecific($query, $userId = null)
    {
        $userId = $userId ?? Auth::id();
        return $query->where('user_id', $userId);
    }

    /**
     * Scope to filter exercises whose log type uses a specific strategy type
     */
    public function scopeOfType($query, string $type)
    {
        return $query->whereIn('log_type', LogTypeTable::logTypesFor($type));
    }

    /**
     * Scope to filter banded exercises (both resistance and assistance)
     */
    public function scopeBanded($query)
    {
        return $query->whereIn('log_type', LogTypeTable::logTypesFor('banded_resistance', 'banded_assistance'));
    }

    /**
     * Scope to filter bodyweight exercises
     */
    public function scopeBodyweight($query)
    {
        return $query->whereIn('log_type', LogTypeTable::logTypesFor('bodyweight'));
    }

    /**
     * Scope to filter regular exercises
     */
    public function scopeRegular($query)
    {
        return $query->whereIn('log_type', LogTypeTable::logTypesFor('regular'));
    }

    /**
     * Scope to filter cardio exercises
     */
    public function scopeCardio($query)
    {
        return $query->whereIn('log_type', LogTypeTable::logTypesFor('cardio'));
    }

    /**
     * Scope to filter non-cardio exercises
     */
    public function scopeNonCardio($query)
    {
        return $query->whereNotIn('log_type', LogTypeTable::logTypesFor('cardio'))
                     ->orWhereNull('log_type');
    }

    /**
     * Scope to filter static hold exercises
     */
    public function scopeStaticHold($query)
    {
        return $query->whereIn('log_type', LogTypeTable::logTypesFor('static_hold'));
    }

    /**
     * A standard exercise: no user and no gym owns it.
     */
    public function isStandard(): bool
    {
        return $this->user_id === null && $this->gym_id === null;
    }

    /**
     * The old name of `isStandard`.
     */
    public function isGlobal(): bool
    {
        return $this->isStandard();
    }

    public function isGymOwned(): bool
    {
        return $this->gym_id !== null;
    }

    public function isUserOwned(): bool
    {
        return $this->user_id !== null;
    }

    /**
     * The strategy type name this exercise's log type uses (regular when it has none)
     */
    public function strategyTypeName(): string
    {
        return LogTypeTable::strategyOrFallbackFor($this->log_type);
    }

    /**
     * Check if this exercise is of a specific type
     */
    public function isType(string $type): bool
    {
        return $this->strategyTypeName() === $type;
    }

    public function isBandedResistance(): bool
    {
        return $this->strategyTypeName() === 'banded_resistance';
    }

    public function isBandedAssistance(): bool
    {
        return $this->strategyTypeName() === 'banded_assistance';
    }

    /**
     * Check if this is a banded exercise (either resistance or assistance)
     */
    public function isBanded(): bool
    {
        return in_array($this->strategyTypeName(), ['banded_resistance', 'banded_assistance']);
    }

    /**
     * Check if this is a cardio exercise
     */
    public function isCardio(): bool
    {
        return $this->strategyTypeName() === 'cardio';
    }

    /**
     * Check if this is a static hold exercise
     */
    public function isStaticHold(): bool
    {
        return $this->strategyTypeName() === 'static_hold';
    }

    /**
     * Check if this exercise supports 1RM calculation
     * Uses the strategy pattern to determine capability
     */
    public function supports1RM(): bool
    {
        return $this->getTypeStrategy()->canCalculate1RM();
    }

    /**
     * Get the chart type for this exercise
     * Uses the strategy pattern to determine chart type
     */
    public function getChartType(): string
    {
        return $this->getTypeStrategy()->getChartType();
    }

    /**
     * Get the display format for this exercise type
     * Uses the strategy pattern for consistent formatting
     */
    public function getDisplayFormat(): string
    {
        $config = $this->getTypeStrategy()->getTypeConfig();
        return $config['display_format'] ?? 'weight_lbs';
    }

    public function canBeEditedBy(User $user): bool
    {
        // Admin users can edit all exercises
        if ($user->hasRole('Admin')) {
            return true;
        }
        
        // Regular users can only edit global exercises (if admin) or their own exercises
        if ($this->isGlobal()) {
            return false; // Regular users cannot edit global exercises
        }
        return $this->user_id === $user->id;
    }

    public function canBeDeletedBy(User $user): bool
    {
        // Use preloaded lift_logs_count if available, otherwise fall back to query
        $hasLiftLogs = isset($this->lift_logs_count) 
            ? $this->lift_logs_count > 0 
            : $this->liftLogs()->exists();
            
        if ($hasLiftLogs) {
            return false; // Cannot delete if has lift logs
        }
        
        // Admin users can delete all exercises (if no lift logs)
        if ($user->hasRole('Admin')) {
            return true;
        }
        
        // Regular users can only delete global exercises (if admin) or their own exercises
        if ($this->isGlobal()) {
            return false; // Regular users cannot delete global exercises
        }
        return $this->user_id === $user->id;
    }

    /**
     * Generate a unique canonical name from an exercise name
     */
    protected static function generateUniqueCanonicalName(string $name, ?int $excludeId = null, ?int $ownerId = null): string
    {
        $baseCanonicalName = Str::slug($name, '_');
        $canonicalName = $baseCanonicalName;
        $counter = 1;

        // Keep checking until we find a unique canonical name
        while (static::canonicalNameExists($canonicalName, $excludeId, $ownerId)) {
            $canonicalName = $baseCanonicalName . '_' . $counter;
            $counter++;
        }

        return $canonicalName;
    }

    /**
     * Check if a canonical name already exists: on any live standard or user row, or on a soft-deleted
     * row of the same owner, which still holds `(owner_key, canonical_name)`. A gym's rows never count.
     */
    protected static function canonicalNameExists(string $canonicalName, ?int $excludeId = null, ?int $ownerId = null): bool
    {
        $query = static::withTrashed()
            ->notGymOwned()
            ->where('canonical_name', $canonicalName)
            ->where(function (Builder $holder) use ($ownerId) {
                $holder->whereNull('deleted_at')
                    ->orWhere(fn (Builder $own) => $ownerId === null ? $own->standard() : $own->where('user_id', $ownerId));
            });
        
        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        return $query->exists();
    }

    /**
     * Check if this exercise can be merged by an admin
     * Requirements: 2.1, 5.1, 5.5
     */
    public function canBeMergedByAdmin(): bool
    {
        // Only user exercises can be merged (not standard or gym exercises)
        if (! $this->isUserOwned()) {
            return false;
        }

        // Check if there are any compatible global target exercises
        $potentialTargets = static::onlyGlobal()
            ->where('id', '!=', $this->id)
            ->get()
            ->filter(function ($exercise) {
                return $this->isCompatibleForMerge($exercise);
            });

        return $potentialTargets->isNotEmpty();
    }

    /**
     * Check if this exercise is compatible for merging with another exercise
     * Requirements: 5.1, 5.2, 5.3
     */
    public function isCompatibleForMerge(Exercise $target): bool
    {
        // Cannot merge with itself
        if ($this->id === $target->id) {
            return false;
        }

        // For merge compatibility, we need to determine which is source and which is target
        // Only user exercises can be merged into global exercises
        $source = $this->isGlobal() ? $target : $this;
        $globalTarget = $this->isGlobal() ? $this : $target;

        // Source must be user exercise and target must be standard
        if (! $source->isUserOwned() || ! $globalTarget->isStandard()) {
            return false;
        }

        // Exercise types must be compatible for merging
        $sourceType = $source->strategyTypeName();
        $targetType = $globalTarget->strategyTypeName();
        
        // Exact match is always compatible
        if ($sourceType === $targetType) {
            return true;
        }
        
        // Special compatibility rules:
        // - Bodyweight exercises can only merge with other bodyweight exercises
        // - Different banded types (resistance vs assistance) are NOT compatible
        // - Regular exercises can merge with banded exercises (flexible band assignment)
        // - Same banded types can merge with each other
        
        if ($sourceType === 'bodyweight' || $targetType === 'bodyweight') {
            // Bodyweight exercises can only merge with other bodyweight exercises
            return $sourceType === 'bodyweight' && $targetType === 'bodyweight';
        }
        
        // Different specific banded types are not compatible
        if (($sourceType === 'banded_resistance' && $targetType === 'banded_assistance') ||
            ($sourceType === 'banded_assistance' && $targetType === 'banded_resistance')) {
            return false;
        }
        
        // Regular exercises can merge with any banded type
        // Same banded types can merge with each other
        $compatibleTypes = ['regular', 'banded_resistance', 'banded_assistance'];
        return in_array($sourceType, $compatibleTypes) && in_array($targetType, $compatibleTypes);

        return true;
    }

    /**
     * Check if the owner of this exercise has global visibility disabled
     * Only applicable for user exercises (not global exercises)
     * Requirements: 5.4
     */
    public function hasOwnerWithGlobalVisibilityDisabled(): bool
    {
        // Global exercises don't have owners
        if ($this->isGlobal()) {
            return false;
        }

        // Load the user relationship if not already loaded
        if (!$this->relationLoaded('user')) {
            $this->load('user');
        }

        // Check if the user has global exercise visibility disabled
        return $this->user && !$this->user->shouldShowGlobalExercises();
    }

    /**
     * Get the exercise type strategy for this exercise
     * Uses safe creation to ensure it never fails
     */
    public function getTypeStrategy(): ExerciseTypeInterface
    {
        return ExerciseTypeFactory::createSafe($this);
    }

    /**
     * Get the display name for this exercise for a specific user
     * Returns the user's alias if one exists, otherwise returns the exercise name
     * Requirements: 2.1, 2.2, 3.1, 3.2, 4.1, 4.2
     */
    public function getDisplayNameForUser(User $user): string
    {
        return app(\App\Services\ExerciseAliasService::class)->getDisplayName($this, $user);
    }

    public function hasAliasForUser(User $user): bool
    {
        return app(\App\Services\ExerciseAliasService::class)->hasAlias($user, $this);
    }
}
