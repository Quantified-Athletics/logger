<?php

namespace App\ExerciseLibrary;

/**
 * A gym row's layered record (Cue Y2): the gym's record read over its standard record. A gym diff row
 * holds only the fields that differ, null meaning "the standard value", so each field is the gym's value
 * when it holds one, else the standard's. An empty list in a list field means the standard value too
 * (#106): it keeps the standard's list. `logType` is the override on each side, so the layered
 * `logType` is the gym's override, else the standard's override, never the standard's resolved log type.
 * A gym-only row (no live standard record) holds its whole record.
 *
 * Pure: it reads two records in the Cue record shape and touches no database or model.
 */
class GymLayeredRecord
{
    /**
     * @param  array<string, mixed>  $gymRecord
     * @param  array<string, mixed>|null  $standardRecord
     * @return array<string, mixed>
     */
    public static function of(array $gymRecord, ?array $standardRecord): array
    {
        if ($standardRecord === null) {
            return $gymRecord;
        }

        $layered = $standardRecord;
        foreach ($gymRecord as $field => $value) {
            if (! array_key_exists($field, $layered) || ! self::meansTheStandardValue($field, $value)) {
                $layered[$field] = $value;
            }
        }

        return $layered;
    }

    private static function meansTheStandardValue(string $field, mixed $value): bool
    {
        return $value === null
            || ($value === [] && (RecordFields::SETTABLE[$field]['kind'] ?? null) === RecordFields::KIND_LIST);
    }
}
