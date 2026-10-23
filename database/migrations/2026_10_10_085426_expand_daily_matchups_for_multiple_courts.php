<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('daily_matchups', function (Blueprint $table): void {
            $table->dropUnique('daily_matchups_matchup_date_unique');
            $table->unsignedInteger('matchup_number')->default(1);
            $table->unsignedTinyInteger('court_number')->default(1);
            $table->unique(['matchup_date', 'matchup_number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('daily_matchups');
    }
};
