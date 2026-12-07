<?php

namespace App\ExerciseLibrary;

/**
 * The shared exercise record's fields, each with the column that carries it on `exercises` and the
 * kind of value it holds. The record's `id` is `canonical_name`; `aliases` live in
 * `exercise_aliases`, so it has no column; `createdAt` is `record_created_at`, the one exception to the
 * snake_case rule, because `created_at` is Logger's own row timestamp and never the record's.
 *
 * The record carries no log type (Cue 3.0, #132): the rules derive it from the facts when an exercise is
 * read (`Exercise::logType()`, #141), and no column stores it. An op or a gym record that sends `logType`
 * is refused with `LOG_TYPE_REFUSAL`.
 */
class RecordFields
{
    public const KIND_STRING = 'string';

    public const KIND_INTEGER = 'integer';

    public const KIND_BOOLEAN = 'boolean';

    public const KIND_LIST = 'list';

    public const KIND_MAP = 'map';

    public const KIND_TIMESTAMP = 'timestamp';

    public const KIND_ALIASES = 'aliases';

    /**
     * Why a record that sends `logType` is refused.
     */
    public const LOG_TYPE_REFUSAL = 'logType is not a record field: the rules derive the log type from the equipment, motion and kinds (Cue 3.0).';

    /**
     * The limit fields of Cue 3.0, which Cue 4.0 replaced (#160). An op that sets one is refused as an
     * unknown field; a gym record from an un-updated Prism may still carry them, and they are dropped.
     */
    public const RETIRED_FIELDS = ['maxPerWeek', 'repeatCooldown', 'suggestionCount', 'suggestionPeriod'];

    /**
     * The gym record's key for the record fields whose standard value the gym removes (#160,
     * `docs/cue.md` §15.7 Y2a). It is layer metadata, not a record field: a gym row stores it in
     * `cleared_fields`, and a standard record never carries it.
     */
    public const CLEARS = 'clears';

    /**
     * The fields a gym can never clear: the record's identity and spellings.
     */
    public const UNCLEARABLE = ['id', 'name', 'aliases', 'formerIds'];

    /**
     * Every field an op may set, in the record's order, with its column and kind. An integer field names
     * the whole numbers it may hold (`min`, `max`). The limits are Cue 4.0's (#160, `docs/cue.md` §15.9):
     * `maxPerWeek`, `repeatCooldown`, `suggestionCount` and `suggestionPeriod` are no longer fields.
     *
     * @var array<string, array{column: string|null, kind: string, min?: int, max?: int}>
     */
    public const SETTABLE = [
        'name' => ['column' => 'name', 'kind' => self::KIND_STRING],
        'aliases' => ['column' => null, 'kind' => self::KIND_ALIASES],
        'formerIds' => ['column' => 'former_ids', 'kind' => self::KIND_LIST],
        'equipment' => ['column' => 'equipment', 'kind' => self::KIND_LIST],
        'primaryMuscles' => ['column' => 'primary_muscles', 'kind' => self::KIND_LIST],
        'coreMuscles' => ['column' => 'core_muscles', 'kind' => self::KIND_LIST],
        'regionsLoaded' => ['column' => 'regions_loaded', 'kind' => self::KIND_MAP],
        'primaryMovements' => ['column' => 'primary_movements', 'kind' => self::KIND_LIST],
        'coreMovements' => ['column' => 'core_movements', 'kind' => self::KIND_LIST],
        'motion' => ['column' => 'motion', 'kind' => self::KIND_STRING],
        'modalities' => ['column' => 'modalities', 'kind' => self::KIND_LIST],
        'kinds' => ['column' => 'kinds', 'kind' => self::KIND_LIST],
        'laterality' => ['column' => 'laterality', 'kind' => self::KIND_STRING],
        'families' => ['column' => 'families', 'kind' => self::KIND_LIST],
        'category' => ['column' => 'category', 'kind' => self::KIND_STRING],
        'weeklyLimit' => ['column' => 'weekly_limit', 'kind' => self::KIND_INTEGER, 'min' => 1, 'max' => 99],
        'programLimit' => ['column' => 'program_limit', 'kind' => self::KIND_INTEGER, 'min' => 1, 'max' => 99],
        'minWeeksBetween' => ['column' => 'min_weeks_between', 'kind' => self::KIND_INTEGER, 'min' => 0, 'max' => 99],
        'suggestable' => ['column' => 'suggestable', 'kind' => self::KIND_BOOLEAN],
        'video' => ['column' => 'video', 'kind' => self::KIND_STRING],
        'generatorEligible' => ['column' => 'generator_eligible', 'kind' => self::KIND_BOOLEAN],
        'historicReps' => ['column' => 'historic_reps', 'kind' => self::KIND_LIST],
        'modifier' => ['column' => 'modifier', 'kind' => self::KIND_STRING],
        'createdAt' => ['column' => 'record_created_at', 'kind' => self::KIND_TIMESTAMP],
        'members' => ['column' => 'members', 'kind' => self::KIND_LIST],
        'bucket' => ['column' => 'bucket', 'kind' => self::KIND_STRING],
        'tags' => ['column' => 'tags', 'kind' => self::KIND_LIST],
    ];

    /**
     * The export's keys after `canonical_name`, in the record's order: every column, with `aliases`
     * in its place.
     *
     * @return list<string>
     */
    public static function exportKeys(): array
    {
        return array_map(
            fn (array $field): string => $field['column'] ?? 'aliases',
            array_values(self::SETTABLE),
        );
    }

    /**
     * Whether an integer fits its field's range. A field with no range takes any whole number from 0.
     *
     * @param  array{column: string|null, kind: string, min?: int, max?: int}  $definition
     */
    public static function inRange(array $definition, int $value): bool
    {
        return $value >= ($definition['min'] ?? 0) && $value <= ($definition['max'] ?? PHP_INT_MAX);
    }

    /**
     * Whether a gym may clear the field: a record field other than the record's identity and spellings.
     */
    public static function isClearable(string $field): bool
    {
        return array_key_exists($field, self::SETTABLE) && ! in_array($field, self::UNCLEARABLE, true);
    }
}
