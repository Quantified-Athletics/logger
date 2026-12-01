<?php

namespace App\Console\Commands;

use App\Services\PR\PrNaturalKeyDuplicates;
use Illuminate\Console\Command;

/**
 * Lists live PR rows that share a natural key (#111 S3), and writes nothing. Run it before the
 * natural-key index migration deploys: that migration refuses to run while any duplicates exist.
 * Exits non-zero when it finds some.
 */
class CheckPrNaturalKeyDuplicates extends Command
{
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
            ['Natural key', 'Rows', 'PR ids'],
            array_map(
                fn (string $key, array $ids): array => [$key, count($ids), implode(', ', $ids)],
                array_keys($found),
                $found,
            ),
        );
        $this->line('Nothing was written.');

        return self::FAILURE;
    }
}
