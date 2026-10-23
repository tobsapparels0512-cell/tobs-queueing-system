<?php

namespace App\Http\Controllers;

use App\Models\Game;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ShuttleLogController extends Controller
{
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $date = $validated['date'] ?? today()->toDateString();

        return view('shuttle-log.index', [
            'date' => $date,
            'games' => Game::query()
                ->with(['players', 'shuttleRecords.player'])
                ->where('game_date', $date)
                ->orderBy('shuttle_number')
                ->orderBy('court_number')
                ->get(),
        ]);
    }
}
