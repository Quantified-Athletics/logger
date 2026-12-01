<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\User;
use App\Services\ExerciseMergeService;
use App\Sync\Services\ExerciseResolverService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Applies an exercise-library ops file (`{ "ops": [{ "op", "id", "set"?, "into"?, "reason" }] }`) to
 * Logger's standard exercises (`user_id` null, not soft-deleted). Every op is checked before anything
 * is written, and a refused file writes nothing. Every `add` and `update` applies in file order, then
 * every `merge`. A second run of the same file changes nothing. Each change is logged with the op's
 * `reason` as its activity description, next to the old values, and every op that changes a record
 * writes one row to the change history (#53) in the same transaction. An op that changes nothing writes
 * no row, so a second run leaves the library version where it was. An op that sets `logType` is
 * refused: the record carries no log type (Cue 3.0, #132).
 */
class ExerciseLibraryOpsService
{
    private const OPS = ['add', 'update', 'merge'];

    public function __construct(
        private CategoryRegistry $categories,
        private ExerciseMergeService $mergeService,
        private ExerciseLibraryHistoryService $history,
        private ExerciseResolverService $resolver,
    ) {}

    /**
     * Read and decode an ops file.
     *
     * @return array<mixed>
     */
    public function readOpsFile(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new ExerciseLibraryOpsRefusedException(["The ops file {$path} does not exist or is unreadable."]);
        }

        $document = json_decode((string) file_get_contents($path), true);
        if (! is_array($document)) {
            throw new ExerciseLibraryOpsRefusedException(["The ops file {$path} is not a JSON object."]);
        }

        return $document;
    }

    /**
     * Apply the ops, or with `$check` prove they would apply and roll every write back. The history
     * rows carry `$source` and `$user`. The source defaults to `migration` because the #42 data
     * migration calls this without one; every other caller passes its own. When work that runs once the
     * ops commit fails (the PR rebuild of #96), the ops stay written and
     * `ExerciseLibraryOpsAppliedException` says so.
     *
     * An op that sets `logType` is refused (#132), except from source `migration`: the data migrations
     * from before Cue 3.0 replay files written when the record had a log type, so their ops drop it and
     * the rules decide. Neither the API nor the command can send that source.
     *
     * @param  array<mixed>  $document
     * @return array{added: int, updated: int, merged: int, already_merged: int, unchanged: int}
     */
    public function apply(
        array $document,
        bool $check = false,
        ExerciseLibraryChangeSource $source = ExerciseLibraryChangeSource::Migration,
        ?User $user = null,
    ): array {
        $ops = $this->opsFrom($document);
        if ($source === ExerciseLibraryChangeSource::Migration) {
            $ops = array_map($this->withoutLogType(...), $ops);
        }

        $refusals = $this->refusals($ops);
        if ($refusals !== []) {
            throw new ExerciseLibraryOpsRefusedException(
                array_column($refusals, 'reason'),
                array_column($refusals, 'index'),
            );
        }

        DB::beginTransaction();
        $level = DB::transactionLevel();

        try {
            $report = $this->applyOps($ops, $source, $user);
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        if ($check) {
            DB::rollBack();

            return $report;
        }

        try {
            DB::commit();
        } catch (Throwable $exception) {
            if (DB::transactionLevel() >= $level) {
                throw $exception;
            }

            throw new ExerciseLibraryOpsAppliedException($report, $exception);
        }

        return $report;
    }

    /**
     * Make a user's or a gym's exercise a standard record as one `add` op: the record's `id` is the row's
     * `canonical_name`, and its fields are every record field the row already holds. The same row
     * becomes standard (`user_id`, `gym_id` and `retired_at` null), so everything logged on it stays where
     * it is. Refused when the op is, or when another standard exercise already holds the id or one of the
     * aliases.
     */
    public function promote(Exercise $exercise, string $reason, ExerciseLibraryChangeSource $source, ?User $user = null): void
    {
        $op = ['op' => 'add', 'id' => $exercise->canonical_name, 'set' => $this->heldFields($exercise), 'reason' => $reason];

        $refusals = $this->refusals([$op]);
        if ($refusals === []) {
            $refusals = array_map(
                fn (string $held): array => ['index' => 0, 'reason' => "Op #0 ({$op['id']}): {$held}"],
                $this->heldByStandardExercises($op['id'], $op['set']['aliases'] ?? []),
            );
        }
        if ($refusals !== []) {
            throw new ExerciseLibraryOpsRefusedException(
                array_column($refusals, 'reason'),
                array_column($refusals, 'index'),
            );
        }

        DB::beginTransaction();

        try {
            $exercise->user_id = null;
            $exercise->gym_id = null;
            $exercise->retired_at = null;
            $this->applyOps([$op], $source, $user, $exercise);
        } catch (Throwable $exception) {
            DB::rollBack();
            $exercise->refresh();

            throw $exception;
        }

        DB::commit();
    }

    /**
     * What standard exercises already hold of a record about to join them: its id, as their
     * `canonical_name` or a former id, and its aliases, compared without case as log matching does.
     *
     * @param  list<string>  $aliasNames
     * @return list<string>
     */
    private function heldByStandardExercises(string $id, array $aliasNames): array
    {
        $held = [];

        if ($this->standardRows($id) > 0) {
            $held[] = "a standard exercise already has canonical_name {$id}.";
        }

        if (Exercise::onlyTrashed()->standard()->where('canonical_name', $id)->exists()) {
            $held[] = "a removed standard exercise still holds canonical_name {$id}.";
        }

        $formerHolder = $this->resolver->findStandardExerciseByFormerId($id);
        if ($formerHolder !== null) {
            $held[] = "{$formerHolder->canonical_name} already holds {$id} as a former id.";
        }

        foreach ($aliasNames as $aliasName) {
            $alias = ExerciseAlias::query()
                ->whereNull('user_id')
                ->whereRaw('LOWER(alias_name) = ?', [strtolower($aliasName)])
                ->whereHas('exercise', fn ($query) => $query->standard())
                ->first();
            if ($alias !== null) {
                $held[] = "{$alias->exercise->canonical_name} already holds the alias {$aliasName}.";
            }
        }

        return $held;
    }

    /**
     * Every record field the exercise holds a value for, under its record name.
     *
     * @return array<string, mixed>
     */
    private function heldFields(Exercise $exercise): array
    {
        $record = $this->history->record($exercise);
        unset($record['id']);

        return array_filter($record, fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * The op without a `logType` in its `set`.
     *
     * @param  array<mixed>  $op
     * @return array<mixed>
     */
    private function withoutLogType(array $op): array
    {
        if (isset($op['set']) && is_array($op['set'])) {
            unset($op['set']['logType']);
        }

        return $op;
    }

    /**
     * @param  array<mixed>  $document
     * @return list<array<mixed>>
     */
    private function opsFrom(array $document): array
    {
        $ops = $document['ops'] ?? null;
        if (! is_array($ops) || ! array_is_list($ops)) {
            throw new ExerciseLibraryOpsRefusedException(['The ops file has no "ops" list.']);
        }

        foreach ($ops as $index => $op) {
            if (! is_array($op) || ($op !== [] && array_is_list($op))) {
                throw new ExerciseLibraryOpsRefusedException(["Op #{$index} is not an object."], [$index]);
            }
        }

        return $ops;
    }

    /**
     * Every reason the ops can't apply, checked against the database as it stands, each with the
     * index of the op it refuses.
     *
     * @param  list<array<mixed>>  $ops
     * @return list<array{index: int, reason: string}>
     */
    private function refusals(array $ops): array
    {
        $addedIds = [];
        $mergedIds = [];

        foreach ($ops as $op) {
            if (($op['op'] ?? null) === 'add' && is_string($op['id'] ?? null)) {
                $addedIds[$op['id']] = true;
            }
            if (($op['op'] ?? null) === 'merge' && is_string($op['id'] ?? null)) {
                $mergedIds[$op['id']] = true;
            }
        }

        $refusals = [];
        foreach ($ops as $index => $op) {
            foreach ($this->opRefusals($index, $op, $addedIds, $mergedIds) as $reason) {
                $refusals[] = ['index' => $index, 'reason' => $reason];
            }
        }

        return $refusals;
    }

    /**
     * @param  array<mixed>  $op
     * @param  array<string, true>  $addedIds
     * @param  array<string, true>  $mergedIds
     * @return list<string>
     */
    private function opRefusals(int $index, array $op, array $addedIds, array $mergedIds): array
    {
        $refusals = [];
        $id = $op['id'] ?? null;
        $label = is_string($id) ? "Op #{$index} ({$id})" : "Op #{$index}";
        $kind = $op['op'] ?? null;

        if (! in_array($kind, self::OPS, true)) {
            return ["{$label}: unknown op ".json_encode($kind).'; an op is add, update or merge.'];
        }

        if (! is_string($id) || trim($id) === '') {
            return ["{$label}: has no id."];
        }

        if (! is_string($op['reason'] ?? null) || trim($op['reason']) === '') {
            $refusals[] = "{$label}: has no reason; every op needs one.";
        }

        if ($kind === 'merge') {
            return [...$refusals, ...$this->mergeRefusals($op, $label, $addedIds, $mergedIds)];
        }

        $set = $op['set'] ?? [];
        if (! is_array($set) || ($set !== [] && array_is_list($set))) {
            return [...$refusals, "{$label}: set is not an object."];
        }

        array_push($refusals, ...$this->setRefusals($set, $label));

        $rows = $this->standardRows($id);
        if ($rows > 1) {
            $refusals[] = "{$label}: more than one standard exercise has canonical_name {$id}.";
        }

        if ($kind === 'update' && $rows === 0 && ! isset($addedIds[$id])) {
            $refusals[] = "{$label}: no standard exercise has canonical_name {$id}.";
        }

        if ($kind === 'add' && $rows === 0 && ! isset($set['name'])) {
            $refusals[] = "{$label}: an add needs name.";
        }

        return $refusals;
    }

    /**
     * @param  array<mixed>  $op
     * @param  array<string, true>  $addedIds
     * @param  array<string, true>  $mergedIds
     * @return list<string>
     */
    private function mergeRefusals(array $op, string $label, array $addedIds, array $mergedIds): array
    {
        $id = $op['id'];
        $into = $op['into'] ?? null;

        if (array_key_exists('set', $op)) {
            return ["{$label}: a merge sets no fields."];
        }

        if (! is_string($into) || trim($into) === '') {
            return ["{$label}: a merge needs into."];
        }

        if ($into === $id) {
            return ["{$label}: cannot merge {$id} into itself."];
        }

        if (isset($mergedIds[$into])) {
            return ["{$label}: its target {$into} is itself merged away."];
        }

        $refusals = [];
        $targetRows = $this->standardRows($into);
        if ($targetRows > 1) {
            $refusals[] = "{$label}: more than one standard exercise has canonical_name {$into}.";
        }
        if ($targetRows === 0 && ! isset($addedIds[$into])) {
            $refusals[] = "{$label}: no standard exercise has canonical_name {$into} to merge into.";
        }

        $sourceRows = $this->standardRows($id);
        if ($sourceRows > 1) {
            $refusals[] = "{$label}: more than one standard exercise has canonical_name {$id}.";
        }
        if ($sourceRows === 0 && ! $this->alreadyMerged($id, $into)) {
            $refusals[] = "{$label}: no standard exercise has canonical_name {$id} to merge.";
        }

        return $refusals;
    }

    /**
     * @param  array<mixed>  $set
     * @return list<string>
     */
    private function setRefusals(array $set, string $label): array
    {
        $refusals = [];

        foreach ($set as $field => $value) {
            if ($field === 'logType') {
                $refusals[] = "{$label}: ".RecordFields::LOG_TYPE_REFUSAL;

                continue;
            }

            $definition = RecordFields::SETTABLE[$field] ?? null;
            if ($definition === null) {
                $refusals[] = "{$label}: {$field} is not a field an op can set.";

                continue;
            }

            if ($field === 'category' && $value !== null) {
                if (! is_string($value) || ! $this->categories->contains($value)) {
                    $refusals[] = "{$label}: category ".json_encode($value).' is not in '.CategoryRegistry::REGISTRY_PATH.'.';
                }

                continue;
            }

            if ($value === null) {
                if ($field === 'name') {
                    $refusals[] = "{$label}: name cannot be removed.";
                }

                continue;
            }

            if (! $this->valueFits($definition['kind'], $value)) {
                $refusals[] = "{$label}: {$field} holds ".json_encode($value).", not a {$definition['kind']}.";
            }
        }

        return $refusals;
    }

    private function valueFits(string $kind, mixed $value): bool
    {
        return match ($kind) {
            RecordFields::KIND_STRING => is_string($value) && $value !== '',
            RecordFields::KIND_INTEGER => is_int($value) && $value >= 0,
            RecordFields::KIND_BOOLEAN => is_bool($value),
            RecordFields::KIND_TIMESTAMP => is_string($value) && strtotime($value) !== false,
            RecordFields::KIND_ALIASES => $this->isListOfStrings($value),
            RecordFields::KIND_LIST => is_array($value) && array_is_list($value)
                && array_filter($value, fn (mixed $item): bool => ! $this->isListItem($item)) === [],
            RecordFields::KIND_MAP => is_array($value) && ($value === [] || ! array_is_list($value))
                && array_filter($value, fn (mixed $item): bool => $item !== null && ! is_string($item)) === [],
            default => false,
        };
    }

    /**
     * A list item is a value, or an either-or group of values (`[["band", "cable-machine"], "wall"]`).
     */
    private function isListItem(mixed $item): bool
    {
        return (is_string($item) && $item !== '') || ($this->isListOfStrings($item) && $item !== []);
    }

    private function isListOfStrings(mixed $value): bool
    {
        return is_array($value) && array_is_list($value)
            && array_filter($value, fn (mixed $item): bool => ! is_string($item) || $item === '') === [];
    }

    /**
     * `$promoted` is the user's or gym's row an `add` of its `canonical_name` lands on, in place of a new row.
     *
     * @param  list<array<mixed>>  $ops
     * @return array{added: int, updated: int, merged: int, already_merged: int, unchanged: int}
     */
    private function applyOps(array $ops, ExerciseLibraryChangeSource $changeSource, ?User $user, ?Exercise $promoted = null): array
    {
        $report = ['added' => 0, 'updated' => 0, 'merged' => 0, 'already_merged' => 0, 'unchanged' => 0];

        $mergedInto = [];
        foreach ($ops as $op) {
            if ($op['op'] === 'merge') {
                $mergedInto[$op['into']][] = $op['id'];
            }
        }

        foreach ($ops as $op) {
            if ($op['op'] === 'merge') {
                continue;
            }

            $exercise = $this->standardRow($op['id']);
            $isNew = $exercise === null;
            $before = $isNew ? null : $this->history->record($exercise);
            $exercise ??= $promoted?->canonical_name === $op['id']
                ? $promoted
                : new Exercise(['canonical_name' => $op['id'], 'user_id' => null]);

            $set = $op['set'] ?? [];
            if (array_key_exists('formerIds', $set)) {
                $set['formerIds'] = $this->keepingMergedIds($set['formerIds'] ?? [], $mergedInto[$op['id']] ?? []);
            }

            $changed = $this->applySet($exercise, $set, $op['reason']);
            $report[$isNew ? 'added' : ($changed ? 'updated' : 'unchanged')]++;

            if ($changed) {
                $this->history->write(
                    $isNew ? 'add' : 'update',
                    $exercise->canonical_name,
                    $before,
                    $this->history->record($exercise),
                    null,
                    $op['reason'],
                    $changeSource,
                    $user,
                );
            }
        }

        $setsAliases = [];
        foreach ($ops as $op) {
            if ($op['op'] !== 'merge' && array_key_exists('aliases', $op['set'] ?? [])) {
                $setsAliases[$op['id']] = true;
            }
        }

        foreach ($ops as $op) {
            if ($op['op'] !== 'merge') {
                continue;
            }

            $source = $this->standardRow($op['id']);
            $target = $this->standardRow($op['into']);
            if ($source === null) {
                $report['already_merged']++;

                continue;
            }

            $before = $this->history->record($source);
            $mergeLog = $this->mergeService->mergeStandardExercise($source, $target, $op['reason'], isset($setsAliases[$op['into']]));

            $formerIds = $target->former_ids ?? [];
            if (! in_array($source->canonical_name, $formerIds, true)) {
                $formerIds[] = $source->canonical_name;
            }
            $this->applySet($target, ['formerIds' => $formerIds], $op['reason']);

            activity()
                ->performedOn($target)
                ->event('merged')
                ->withProperties(['merged' => $source->canonical_name, 'exercise_merge_log_id' => $mergeLog->id])
                ->log($op['reason']);

            $this->history->write('merge', $source->canonical_name, $before, $this->history->record($target), $target->canonical_name, $op['reason'], $changeSource, $user);

            $report['merged']++;
        }

        return $report;
    }

    /**
     * The ids this file merges into a record stay in its `formerIds` when the same file sets that
     * field without them; otherwise a second run would drop the ids the first run's merges added.
     *
     * @param  list<mixed>  $formerIds
     * @param  list<string>  $mergedIds
     * @return list<mixed>
     */
    private function keepingMergedIds(array $formerIds, array $mergedIds): array
    {
        return [...$formerIds, ...array_values(array_diff($mergedIds, array_filter($formerIds, 'is_string')))];
    }

    /**
     * Set the op's fields on the exercise and log what changed, old values included, under the reason.
     * The log type the save resolves (#81) is logged with them.
     *
     * @param  array<string, mixed>  $set
     * @return bool whether anything changed
     */
    private function applySet(Exercise $exercise, array $set, string $reason): bool
    {
        $isNew = ! $exercise->exists;

        foreach ($set as $field => $value) {
            $definition = RecordFields::SETTABLE[$field];

            match ($definition['kind']) {
                RecordFields::KIND_ALIASES => null,
                RecordFields::KIND_TIMESTAMP => $exercise->setAttribute($definition['column'], $value === null ? null : Carbon::parse($value)),
                RecordFields::KIND_LIST => $exercise->setAttribute($definition['column'], $value === [] ? null : $value),
                RecordFields::KIND_MAP => $this->setMap($exercise, $definition['column'], $value),
                default => $exercise->setAttribute($definition['column'], $value),
            };
        }

        $dirty = array_keys($exercise->getDirty());
        $old = [];
        $new = [];
        foreach ($dirty as $column) {
            $old[$column] = $isNew ? null : $exercise->getOriginal($column);
            $new[$column] = $exercise->getAttribute($column);
        }

        $exercise->disableLogging();
        $exercise->save();
        $exercise->enableLogging();

        foreach (['log_type', 'log_type_override'] as $column) {
            if (! array_key_exists($column, $new) && $exercise->wasChanged($column)) {
                $old[$column] = $isNew ? null : $exercise->getPrevious()[$column] ?? null;
                $new[$column] = $exercise->getAttribute($column);
            }
        }

        if (array_key_exists('aliases', $set)) {
            $oldAliases = $this->standardAliasNames($exercise);
            $newAliases = $this->syncStandardAliases($exercise, $set['aliases'] ?? []);
            if ($oldAliases !== $newAliases) {
                $old['aliases'] = $oldAliases;
                $new['aliases'] = $newAliases;
            }
        }

        if ($new === [] && ! $isNew) {
            return false;
        }

        activity()
            ->performedOn($exercise)
            ->event($isNew ? 'created' : 'updated')
            ->withProperties($isNew ? ['attributes' => $new] : ['attributes' => $new, 'old' => $old])
            ->log($reason);

        return true;
    }

    /**
     * Set a map column unless it already holds the same entries. MySQL's JSON columns return keys in
     * their own order, and Eloquent's dirty check would read that order as a change.
     *
     * @param  array<string, string|null>|null  $map
     */
    private function setMap(Exercise $exercise, string $column, ?array $map): void
    {
        $map = $map === [] ? null : $map;
        $current = $exercise->getAttribute($column);

        if (is_array($current) && $map !== null) {
            $sortedCurrent = $current;
            $sortedMap = $map;
            ksort($sortedCurrent);
            ksort($sortedMap);

            if ($sortedCurrent === $sortedMap) {
                return;
            }
        }

        $exercise->setAttribute($column, $map);
    }

    /**
     * Make the exercise's standard aliases exactly the given names; user aliases stay.
     *
     * @param  list<string>  $aliasNames
     * @return list<string> the standard alias names after the sync
     */
    private function syncStandardAliases(Exercise $exercise, array $aliasNames): array
    {
        $wanted = array_values(array_unique($aliasNames));

        $existing = ExerciseAlias::query()->where('exercise_id', $exercise->id)->whereNull('user_id')->get();
        foreach ($existing as $alias) {
            if (! in_array($alias->alias_name, $wanted, true)) {
                $alias->delete();
            }
        }

        $kept = $existing->pluck('alias_name')->all();
        foreach ($wanted as $aliasName) {
            if (! in_array($aliasName, $kept, true)) {
                ExerciseAlias::create(['user_id' => null, 'exercise_id' => $exercise->id, 'alias_name' => $aliasName]);
            }
        }

        return $this->standardAliasNames($exercise);
    }

    /**
     * @return list<string>
     */
    private function standardAliasNames(Exercise $exercise): array
    {
        return ExerciseAlias::query()
            ->where('exercise_id', $exercise->id)
            ->whereNull('user_id')
            ->orderBy('alias_name')
            ->pluck('alias_name')
            ->all();
    }

    private function alreadyMerged(string $id, string $into): bool
    {
        $target = $this->standardRow($into);

        return $target !== null && in_array($id, $target->former_ids ?? [], true);
    }

    private function standardRows(string $canonicalName): int
    {
        return Exercise::query()->global()->where('canonical_name', $canonicalName)->count();
    }

    private function standardRow(string $canonicalName): ?Exercise
    {
        return Exercise::query()->global()->where('canonical_name', $canonicalName)->first();
    }
}
