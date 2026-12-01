<?php

namespace App\Console\Commands;

use App\Services\PR\PrNaturalKeyDuplicates;
use Illuminate\Console\Command;

/**
 * Lists live PR rows that share a natural key (#111), and writes nothing. Speed groups may be real: the
 * key holds a speed PR's load but not its distance, so one load over several distances gives several live
 * rows. Every other group is likely a copy. Exits non-zero when it finds any.
 */
class CheckPrNaturalKeyDuplicates extends Command
{
    private const SPEED_GROUP = 'may be real (several distances)';

    private const OTHER_GROUP = 'likely copies';

    protected $signature = 'prs:check-natural-key-duplicates';

    protected $description = 'List live PR rows that share a natural key (read-only)';

    public function handle(PrNaturalKeyDuplicates $duplicates): int
    {
        $found = $duplicates->find();

        if ($found === []) {
            $this->info('No duplicate live PR rows on the natural key.');

            return self::SUCCESS;
        }

        $this->warn(count($found).' duplicate natural key(s) among live PR rows:');
        $this->table(
            ['Natural key', 'Rows', 'PR ids', 'Kind'],
            array_map(
                fn (string $key, array $ids): array => [$key, count($ids), implode(', ', $ids), self::kindOf($key)],
                array_keys($found),
                $found,
            ),
        );
        $this->line('Nothing was written.');

        return self::FAILURE;
    }

    private static function kindOf(string $naturalKey): string
    {
        return PrNaturalKeyDuplicates::isSpeedKey($naturalKey) ? self::SPEED_GROUP : self::OTHER_GROUP;
    }
}
