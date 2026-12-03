<?php

namespace Database\Factories;

use App\Models\Exercise;
use Illuminate\Database\Eloquent\Factories\Factory;
use Tests\Support\FactoryFactsForLogType;

class ExerciseFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var string
     */
    protected $model = Exercise::class;

    /**
     * Define the model's default state.
     *
     * @return array
     */
    public function definition()
    {
        return [
            'name' => $this->faker->sentence(3),
            'description' => $this->faker->paragraph,
            'equipment' => fn (array $attributes): ?array => self::hasFacts($attributes) ? null : ['barbell'],
        ];
    }

    /**
     * A `log_type` handed to the factory becomes the facts that resolve to it, on a made row too, and
     * never reaches the row: the model works its log type out from its facts (#141). The table lives under
     * `tests/` (`FactoryFactsForLogType`, #154). A log type no facts reach is dropped, and the rules decide.
     */
    public function configure(): static
    {
        return $this->afterMaking(function (Exercise $exercise): void {
            $logType = $exercise->getAttributes()['log_type'] ?? null;
            unset($exercise['log_type']);
            if (! is_string($logType) || $logType === '') {
                return;
            }

            $facts = FactoryFactsForLogType::factsThatResolveTo($exercise, $logType) ?? [];
            foreach ($facts as $column => $value) {
                $exercise->setAttribute($column, $value);
            }
        });
    }

    /**
     * Whether the caller gave the row a log type (even an empty one, which leaves the rules to decide)
     * or facts of its own; then those decide its log type, and the default barbell equipment would only
     * merge into them (#132).
     *
     * @param  array<string, mixed>  $attributes
     */
    private static function hasFacts(array $attributes): bool
    {
        if (array_key_exists('log_type', $attributes)) {
            return true;
        }

        foreach (['motion', 'kinds', 'members'] as $column) {
            if (($attributes[$column] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }
}
