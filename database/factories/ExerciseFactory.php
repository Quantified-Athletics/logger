<?php

namespace Database\Factories;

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
