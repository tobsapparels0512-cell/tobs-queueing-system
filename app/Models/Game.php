<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['game_date', 'court_number', 'shuttle_number', 'status', 'started_at', 'finished_at'])]
class Game extends Model
{
    protected function casts(): array
    {
        return [
            'game_date' => 'date:Y-m-d',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function shuttleRecords(): HasMany
    {
        return $this->hasMany(ShuttleRecord::class);
    }

    public function players(): BelongsToMany
    {
        return $this->belongsToMany(Player::class, 'game_players')
            ->withPivot('player_category')
            ->withTimestamps();
    }
}
