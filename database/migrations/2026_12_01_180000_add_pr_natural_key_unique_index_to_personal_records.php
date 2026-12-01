<?php

use App\Services\PR\PrNaturalKey;
use App\Services\PR\PrNaturalKeyDuplicates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #117: the database refuses a second live PR row with the same natural key (PrNaturalKey), except speed
 * PRs, whose rows at one load over several distances share a key. A virtual `pr_natural_key` column holds
 * the key, null on trashed and speed rows, under a unique index.
 *
 * While live non-speed duplicates exist the migration refuses before it changes anything, and names them:
 * `prs:check-natural-key-duplicates` lists them and `prs:fold-duplicate-prs` folds them.
 */
return new class extends Migration
{
    private const COLUMN = 'pr_natural_key';

    private const INDEX = 'personal_records_pr_natural_key_unique';

    public function up(): void
    {
        $this->refuseOverLiveDuplicates();

        $expression = PrNaturalKey::indexedSqlExpression(DB::connection()->getDriverName());

        Schema::table('personal_records', function (Blueprint $table) use ($expression) {
            $table->string(self::COLUMN)->nullable()->virtualAs($expression);
        });

        Schema::table('personal_records', function (Blueprint $table) {
            $table->unique(self::COLUMN, self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('personal_records', self::COLUMN)) {
            return;
        }

        Schema::table('personal_records', function (Blueprint $table) {
            $table->dropUnique(self::INDEX);
        });

        Schema::table('personal_records', function (Blueprint $table) {
            $table->dropColumn(self::COLUMN);
        });
    }

    private function refuseOverLiveDuplicates(): void
    {
        $duplicates = array_filter(
            app(PrNaturalKeyDuplicates::class)->find(),
            fn (string $key): bool => ! PrNaturalKeyDuplicates::isSpeedKey($key),
            ARRAY_FILTER_USE_KEY,
        );

        if ($duplicates === []) {
            return;
        }

        $groups = array_map(
            fn (string $key, array $ids): string => "{$key} (PR ids ".implode(', ', $ids).')',
            array_keys($duplicates),
            $duplicates,
        );

        throw new RuntimeException(
            'Refusing to add the unique index on the PR natural key: '.count($duplicates).' natural key(s) have '
            .'more than one live non-speed PR row. Nothing was changed. Run prs:check-natural-key-duplicates to '
            .'list them and prs:fold-duplicate-prs to fold them, then migrate again. Duplicates: '
            .implode('; ', $groups)
        );
    }
};
