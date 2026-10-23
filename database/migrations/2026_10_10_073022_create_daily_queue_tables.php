<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('queue_entries', function (Blueprint $table): void {
            $table->id();
            $table->date('queue_date')->index();
            $table->foreignId('player_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('waiting');
            $table->unsignedInteger('position');
            $table->timestamps();
            $table->unique(['queue_date', 'player_id']);
        });

        Schema::create('fixed_pairs', function (Blueprint $table): void {
            $table->id();
            $table->date('queue_date')->index();
            $table->foreignId('player_a_id')->constrained('players')->cascadeOnDelete();
            $table->foreignId('player_b_id')->constrained('players')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['queue_date', 'player_a_id', 'player_b_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixed_pairs');
        Schema::dropIfExists('queue_entries');
    }
};
