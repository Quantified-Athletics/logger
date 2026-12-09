<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each gym's IANA time zone (#172). Every existing gym is set to the default; the column is never null.
 */
return new class extends Migration
{
    private const DEFAULT_TIMEZONE = 'America/Los_Angeles';

    public function up(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->string('timezone', 64)->default(self::DEFAULT_TIMEZONE)->after('name');
        });

        DB::table('gyms')->update(['timezone' => self::DEFAULT_TIMEZONE]);
    }

    public function down(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->dropColumn('timezone');
        });
    }
};
