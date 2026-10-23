<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'category'])]
class Player extends Model
{
    public function queueEntries(): HasMany
    {
        return $this->hasMany(QueueEntry::class);
    }

    public function shuttleRecords(): HasMany
    {
        return $this->hasMany(ShuttleRecord::class);
    }

    public function games(): BelongsToMany
    {
        return $this->belongsToMany(Game::class, 'game_players')
            ->withPivot('player_category')
            ->withTimestamps();
    }
}
