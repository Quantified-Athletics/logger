<?php

namespace Tests\Unit\ExerciseLibrary;

use App\ExerciseLibrary\LogTypeRules;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The log type evaluator's own behaviour: how it reads a record's fields and supplied rules. Whether it
 * gives Cue's answers for the vendored rules is `LogTypeCasesTest` (#154). A record carries no log type
 * since Cue 3.0 (#132), so a `logType` in one is ignored and the rules decide.
 */
class LogTypeRulesTest extends TestCase
{
    #[Test]
    public function no_rule_produces_added_weight(): void
    {
        $this->assertNotContains('added-weight', array_column((new LogTypeRules)->rules(), 'logType'));
    }

    #[Test]
    public function a_log_type_in_the_record_is_ignored(): void
    {
        $rules = new LogTypeRules;

        $this->assertSame('dual-dumbbell', $rules->resolve(['logType' => 'bodyweight', 'equipment' => ['dumbbells']]));
        $this->assertSame('weighted-carry-2-kb', $rules->resolve(['logType' => 'timed-reps', 'motion' => 'carry', 'equipment' => ['kettlebells']]));
    }

    #[Test]
    public function a_null_or_empty_log_type_in_the_record_is_ignored(): void
    {
        $rules = new LogTypeRules;

        $this->assertSame('barbell', $rules->resolve(['logType' => null, 'equipment' => ['barbell']]));
        $this->assertSame('barbell', $rules->resolve(['logType' => '', 'equipment' => ['barbell']]));
    }

    #[Test]
    public function null_and_empty_fields_count_as_none(): void
    {
        $rules = new LogTypeRules;

        $this->assertSame('bodyweight-reps', $rules->resolve(['motion' => null, 'equipment' => null, 'kinds' => []]));
        $this->assertSame('static-hold', $rules->resolve(['motion' => 'isometric', 'equipment' => null]));
    }

    #[Test]
    public function rules_can_be_supplied_for_the_any_test_and_other_fields(): void
    {
        $rules = new LogTypeRules([
            ['logType' => 'timed-reps', 'when' => [['field' => 'laterality', 'any' => true], ['field' => 'primaryMovements', 'has' => 'pull_v']]],
            ['logType' => 'none', 'when' => []],
        ]);

        $this->assertSame('timed-reps', $rules->resolve(['laterality' => 'unilateral', 'primaryMovements' => ['pull_v', 'hinge']]));
        $this->assertSame('none', $rules->resolve(['primaryMovements' => ['pull_v']]));
        $this->assertSame('none', $rules->resolve(['laterality' => null, 'primaryMovements' => ['pull_v']]));
    }
}
