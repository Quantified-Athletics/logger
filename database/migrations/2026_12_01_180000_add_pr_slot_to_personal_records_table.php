<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every PR stores its slot, the engine's bucket key as field=value pairs (#119). Additive and nullable:
 * null only on rows `prs:fill-slots` has not reached yet. No existing row changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_records', function (Blueprint $table) {
            $table->string('pr_slot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('personal_records', function (Blueprint $table) {
            $table->dropColumn('pr_slot');
        });
    }
};
