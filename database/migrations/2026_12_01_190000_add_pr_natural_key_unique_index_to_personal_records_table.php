<?php

use App\Models\PersonalRecord;
use App\Services\PR\PrNaturalKey;
use App\Services\PR\PrNaturalKeyDuplicates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The database refuses a second live PR with the same natural key (#120). `pr_natural_key` is a virtual
 * generated column holding PrNaturalKey's SQL form, null on trashed rows and rows without a slot, with a
 * unique index on it. Additive: no stored value changes. It refuses, creating nothing, while a live row has
 * no slot or two live rows share a key, and names the command that clears each.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->refuseUnlessEveryLiveRowHasAUniqueKey();

        $expression = PrNaturalKey::sqlExpression(Schema::getConnection()->getDriverName());

        Schema::table('personal_records', function (Blueprint $table) use ($expression) {
            $table->string('pr_natural_key', 512)->nullable()->virtualAs($expression);
        });

        Schema::table('personal_records', function (Blueprint $table) {
            $table->unique('pr_natural_key');
        });
    }

    public function down(): void
    {
        Schema::table('personal_records', function (Blueprint $table) {
            $table->dropUnique(['pr_natural_key']);
        });

        Schema::table('personal_records', function (Blueprint $table) {
            $table->dropColumn('pr_natural_key');
        });
    }

    private function refuseUnlessEveryLiveRowHasAUniqueKey(): void
    {
        $withoutSlot = PersonalRecord::query()->whereNull('pr_slot')->count();
        if ($withoutSlot > 0) {
            throw new RuntimeException(
                "{$withoutSlot} live PR row(s) have no slot. Run `php artisan prs:fill-slots --rebuild` first."
            );
        }

        $duplicatedKeys = count(app(PrNaturalKeyDuplicates::class)->find());
        if ($duplicatedKeys > 0) {
            throw new RuntimeException(
                "{$duplicatedKeys} natural key(s) are shared by more than one live PR row. List them with "
                .'`php artisan prs:check-natural-key-duplicates` and fold them with `php artisan prs:fold-duplicate-prs`.'
            );
        }
    }
};
