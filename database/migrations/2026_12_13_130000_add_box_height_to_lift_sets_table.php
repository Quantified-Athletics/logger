<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The box height of a set on a box exercise, in whole inches. Optional: null on every existing row and on
 * every set logged without one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lift_sets', function (Blueprint $table) {
            $table->unsignedTinyInteger('box_height')->nullable()->after('distance_unit');
        });
    }

    public function down(): void
    {
        Schema::table('lift_sets', function (Blueprint $table) {
            $table->dropColumn('box_height');
        });
    }
};
