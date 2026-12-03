<?php

namespace Tests\Unit\ExerciseLibrary;

use App\ExerciseLibrary\LogTypeRules;
use App\Services\ExerciseTypes\BaseExerciseType;
use App\Services\ExerciseTypes\LogTypeTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FactoryFactsForLogType;
use Tests\TestCase;

/**
 * #154 S4: the table the exercise factory turns a `log_type` into facts with lives under `tests/`
 * (decision 6), and every row of it gives its log type under the vendored rules. The form message's
 * sample exercise has facts that give each exercise type's log type.
 */
class FactoryFactsForLogTypeTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function rows(): array
    {
        $rows = [];
        foreach (FactoryFactsForLogType::TABLE as $logType => $facts) {
            $rows[$logType] = [$logType, $facts];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    #[Test]
    #[DataProvider('rows')]
    public function every_row_gives_its_log_type_under_the_vendored_rules(string $logType, array $facts): void
    {
        $this->assertSame($logType, (new LogTypeRules)->resolve($facts));
    }

    #[Test]
    public function the_table_covers_every_log_type_some_facts_reach(): void
    {
        $this->assertCount(22, FactoryFactsForLogType::TABLE);
        $this->assertArrayNotHasKey('barbell-complex', FactoryFactsForLogType::TABLE);
        $this->assertArrayNotHasKey('added-weight', FactoryFactsForLogType::TABLE);
    }

    #[Test]
    public function the_form_message_sample_gives_each_exercise_types_log_type(): void
    {
        $exerciseTypes = array_keys(config('log_types.from_exercise_type'));
        $this->assertNotEmpty($exerciseTypes);

        foreach ($exerciseTypes as $exerciseType) {
            $this->assertSame(
                LogTypeTable::logTypeForExerciseType($exerciseType),
                (new LogTypeRules)->resolve(BaseExerciseType::formMessageSampleFacts($exerciseType)),
                $exerciseType,
            );
        }
    }
}
