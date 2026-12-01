<?php

use App\Services\PR\PrNaturalKey;
use App\Services\PR\PrNaturalKeyDuplicates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Live PR rows are unique on their natural key (#111 S3). A virtual generated column `pr_natural_key`
 * holds the key (PrNaturalKey) on live rows and null on trashed ones, under a unique index, so trashed
 * rows never collide. Additive: no row is written.
 *
 * It refuses to run while live duplicates exist: run `php artisan prs:check-natural-key-duplicates`
 * on production first and resolve what it lists.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = app(PrNaturalKeyDuplicates::class)->find();
        if ($duplicates !== []) {
            throw new RuntimeException(sprintf(
                'Refusing to add the PR natural-key index: %d duplicate natural key(s) among live personal_records rows. '
                .'List them with `php artisan prs:check-natural-key-duplicates` and resolve them before this migration runs.',
                count($duplicates),
            ));
        }

        $expression = PrNaturalKey::sqlExpression(DB::connection()->getDriverName());

        Schema::table('personal_records', function (Blueprint $table) use ($expression) {
            $table->string(PrNaturalKey::COLUMN)->nullable()->virtualAs($expression);
        });

        Schema::table('personal_records', function (Blueprint $table) {
            $table->unique(PrNaturalKey::COLUMN);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('personal_records', PrNaturalKey::COLUMN)) {
            return;
        }

        Schema::table('personal_records', function (Blueprint $table) {
            $table->dropUnique([PrNaturalKey::COLUMN]);
        });

        Schema::table('personal_records', function (Blueprint $table) {
            $table->dropColumn(PrNaturalKey::COLUMN);
        });
    }
};
