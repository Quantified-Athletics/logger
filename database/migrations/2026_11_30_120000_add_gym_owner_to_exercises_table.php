<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every exercise row gets an explicit owner (#74 S1): a user (`user_id`), a gym (`gym_id`) or nobody,
 * which makes it a standard exercise. `owner_key` is generated from the two: 'standard', 'gym:<id>'
 * or 'user:<id>', and `(owner_key, canonical_name)` is unique, soft-deleted rows included. It
 * replaces the `(name, user_id)` index, which never held for standard rows because MySQL lets nulls
 * repeat.
 *
 * `owner_key` is a VIRTUAL generated column on every driver: MySQL refuses a STORED one whose base
 * columns carry an ON DELETE CASCADE foreign key (both `user_id` and `gym_id` do), and SQLite can't
 * add a STORED column to an existing table. The unique index holds its values either way. The
 * expression gives NULL for a row with both owners, and the column is NOT NULL, so the database
 * refuses such a row on both drivers without a CHECK constraint.
 */
return new class extends Migration
{
    private const OLD_UNIQUE = 'unique_exercise_name_per_scope';

    private const OWNER_UNIQUE = 'exercises_owner_key_canonical_name_unique';

    public function up(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->string('gym_id')->nullable()->after('user_id');
            $table->foreign('gym_id')->references('id')->on('gyms')->cascadeOnDelete();
        });

        Schema::table('exercises', function (Blueprint $table) {
            $table->string('owner_key', 300)->virtualAs($this->ownerKeyExpression())->nullable(false)->after('gym_id');
        });

        if (Schema::hasIndex('exercises', self::OLD_UNIQUE)) {
            Schema::table('exercises', function (Blueprint $table) {
                $table->dropUnique(self::OLD_UNIQUE);
            });
        }

        Schema::table('exercises', function (Blueprint $table) {
            $table->unique(['owner_key', 'canonical_name'], self::OWNER_UNIQUE);
        });
    }

    /**
     * Takes the columns and the index away and gives back the `(name, user_id)` index. A database
     * holding gym rows must lose them first (the gym-rows migration's own `down()` does that).
     */
    public function down(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->dropUnique(self::OWNER_UNIQUE);
        });

        Schema::table('exercises', function (Blueprint $table) {
            $table->dropColumn('owner_key');
        });

        Schema::table('exercises', function (Blueprint $table) {
            $table->dropForeign(['gym_id']);
        });

        Schema::table('exercises', function (Blueprint $table) {
            $table->dropColumn('gym_id');
        });

        Schema::table('exercises', function (Blueprint $table) {
            $table->unique(['name', 'user_id'], self::OLD_UNIQUE);
        });
    }

    private function ownerKeyExpression(): string
    {
        $concat = fn (string $prefix, string $column): string => Schema::getConnection()->getDriverName() === 'sqlite'
            ? "'{$prefix}:' || {$column}"
            : "CONCAT('{$prefix}:', {$column})";

        return 'CASE'
            .' WHEN user_id IS NOT NULL AND gym_id IS NOT NULL THEN NULL'
            .' WHEN gym_id IS NOT NULL THEN '.$concat('gym', 'gym_id')
            .' WHEN user_id IS NOT NULL THEN '.$concat('user', 'user_id')
            ." ELSE 'standard' END";
    }
};
