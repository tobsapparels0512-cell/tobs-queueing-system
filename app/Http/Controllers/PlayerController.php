<?php

namespace App\Http\Controllers;

use App\Models\Player;
use App\Services\QueueManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PlayerController extends Controller
{
    public function index(): View
    {
        return view('players.index', [
            'players' => Player::query()
                ->withExists('shuttleRecords')
                ->withExists([
                    'games as currently_playing_exists' => fn ($query) => $query
                        ->where('game_date', today()->toDateString())
                        ->where('status', 'playing'),
                ])
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Player::create($request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::in(['Beginner', 'Intermediate', 'Advance'])],
        ]));

        return back()->with('success', 'Player added.');
    }

    public function storeAndQueue(Request $request, QueueManager $queueManager): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::in(['Beginner', 'Intermediate', 'Advance'])],
        ]);

        $queueManager->registerAndQueuePlayer(
            today()->toDateString(),
            $validated['name'],
            $validated['category'],
        );

        return back()->with('success', 'Player added to the roster and today’s queue.');
    }

    public function update(Request $request, Player $player): RedirectResponse
    {
        $player->update($request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::in(['Beginner', 'Intermediate', 'Advance'])],
        ]));

        return redirect()->route('admin.players')->with('success', 'Player updated.');
    }

    public function destroy(Player $player): RedirectResponse
    {
        $deleted = DB::transaction(function () use ($player): bool {
            $player = Player::query()->lockForUpdate()->findOrFail($player->id);

            if ($player->shuttleRecords()->exists() || $player->games()
                ->where('game_date', today()->toDateString())
                ->where('status', 'playing')
                ->exists()) {
                return false;
            }

            $player->delete();

            return true;
        });

        if (! $deleted) {
            return back()->withErrors(['player' => 'Players with shuttle records cannot be deleted.']);
        }

        return back()->with('success', 'Player deleted.');
    }
}
