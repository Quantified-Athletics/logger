<?php

namespace App\ExerciseLibrary;

/**
 * A gym row's layered record (Cue Y2): the gym's record read over its standard record. A gym diff row
 * holds only the fields that differ, null meaning "the standard value", so each field is the gym's value
 * when it holds one, else the standard's. An empty list in a list field means the standard value too
 * (#106): it keeps the standard's list. A gym-only row (no live standard record) holds its whole record.
 *
 * A field the gym's `clears` names (#160, Cue Y2a) reads as absent instead of the standard's value, unless
 * the gym also sets it: a field both cleared and set takes the set value. The record's identity and
 * spellings can't be cleared (`RecordFields::isClearable`). The layered record carries no `clears`.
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
        $clears = $gymRecord[RecordFields::CLEARS] ?? [];
        unset($gymRecord[RecordFields::CLEARS]);

        if ($standardRecord === null) {
            return $gymRecord;
        }

        $layered = $standardRecord;
        foreach ($gymRecord as $field => $value) {
            if (! array_key_exists($field, $layered) || ! self::meansTheStandardValue($field, $value)) {
                $layered[$field] = $value;
            }
        }

        foreach (is_array($clears) ? $clears : [] as $field) {
            if (is_string($field) && RecordFields::isClearable($field)
                && self::meansTheStandardValue($field, $gymRecord[$field] ?? null)) {
                unset($layered[$field]);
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
