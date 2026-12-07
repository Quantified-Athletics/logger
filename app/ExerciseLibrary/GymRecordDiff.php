<?php

namespace App\ExerciseLibrary;

/**
 * What of a gym's whole exercise record is the gym's own, as Prism's `gymRecordDiff` reads it.
 *
 * On a standard id, a field is the gym's when it differs from the standard record's: an empty list and
 * a missing value are the same value, lists compare in order, and a map's entries in any order. A field
 * the gym's record leaves out, or sets to null, is never the gym's, since a gym row's null means "the
 * standard value". Nor is a list field the gym's record sets to an empty list, which means the same
 * (#106), so a gym can't empty a standard list; a non-empty list still replaces the standard's. An alias
 * is the gym's only when it isn't the standard record's name or one of its aliases, compared trimmed and
 * case-insensitively; a standard alias missing from the gym's record is not a removal. On an id no
 * standard record has, the whole record is the gym's.
 *
 * The result holds the gym's fields under their record names, in the record's field order, with
 * `aliases` always present.
 */
class GymRecordDiff
{
    /**
     * @param  array<string, mixed>  $gymRecord
     * @param  array<string, mixed>|null  $standardRecord
     * @return array<string, mixed>
     */
    public static function of(array $gymRecord, ?array $standardRecord): array
    {
        $fields = [];

        foreach (RecordFields::SETTABLE as $field => $definition) {
            if ($definition['kind'] === RecordFields::KIND_ALIASES) {
                $fields['aliases'] = $standardRecord === null
                    ? self::aliasList($gymRecord['aliases'] ?? [])
                    : self::gymAliases($gymRecord['aliases'] ?? [], $standardRecord);

                continue;
            }

            if (! array_key_exists($field, $gymRecord)) {
                continue;
            }

            $value = $gymRecord[$field];

            if ($standardRecord === null) {
                if ($value !== null) {
                    $fields[$field] = $value;
                }

                continue;
            }

            if ($value === null || self::isEmptyList($definition['kind'], $value)
                || self::same($definition['kind'], $value, $standardRecord[$field] ?? null)) {
                continue;
            }

            $fields[$field] = $value;
        }

        return $fields;
    }

    /**
     * The record's keys that are neither a record field nor `id`, in the record's order. A retired limit
     * field (`RecordFields::RETIRED_FIELDS`) isn't one of them: `of()` drops it like any key it doesn't
     * read, so a record from an un-updated Prism still saves.
     *
     * @param  array<string, mixed>  $record
     * @return list<string>
     */
    public static function unknownKeys(array $record): array
    {
        return array_values(array_filter(
            array_map('strval', array_keys($record)),
            fn (string $key): bool => $key !== 'id' && ! array_key_exists($key, RecordFields::SETTABLE)
                && ! in_array($key, RecordFields::RETIRED_FIELDS, true),
        ));
    }

    private static function isEmptyList(string $kind, mixed $value): bool
    {
        return $kind === RecordFields::KIND_LIST && $value === [];
    }

    private static function same(string $kind, mixed $gymValue, mixed $standardValue): bool
    {
        if (in_array($kind, [RecordFields::KIND_LIST, RecordFields::KIND_MAP], true)) {
            $gymValue = $gymValue === [] ? null : $gymValue;
            $standardValue = $standardValue === [] ? null : $standardValue;
        }

        return RecordFieldText::same($kind, $gymValue, $standardValue);
    }

    /**
     * @param  array<string, mixed>  $standardRecord
     * @return list<string>
     */
    private static function gymAliases(mixed $aliases, array $standardRecord): array
    {
        $taken = [];
        foreach ([$standardRecord['name'] ?? null, ...self::aliasList($standardRecord['aliases'] ?? [])] as $spelling) {
            if (is_string($spelling)) {
                $taken[self::spellingKey($spelling)] = true;
            }
        }

        $gymAliases = [];
        foreach (self::aliasList($aliases) as $alias) {
            $key = self::spellingKey($alias);
            if ($key === '' || isset($taken[$key])) {
                continue;
            }

            $taken[$key] = true;
            $gymAliases[] = trim($alias);
        }

        return $gymAliases;
    }

    /**
     * @return list<string>
     */
    private static function aliasList(mixed $aliases): array
    {
        if (! is_array($aliases)) {
            return [];
        }

        return array_values(array_filter($aliases, 'is_string'));
    }

    private static function spellingKey(string $spelling): string
    {
        return mb_strtolower(trim($spelling));
    }
}
