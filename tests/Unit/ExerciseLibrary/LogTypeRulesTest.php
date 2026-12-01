<?php

namespace Tests\Unit\ExerciseLibrary;

use App\ExerciseLibrary\LogTypeRegistry;
use App\ExerciseLibrary\LogTypeRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * M2 S2 (#81): the log type rules and their pure evaluator. Logger's copy of the rules is byte-equal to
 * the root's Cue registry, and the evaluator answers every case of the root's
 * `contracts/cue/vectors/log-type-rules.json`. L-043 to L-046 once held an override; a record carries no
 * log type since Cue 3.0 (#132), so a `logType` in one is ignored and the rules decide.
 */
class LogTypeRulesTest extends TestCase
{
    private const RULES_SHA256 = 'b0fc5a43582268a61ac9b9411e942445d35ae461e9bbc9f0f7098432f150fee6';

    private const LOG_TYPES_SHA256 = 'd4afb54744a4f8fe55142bdde0a3efdeac4b6a2bc4da9654b42b537db35523b1';

    private const VECTORS = <<<'JSONL'
{"id": "L-001", "record": {"motion": "carry", "equipment": ["sled-push"]}, "logType": "sled"}
{"id": "L-002", "record": {"equipment": ["sled-pull", "rope"]}, "logType": "sled"}
{"id": "L-003", "record": {"motion": "cyclical", "equipment": ["sled-push", "rower"]}, "logType": "sled"}
{"id": "L-004", "record": {"motion": "cyclical", "equipment": ["rower"]}, "logType": "cardio"}
{"id": "L-005", "record": {"kinds": ["cardio"], "equipment": [["bike", "cardio-machine"]]}, "logType": "cardio"}
{"id": "L-006", "record": {"motion": "cyclical", "equipment": ["open-space"]}, "logType": "cardio-distance"}
{"id": "L-007", "record": {"kinds": ["cardio"], "equipment": ["open-space"]}, "logType": "cardio-distance"}
{"id": "L-008", "record": {"kinds": ["cardio"], "motion": "carry", "equipment": ["open-space", "kettlebells"]}, "logType": "cardio-distance"}
{"id": "L-009", "record": {"equipment": ["kettlebells"], "motion": "carry"}, "logType": "weighted-carry-2-kb"}
{"id": "L-010", "record": {"motion": "carry", "equipment": ["kettlebells", "kettlebell"]}, "logType": "weighted-carry-2-kb"}
{"id": "L-011", "record": {"motion": "carry", "equipment": ["kettlebell"]}, "logType": "weighted-carry-1-kb"}
{"id": "L-012", "record": {"motion": "carry", "equipment": ["kettlebell", "dumbbells"]}, "logType": "weighted-carry-1-kb"}
{"id": "L-013", "record": {"motion": "carry", "equipment": ["dumbbells"]}, "logType": "weighted-carry-2-db"}
{"id": "L-014", "record": {"motion": "carry", "equipment": ["dumbbells", "dumbbell"]}, "logType": "weighted-carry-2-db"}
{"id": "L-015", "record": {"motion": "carry", "equipment": ["dumbbell"]}, "logType": "weighted-carry-1-db"}
{"id": "L-016", "record": {"motion": "carry", "equipment": ["dumbbell", "d-ball"]}, "logType": "weighted-carry-1-db"}
{"id": "L-017", "record": {"motion": "carry", "equipment": ["slam-ball"]}, "logType": "weighted-carry-ball"}
{"id": "L-018", "record": {"motion": "carry", "equipment": ["plate"]}, "logType": "weighted-carry"}
{"id": "L-019", "record": {"motion": "carry"}, "logType": "weighted-carry"}
{"id": "L-020", "record": {"motion": "isometric", "equipment": ["barbell"]}, "logType": "static-hold"}
{"id": "L-021", "record": {"motion": "grind", "equipment": ["barbell", "squat-rack"]}, "logType": "barbell"}
{"id": "L-022", "record": {"equipment": ["safety-squat-bar"]}, "logType": "barbell"}
{"id": "L-023", "record": {"equipment": [["barbell", "dumbbells"]]}, "logType": "barbell"}
{"id": "L-024", "record": {"equipment": ["barbell", "kettlebell"]}, "logType": "barbell"}
{"id": "L-025", "record": {"motion": "ballistic", "equipment": ["kettlebell"]}, "logType": "kettlebell"}
{"id": "L-026", "record": {"equipment": ["kettlebells"]}, "logType": "kettlebell"}
{"id": "L-027", "record": {"equipment": ["kettlebells", "dumbbells"]}, "logType": "kettlebell"}
{"id": "L-028", "record": {"equipment": ["dumbbells"]}, "logType": "dual-dumbbell"}
{"id": "L-029", "record": {"equipment": ["dumbbells", "bench"]}, "logType": "dual-dumbbell"}
{"id": "L-030", "record": {"equipment": ["dumbbells", "dumbbell"]}, "logType": "dual-dumbbell"}
{"id": "L-031", "record": {"equipment": ["dumbbell"]}, "logType": "single-dumbbell"}
{"id": "L-032", "record": {"equipment": ["dumbbell", "slam-ball"]}, "logType": "single-dumbbell"}
{"id": "L-033", "record": {"equipment": ["wall-ball", "wall-ball-target"]}, "logType": "ball"}
{"id": "L-034", "record": {"equipment": ["d-ball", "machine"]}, "logType": "ball"}
{"id": "L-035", "record": {"equipment": ["machine"]}, "logType": "machine"}
{"id": "L-036", "record": {"equipment": ["cable-machine"]}, "logType": "machine"}
{"id": "L-037", "record": {"equipment": [["band", "cable-machine"]]}, "logType": "banded"}
{"id": "L-038", "record": {"equipment": ["band"]}, "logType": "banded"}
{"id": "L-039", "record": {"equipment": ["band", "pull-up-bar"]}, "logType": "bodyweight"}
{"id": "L-040", "record": {"equipment": ["band", "matador"]}, "logType": "bodyweight"}
{"id": "L-041", "record": {}, "logType": "bodyweight"}
{"id": "L-042", "record": {"primaryMovements": ["pull_v"], "equipment": ["pull-up-bar"]}, "logType": "bodyweight"}
{"id": "L-043", "record": {"logType": "barbell-complex", "equipment": ["barbell"]}, "logType": "barbell"}
{"id": "L-044", "record": {"logType": "timed-reps", "motion": "carry", "equipment": ["kettlebells"]}, "logType": "weighted-carry-2-kb"}
{"id": "L-045", "record": {"logType": "bodyweight", "equipment": ["dumbbells"]}, "logType": "dual-dumbbell"}
{"id": "L-046", "record": {"logType": "none"}, "logType": "bodyweight"}
JSONL;

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function vectors(): array
    {
        $cases = [];
        foreach (explode("\n", trim(self::VECTORS)) as $line) {
            $vector = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $cases[$vector['id']] = [$vector['record'], $vector['logType']];
        }

        return $cases;
    }

    #[Test]
    public function the_vectors_cover_every_case(): void
    {
        $this->assertCount(46, self::vectors());
    }

    /**
     * @param  array<string, mixed>  $record
     */
    #[Test]
    #[DataProvider('vectors')]
    public function it_resolves_every_vector(array $record, string $expected): void
    {
        $this->assertSame($expected, (new LogTypeRules)->resolve($record));
    }

    #[Test]
    public function the_rules_file_is_byte_equal_to_the_cue_registry(): void
    {
        $path = dirname(__DIR__, 3).'/'.LogTypeRules::RULES_PATH;

        $this->assertFileExists($path);
        $this->assertSame(4335, filesize($path));
        $this->assertSame(self::RULES_SHA256, hash_file('sha256', $path));
    }

    #[Test]
    public function the_log_types_file_is_byte_equal_to_the_cue_registry(): void
    {
        $path = dirname(__DIR__, 3).'/'.LogTypeRegistry::REGISTRY_PATH;

        $this->assertFileExists($path);
        $this->assertSame(2817, filesize($path));
        $this->assertSame(self::LOG_TYPES_SHA256, hash_file('sha256', $path));
    }

    /**
     * Cue 2.2: one case per new rule, each beating the rule it is ordered ahead of.
     *
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function cue22Rules(): array
    {
        return [
            'rest is none, whatever else it names' => [['kinds' => ['rest'], 'members' => ['power_clean'], 'equipment' => ['barbell']], 'none'],
            'members is a barbell complex' => [['members' => ['clean_pull', 'power_clean'], 'equipment' => ['barbell']], 'barbell-complex'],
            'empty members is not a complex' => [['members' => [], 'equipment' => ['barbell']], 'barbell'],
            'a cyclical calories machine' => [['motion' => 'cyclical', 'kinds' => ['calories'], 'equipment' => ['rower']], 'cardio-calories'],
            'a cardio calories machine' => [['kinds' => ['cardio', 'calories'], 'equipment' => [['bike', 'cardio-machine']]], 'cardio-calories'],
            'calories off a machine is not cardio-calories' => [['motion' => 'cyclical', 'kinds' => ['calories'], 'equipment' => ['open-space']], 'cardio-distance'],
            'timed beats static hold' => [['kinds' => ['timed'], 'motion' => 'isometric'], 'timed-reps'],
            'timed beats the implement rules' => [['kinds' => ['timed'], 'equipment' => ['kettlebell']], 'timed-reps'],
            'static hold beats reps only' => [['kinds' => ['reps_only'], 'motion' => 'isometric'], 'static-hold'],
            'reps only is bodyweight reps' => [['kinds' => ['reps_only'], 'equipment' => ['pull-up-bar']], 'bodyweight-reps'],
            'reps only beats the implement rules' => [['kinds' => ['reps_only'], 'equipment' => ['dumbbells']], 'bodyweight-reps'],
        ];
    }

    /**
     * @param  array<string, mixed>  $record
     */
    #[Test]
    #[DataProvider('cue22Rules')]
    public function it_resolves_the_cue_2_2_rules(array $record, string $expected): void
    {
        $this->assertSame($expected, (new LogTypeRules)->resolve($record));
    }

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

        $this->assertSame('bodyweight', $rules->resolve(['motion' => null, 'equipment' => null, 'kinds' => []]));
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
