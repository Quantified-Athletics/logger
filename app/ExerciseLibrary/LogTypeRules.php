<?php

namespace App\ExerciseLibrary;

use RuntimeException;

/**
 * Works out a record's log type from the shared log type rules, Logger's byte-equal copy at
 * `database/data/cue/log_type_rules.json` (Cue §15.6 L0). A record's resolved log type is its `logType`
 * (an override) when it has one, else the `logType` of the first rule whose `when` conditions all hold.
 *
 * Pure: it reads a record in the Cue record shape (`equipment`, `motion`, `kinds`, …) and touches no
 * database or model. A condition names one field and one test, `any`, `has`, `anyOf` or `lacks`, as in
 * `patterns.json` (Cue M3). A single-valued field counts as a list of one, an absent or null field as
 * none, and an item that is itself a list (an either-or group of equipment) counts all its values.
 */
class LogTypeRules
{
    public const RULES_PATH = 'database/data/cue/log_type_rules.json';

    /**
     * @param  list<array{logType: string, when: list<array<string, mixed>>}>|null  $rules  the rules in order; null reads the registry
     */
    public function __construct(private ?array $rules = null) {}

    /**
     * The record's override when it has one, else its derived log type.
     *
     * @param  array<string, mixed>  $record
     */
    public function resolve(array $record): string
    {
        $override = $record['logType'] ?? null;
        if (is_string($override) && $override !== '') {
            return $override;
        }

        return $this->derive($record);
    }

    /**
     * The log type of the first rule that holds for the record, ignoring any override.
     *
     * @param  array<string, mixed>  $record
     */
    public function derive(array $record): string
    {
        foreach ($this->rules() as $rule) {
            if ($this->holds($rule['when'], $record)) {
                return $rule['logType'];
            }
        }

        throw new RuntimeException('No log type rule holds for the record; the last rule must have no conditions.');
    }

    /**
     * @return list<array{logType: string, when: list<array<string, mixed>>}>
     */
    public function rules(): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }

        $path = dirname(__DIR__, 2).'/'.self::RULES_PATH;
        $registry = json_decode((string) file_get_contents($path), true);
        if (! is_array($registry) || ! is_array($registry['rules'] ?? null)) {
            throw new RuntimeException('The log type rules at '.self::RULES_PATH.' are unreadable.');
        }

        return $this->rules = array_values($registry['rules']);
    }

    /**
     * @param  list<array<string, mixed>>  $conditions
     * @param  array<string, mixed>  $record
     */
    private function holds(array $conditions, array $record): bool
    {
        foreach ($conditions as $condition) {
            if (! $this->conditionHolds($condition, $this->valuesOf($record[$condition['field']] ?? null))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $condition
     * @param  list<string>  $values
     */
    private function conditionHolds(array $condition, array $values): bool
    {
        return match (true) {
            array_key_exists('any', $condition) => $values !== [],
            array_key_exists('has', $condition) => in_array($condition['has'], $values, true),
            array_key_exists('anyOf', $condition) => array_intersect($condition['anyOf'], $values) !== [],
            array_key_exists('lacks', $condition) => ! in_array($condition['lacks'], $values, true),
            default => throw new RuntimeException('A log type rule condition on '.$condition['field'].' names no test.'),
        };
    }

    /**
     * A field's values as a flat list: null is none, a single value a list of one, and an item that is a
     * list contributes all its values.
     *
     * @return list<string>
     */
    private function valuesOf(mixed $field): array
    {
        if ($field === null) {
            return [];
        }

        $values = [];
        foreach (is_array($field) ? $field : [$field] as $item) {
            foreach (is_array($item) ? $item : [$item] as $value) {
                if ($value !== null) {
                    $values[] = (string) $value;
                }
            }
        }

        return $values;
    }
}
