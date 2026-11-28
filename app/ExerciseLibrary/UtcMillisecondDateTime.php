<?php

namespace App\ExerciseLibrary;

use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;

/**
 * A UTC date and time kept to the millisecond (`Y-m-d H:i:s.v`), which the model-wide date format
 * would cut to the second.
 *
 * @implements CastsAttributes<Carbon|null, DateTimeInterface|string|null>
 */
class UtcMillisecondDateTime implements CastsAttributes
{
    private const FORMAT = 'Y-m-d H:i:s.v';

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse((string) $value, 'UTC');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $dateTime = $value instanceof DateTimeInterface ? Date::instance($value) : Carbon::parse((string) $value);

        return $dateTime->copy()->utc()->format(self::FORMAT);
    }
}
