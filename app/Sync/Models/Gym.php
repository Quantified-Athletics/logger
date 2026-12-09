<?php

namespace App\Sync\Models;

use DateTimeZone;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class Gym extends Model
{
    /** The zone a gym gets when none is given; matches the `gyms.timezone` column default. */
    public const DEFAULT_TIMEZONE = 'America/Los_Angeles';

    protected $table = 'gyms';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'name',
        'timezone',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'timezone' => self::DEFAULT_TIMEZONE,
    ];

    /**
     * The gym's IANA time zone. Only a zone `DateTimeZone` accepts is stored.
     */
    protected function timezone(): Attribute
    {
        return Attribute::make(
            set: function (mixed $zone): string {
                if (! is_string($zone) || ! in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                    throw new InvalidArgumentException('A gym time zone must be an IANA zone name.');
                }

                return $zone;
            },
        );
    }
}
