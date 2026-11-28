<?php

namespace App\ExerciseLibrary;

/**
 * A record field's value as the edit form's plain text, and back. A list is comma-separated, with an
 * either-or group written `band|cable-machine`; a map is one `key=value` line per entry, `key=` for a
 * null value; a boolean is `true` or `false`. Blank text means the field is absent (`null`), and aliases
 * read blank as no aliases. Text that doesn't parse is passed on as it is, so the ops service refuses it
 * with its own message.
 */
class RecordFieldText
{
    public static function format(string $kind, mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return match ($kind) {
            RecordFields::KIND_BOOLEAN => $value ? 'true' : 'false',
            RecordFields::KIND_ALIASES, RecordFields::KIND_LIST => implode(', ', array_map(
                fn (mixed $item): string => is_array($item) ? implode('|', $item) : (string) $item,
                (array) $value,
            )),
            RecordFields::KIND_MAP => implode("\n", array_map(
                fn (string|int $key, mixed $item): string => $key.'='.($item ?? ''),
                array_keys((array) $value),
                array_values((array) $value),
            )),
            default => (string) $value,
        };
    }

    public static function parse(string $kind, ?string $text): mixed
    {
        $text = trim((string) $text);

        if ($kind === RecordFields::KIND_ALIASES) {
            return self::items($text);
        }

        if ($text === '') {
            return null;
        }

        return match ($kind) {
            RecordFields::KIND_INTEGER => ctype_digit($text) ? (int) $text : $text,
            RecordFields::KIND_BOOLEAN => match ($text) {
                'true' => true,
                'false' => false,
                default => $text,
            },
            RecordFields::KIND_LIST => array_map(
                fn (string $item): string|array => str_contains($item, '|') ? self::items($item, '|') : $item,
                self::items($text),
            ),
            RecordFields::KIND_MAP => self::map($text),
            default => $text,
        };
    }

    /**
     * Whether two values of a field are the same; a map's entries are compared in any order.
     */
    public static function same(string $kind, mixed $current, mixed $wanted): bool
    {
        if ($kind === RecordFields::KIND_MAP && is_array($current) && is_array($wanted)) {
            ksort($current);
            ksort($wanted);
        }

        return $current === $wanted;
    }

    /**
     * @return list<string>
     */
    private static function items(string $text, string $separator = ','): array
    {
        return array_values(array_filter(
            array_map('trim', explode($separator, $text)),
            fn (string $item): bool => $item !== '',
        ));
    }

    /**
     * @return array<string, string|null>|list<string>
     */
    private static function map(string $text): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text)), fn (string $line): bool => $line !== ''));
        $map = [];

        foreach ($lines as $line) {
            if (! str_contains($line, '=')) {
                return $lines;
            }

            [$key, $value] = array_map('trim', explode('=', $line, 2));
            $map[$key] = $value === '' ? null : $value;
        }

        return $map;
    }
}
