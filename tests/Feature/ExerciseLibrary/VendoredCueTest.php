<?php

namespace Tests\Feature\ExerciseLibrary;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * R3 S1 (#154): Logger takes exactly two files from a Cue release, `dist/log_type_rules.json` and
 * `dist/log_type_cases.json`, into `database/data/cue/`, with the release's version in `VERSION`. Only
 * `scripts/vendor-cue.sh <version>` writes that folder; nothing in it is edited by hand.
 *
 * The script's checks run here without the network: `CUE_VENDOR_SOURCE` names a folder it reads the two
 * files from instead of the Cue tag, and `CUE_VENDOR_DEST` the folder it writes to.
 */
class VendoredCueTest extends TestCase
{
    private const VENDORED_VERSION = '0.29.0';

    private string $source;

    private string $dest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = $this->makeTemporaryDirectory('source');
        $this->dest = $this->makeTemporaryDirectory('dest');
    }

    protected function tearDown(): void
    {
        foreach ([$this->source, $this->dest] as $directory) {
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }

        parent::tearDown();
    }

    #[Test]
    public function the_vendored_folder_holds_exactly_the_rules_the_cases_and_the_version(): void
    {
        $files = array_values(array_diff(scandir(base_path('database/data/cue')) ?: [], ['.', '..']));
        sort($files);

        $this->assertSame(['VERSION', 'log_type_cases.json', 'log_type_rules.json'], $files);
        $this->assertSame(self::VENDORED_VERSION."\n", file_get_contents(base_path('database/data/cue/VERSION')));
    }

    #[Test]
    public function the_vendored_cases_are_a_non_empty_list(): void
    {
        $cases = json_decode((string) file_get_contents(base_path('database/data/cue/log_type_cases.json')), true);

        $this->assertIsArray($cases);
        $this->assertIsList($cases['cases'] ?? null);
        $this->assertNotEmpty($cases['cases']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function versionsThatAreNotSemver(): array
    {
        return [
            'empty' => [''],
            'with a v' => ['v0.29.0'],
            'two parts' => ['0.29'],
            'a word' => ['latest'],
        ];
    }

    #[Test]
    #[DataProvider('versionsThatAreNotSemver')]
    public function the_script_refuses_a_version_that_is_not_semver_before_the_network(string $version): void
    {
        $process = new Process(['/bin/bash', base_path('scripts/vendor-cue.sh'), $version], env: ['PATH' => '']);
        $process->run();

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertMatchesRegularExpression('/semver/i', $process->getErrorOutput());
    }

    #[Test]
    public function the_script_writes_the_two_files_unchanged_and_the_version(): void
    {
        $rules = "{\n  \"rules\": [{\"logType\": \"bodyweight\", \"when\": []}]\n}\n";
        $cases = "{\"cases\": [{\"record\": {}, \"logType\": \"bodyweight\"}]}\n";
        file_put_contents($this->source.'/log_type_rules.json', $rules);
        file_put_contents($this->source.'/log_type_cases.json', $cases);

        $process = $this->runScript('1.2.3');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame($rules, file_get_contents($this->dest.'/log_type_rules.json'));
        $this->assertSame($cases, file_get_contents($this->dest.'/log_type_cases.json'));
        $this->assertSame("1.2.3\n", file_get_contents($this->dest.'/VERSION'));
    }

    /**
     * @return array<string, array{string|null, string|null}>
     */
    public static function releasesItRefuses(): array
    {
        $rules = '{"rules": [{"logType": "bodyweight", "when": []}]}';
        $cases = '{"cases": [{"record": {}, "logType": "bodyweight"}]}';

        return [
            'rules that are not JSON' => ['{"rules": [', $cases],
            'rules with no rules list' => ['{"logTypes": []}', $cases],
            'cases that are not JSON' => [$rules, 'cases'],
            'cases with no cases list' => [$rules, '{"vectors": []}'],
            'cases with an empty cases list' => [$rules, '{"cases": []}'],
            'cases that are a map, not a list' => [$rules, '{"cases": {"a": {"record": {}, "logType": "bodyweight"}}}'],
            'no rules file' => [null, $cases],
            'no cases file' => [$rules, null],
        ];
    }

    #[Test]
    #[DataProvider('releasesItRefuses')]
    public function the_script_refuses_a_release_it_cannot_read_and_writes_nothing(?string $rules, ?string $cases): void
    {
        if ($rules !== null) {
            file_put_contents($this->source.'/log_type_rules.json', $rules);
        }
        if ($cases !== null) {
            file_put_contents($this->source.'/log_type_cases.json', $cases);
        }
        file_put_contents($this->dest.'/VERSION', "0.1.0\n");

        $process = $this->runScript('1.2.3');

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertNotSame('', trim($process->getErrorOutput()));
        $this->assertSame(['VERSION'], array_values(array_diff(scandir($this->dest) ?: [], ['.', '..'])));
        $this->assertSame("0.1.0\n", file_get_contents($this->dest.'/VERSION'));
    }

    private function runScript(string $version): Process
    {
        $process = new Process(
            ['/bin/bash', base_path('scripts/vendor-cue.sh'), $version],
            env: ['CUE_VENDOR_SOURCE' => $this->source, 'CUE_VENDOR_DEST' => $this->dest],
        );
        $process->run();

        return $process;
    }

    private function makeTemporaryDirectory(string $name): string
    {
        $directory = sys_get_temp_dir().'/vendor-cue-test-'.$name.'-'.bin2hex(random_bytes(6));
        mkdir($directory);

        return $directory;
    }
}
