<?php

namespace Tests\Unit\ExerciseLibrary;

use App\ExerciseLibrary\LogTypeRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * R3 S2 (#154): every log type case Cue ships with the vendored release (`database/data/cue/log_type_cases.json`)
 * resolves through `LogTypeRules` to Cue's answer, and every log type the cases name has an exercise type
 * strategy in `config/log_types.php`. So each Cue release Logger vendors proves the PHP evaluator agrees with Cue.
 * A missing or empty cases file fails here; it never passes with zero cases.
 */
class LogTypeCasesTest extends TestCase
{
    private const CASES_PATH = 'database/data/cue/log_type_cases.json';

    /**
     * @return list<array{record: array<string, mixed>, logType: string}>
     */
    private static function vendoredCases(): array
    {
        $path = dirname(__DIR__, 3).'/'.self::CASES_PATH;
        if (! is_file($path)) {
            throw new RuntimeException('The vendored log type cases are missing at '.self::CASES_PATH.'.');
        }

        $cases = json_decode((string) file_get_contents($path), true)['cases'] ?? null;
        if (! is_array($cases) || ! array_is_list($cases) || $cases === []) {
            throw new RuntimeException('The vendored log type cases at '.self::CASES_PATH.' hold no list of cases.');
        }

        return $cases;
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function cases(): array
    {
        $provided = [];
        foreach (self::vendoredCases() as $index => $case) {
            $provided['case '.($index + 1).': '.json_encode($case['record'])] = [$case['record'], $case['logType']];
        }

        return $provided;
    }

    #[Test]
    public function the_vendored_cases_file_holds_cases(): void
    {
        $cases = self::vendoredCases();

        $this->assertNotEmpty($cases);
        foreach ($cases as $case) {
            $this->assertIsArray($case['record'] ?? null);
            $this->assertIsString($case['logType'] ?? null);
        }
    }

    /**
     * @param  array<string, mixed>  $record
     */
    #[Test]
    #[DataProvider('cases')]
    public function it_resolves_every_vendored_case_to_cues_log_type(array $record, string $expected): void
    {
        $this->assertSame($expected, (new LogTypeRules)->resolve($record));
    }

    #[Test]
    public function every_log_type_in_the_cases_has_a_strategy(): void
    {
        $strategies = (require dirname(__DIR__, 3).'/config/log_types.php')['strategies'];

        $logTypes = array_values(array_unique(array_column(self::vendoredCases(), 'logType')));

        $this->assertNotEmpty($logTypes);
        foreach ($logTypes as $logType) {
            $this->assertArrayHasKey($logType, $strategies, "The log type '{$logType}' has no strategy in config/log_types.php.");
        }
    }
}
