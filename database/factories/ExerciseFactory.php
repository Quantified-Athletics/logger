<?php

namespace Database\Factories;

use App\ExerciseLibrary\ExerciseLogTypeMaterialiser;
use App\Models\Exercise;
use Illuminate\Database\Eloquent\Factories\Factory;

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
            'log_type' => fn (array $attributes): ?string => self::hasFacts($attributes) ? null : 'barbell',
        ];
    }

    /**
     * A `log_type` handed to the factory becomes the facts that resolve to it, on a made row too, since
     * the model works its log type out from its facts (#141). A log type no facts reach is dropped, and
     * the rules decide.
     */
    public function configure(): static
    {
        return $this->afterMaking(function (Exercise $exercise): void {
            $logType = $exercise->getAttributes()['log_type'] ?? null;
            if (! is_string($logType) || $logType === '') {
                return;
            }

            $facts = app(ExerciseLogTypeMaterialiser::class)->factsThatResolveTo($exercise, $logType) ?? [];
            foreach ($facts as $column => $value) {
                $exercise->setAttribute($column, $value);
            }
        });
    }

    /**
     * Whether the caller gave the row facts of its own; then the rules decide its log type, and the
     * default `barbell` would only merge into them (#132).
     *
     * @param  array<string, mixed>  $attributes
     */
    private static function hasFacts(array $attributes): bool
    {
        foreach (['equipment', 'motion', 'kinds', 'members'] as $column) {
            if (($attributes[$column] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }
}
