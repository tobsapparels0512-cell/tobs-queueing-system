<?php

namespace App\Http\Controllers;

use App\Models\FixedPair;
use App\Services\QueueManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PairController extends Controller
{
    public function store(Request $request, QueueManager $queueManager): RedirectResponse
    {
        $validated = $request->validate([
            'player_a_id' => ['required', 'integer', 'exists:players,id'],
            'player_b_id' => ['required', 'integer', 'different:player_a_id', 'exists:players,id'],
        ]);

        $queueManager->pair(
            today()->toDateString(),
            (int) $validated['player_a_id'],
            (int) $validated['player_b_id'],
        );

        return back()->with('success', 'Fixed pair created for today.');
    }

    public function destroy(FixedPair $pair, QueueManager $queueManager): RedirectResponse
    {
        abort_unless($pair->queue_date->isToday(), 404);
        $queueManager->unpair($pair);

        return back()->with('success', 'Players unpaired.');
    }
}
