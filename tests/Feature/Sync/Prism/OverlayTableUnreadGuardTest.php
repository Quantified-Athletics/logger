<?php

namespace Tests\Feature\Sync\Prism;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * M1 S2 (#74): a gym's exercises are rows of `exercises`. Nothing in the app reads or writes
 * `prism_exercise_overlay`, which D2 dropped. Only the migrations that created, emptied and dropped it
 * (outside `app/`) name it.
 */
class OverlayTableUnreadGuardTest extends TestCase
{
    private const OVERLAY = '/prism_exercise_overlay|PrismExerciseOverlayRecord/';

    #[Test]
    public function no_app_code_reads_or_writes_the_overlay_table(): void
    {
        $offences = [];

        foreach (File::allFiles(app_path()) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            foreach (file($file->getPathname()) as $index => $line) {
                if (preg_match(self::OVERLAY, $line)) {
                    $offences[] = 'app/'.str_replace('\\', '/', $file->getRelativePathname()).':'.($index + 1).': '.trim($line);
                }
            }
        }

        $this->assertSame([], $offences, "App code still names the overlay table:\n".implode("\n", $offences));
    }
}
