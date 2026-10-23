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
        Schema::table('shuttle_records', function (Blueprint $table): void {
            $table->unsignedInteger('usage_number')->default(1);
            $table->dropUnique('shuttle_records_game_id_player_id_unique');
            $table->unique(['game_id', 'player_id', 'usage_number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shuttle_records', function (Blueprint $table): void {
            $table->dropUnique(['game_id', 'player_id', 'usage_number']);
            $table->unique(['game_id', 'player_id']);
            $table->dropColumn('usage_number');
        });
    }
};
