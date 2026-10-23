<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('daily_matchups', function (Blueprint $table): void {
            $table->unsignedTinyInteger('court_number')->nullable()->default(null)->change();
        });

        DB::table('daily_matchups')->update(['court_number' => null]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('daily_matchups')->whereNull('court_number')->update(['court_number' => 1]);

        Schema::table('daily_matchups', function (Blueprint $table): void {
            $table->unsignedTinyInteger('court_number')->default(1)->nullable(false)->change();
        });
    }
};
