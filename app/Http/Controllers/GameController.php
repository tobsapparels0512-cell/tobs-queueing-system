<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\Player;
use App\Services\QueueManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class GameController extends Controller
{
    public function edit(Game $game): View
    {
        $game->load(['players', 'shuttleRecords.player']);

        return view('games.edit', [
            'game' => $game,
            'players' => Player::query()
                ->whereDoesntHave('games', fn ($query) => $query
                    ->whereDate('game_date', $game->game_date->format('Y-m-d'))
                    ->where('status', 'playing')
                    ->where('games.id', '!=', $game->id))
                ->orderBy('name')
                ->get(),
            'selectedIds' => $game->players->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        ]);
    }

    public function update(Request $request, Game $game, QueueManager $queueManager): RedirectResponse
    {
        $validated = $request->validate([
            'players' => ['required', 'array', 'size:4'],
            'players.*' => ['required', 'integer', 'distinct', 'exists:players,id'],
        ]);

        $queueManager->updateGame($game, array_map('intval', $validated['players']));

        return redirect()->route('admin.games.edit', $game)->with('success', 'Game players and shuttle records updated.');
    }

    public function destroy(Game $game, QueueManager $queueManager): RedirectResponse
    {
        $queueManager->deleteGame($game);

        return redirect()->route('admin.queue')->with('success', 'Game and its shuttle records deleted.');
    }
}
