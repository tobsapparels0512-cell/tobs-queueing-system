<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('games', function (Blueprint $table): void {
            $table->id();
            $table->date('game_date')->index();
            $table->unsignedTinyInteger('court_number');
            $table->unsignedInteger('shuttle_number');
            $table->string('status', 20)->default('playing');
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();
            $table->index(['game_date', 'court_number', 'status']);
        });

        Schema::create('shuttle_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('player_id')->constrained()->restrictOnDelete();
            $table->string('player_category', 20);
            $table->boolean('paid')->default(false);
            $table->timestamps();
            $table->unique(['game_id', 'player_id']);
            $table->index('player_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shuttle_records');
        Schema::dropIfExists('games');
    }
};
