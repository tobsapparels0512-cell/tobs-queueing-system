<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_players', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('player_id')->constrained()->cascadeOnDelete();
            $table->string('player_category', 20);
            $table->timestamps();
            $table->unique(['game_id', 'player_id']);
        });

        $participants = DB::table('shuttle_records')
            ->select('game_id', 'player_id', 'player_category')
            ->distinct()
            ->orderBy('game_id')
            ->orderBy('player_id')
            ->get()
            ->map(fn (object $record): array => [
                'game_id' => $record->game_id,
                'player_id' => $record->player_id,
                'player_category' => $record->player_category,
                'created_at' => now(),
                'updated_at' => now(),
            ])
            ->all();

        foreach (array_chunk($participants, 500) as $chunk) {
            DB::table('game_players')->insert($chunk);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('game_players');
    }
};
