<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['queue_date', 'player_id', 'status', 'position'])]
class QueueEntry extends Model
{
    protected function casts(): array
    {
        return [
            'queue_date' => 'date:Y-m-d',
        ];
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }
}
