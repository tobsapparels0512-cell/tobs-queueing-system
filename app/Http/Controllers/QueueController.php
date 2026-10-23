<?php

namespace App\Http\Controllers;

use App\Models\FixedPair;
use App\Models\Game;
use App\Models\Player;
use App\Models\QueueEntry;
use App\Services\QueueManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class QueueController extends Controller
{
    public function index(QueueManager $queueManager): View
    {
        $date = today()->toDateString();
        $upcomingMatchups = $queueManager->upcomingMatchups($date);
        $nextMatchupsByCourt = [];

        foreach (range(1, 3) as $courtNumber) {
            $nextMatchupsByCourt[$courtNumber] = $queueManager->nextMatchupForCourt($date, $courtNumber);
        }

        $entries = QueueEntry::query()
            ->with('player')
            ->where('queue_date', $date)
            ->orderBy('position')
            ->orderBy('id')
            ->get();
        $matchupAssignments = [];

        foreach ($upcomingMatchups as $matchup) {
            foreach ($matchup['player_ids'] as $playerId) {
                $matchupAssignments[$playerId] = $matchup['matchup_number'];
            }
        }
        $waitingPlayerCount = $entries->where('status', 'waiting')->count();

        return view('queue.index', [
            'date' => $date,
            'entries' => $entries,
            'upcomingMatchups' => $upcomingMatchups,
            'isCustomMatchupMode' => $queueManager->isCustomMatchupMode($date),
            'matchupAssignments' => $matchupAssignments,
            'customMatchupGroupCount' => max(
                1,
                (int) ceil($waitingPlayerCount / 4),
                count($upcomingMatchups),
            ),
            'canRefreshMatchups' => $queueManager->hasRefreshableMatchups($date),
            'nextMatchupsByCourt' => $nextMatchupsByCourt,
            'nextPlayers' => array_map(
                fn (Player $player): string => $player->name,
                $upcomingMatchups[0]['players'] ?? [],
            ),
            'availablePlayers' => Player::query()
                ->whereDoesntHave('queueEntries', fn ($query) => $query->where('queue_date', $date))
                ->whereDoesntHave('games', fn ($query) => $query
                    ->where('game_date', $date)
                    ->where('status', 'playing'))
                ->orderBy('name')
                ->get(),
            'pairs' => FixedPair::query()
                ->with(['playerA', 'playerB'])
                ->where('queue_date', $date)
                ->get(),
            'games' => Game::query()
                ->with(['players', 'shuttleRecords.player'])
                ->where('game_date', $date)
                ->orderBy('court_number')
                ->orderByDesc('shuttle_number')
                ->get(),
        ]);
    }

    public function store(Request $request, QueueManager $queueManager): RedirectResponse
    {
        $validated = $request->validate([
            'players' => ['required', 'array', 'min:1'],
            'players.*' => ['required', 'integer', 'distinct', 'exists:players,id'],
        ]);

        $queueManager->addPlayers(today()->toDateString(), array_map('intval', $validated['players']));

        return back()->with('success', 'Players added to today’s queue.');
    }

    public function move(Request $request, Player $player, QueueManager $queueManager): RedirectResponse
    {
        $validated = $request->validate([
            'direction' => ['required', Rule::in(['up', 'down'])],
        ]);

        $queueManager->moveWaitingPlayer(today()->toDateString(), $player->id, $validated['direction']);

        return back()->with('success', 'Queue order updated.');
    }

    public function destroy(Player $player, QueueManager $queueManager): RedirectResponse
    {
        $queueManager->removeFromQueue(today()->toDateString(), $player->id);

        return back()->with('success', 'Player moved to resting.');
    }

    public function removeResting(Player $player, QueueManager $queueManager): RedirectResponse
    {
        $removedCount = $queueManager->removeRestingPlayer(today()->toDateString(), $player->id);

        return back()->with('success', $removedCount === 1
            ? 'Player removed from today’s queue.'
            : 'Both fixed-pair players removed from today’s queue.');
    }

    public function updateMatchup(Request $request, int $matchupNumber, QueueManager $queueManager): RedirectResponse
    {
        $validated = $request->validate([
            'players' => ['required', 'array', 'size:4'],
            'players.*' => ['required', 'integer', 'distinct', 'exists:players,id'],
            'court_number' => ['nullable', 'integer', Rule::in([1, 2, 3])],
        ]);

        $courtNumber = $queueManager->updateNextMatchup(
            today()->toDateString(),
            $matchupNumber,
            array_map('intval', $validated['players']),
            isset($validated['court_number']) ? (int) $validated['court_number'] : null,
        );

        $courtMessage = $courtNumber === null ? 'It can fill any open court.' : "Court {$courtNumber} is preferred.";

        return back()->with('success', "Matchup {$matchupNumber} updated. {$courtMessage}");
    }

    public function setMatchupLock(Request $request, int $matchupNumber, QueueManager $queueManager): RedirectResponse
    {
        $validated = $request->validate([
            'locked' => ['required', 'boolean'],
        ]);
        $locked = (bool) $validated['locked'];
        $queueManager->setMatchupLocked(today()->toDateString(), $matchupNumber, $locked);

        return back()->with('success', $locked
            ? "Matchup {$matchupNumber} locked. Its players will not be changed by queue updates."
            : "Matchup {$matchupNumber} unlocked.");
    }

    public function refreshMatchups(QueueManager $queueManager): RedirectResponse
    {
        $queueManager->refreshUnlockedMatchups(today()->toDateString());

        return back()->with('success', 'Unlocked matchups refreshed. Locked matchups were kept unchanged.');
    }

    public function saveCustomMatchups(Request $request, QueueManager $queueManager): RedirectResponse
    {
        $date = today()->toDateString();
        $groupLimit = max(1, (int) ceil(
            QueueEntry::query()
                ->where('queue_date', $date)
                ->where('status', 'waiting')
                ->count() / 4,
        ));
        $validated = $request->validate([
            'assignments' => ['required', 'array', 'min:1'],
            'assignments.*' => ['nullable', 'integer', 'min:1', 'max:'.$groupLimit],
        ]);
        $assignments = [];

        foreach ($validated['assignments'] as $playerId => $matchupNumber) {
            $assignments[(int) $playerId] = $matchupNumber === null ? null : (int) $matchupNumber;
        }

        $queueManager->saveCustomMatchups($date, $assignments);

        return back()->with('success', 'Custom matchups saved. Players left unassigned will stay waiting.');
    }

    public function useAutomaticMatchups(QueueManager $queueManager): RedirectResponse
    {
        $queueManager->useAutomaticMatchups(today()->toDateString());

        return back()->with('success', 'Automatic skill-based matchups restored.');
    }

    public function requeue(Request $request, QueueManager $queueManager): RedirectResponse
    {
        $validated = $request->validate([
            'player_id' => ['nullable', 'integer', 'exists:players,id'],
        ]);

        $queueManager->requeue(today()->toDateString(), isset($validated['player_id']) ? (int) $validated['player_id'] : null);

        return back()->with('success', 'Resting players re-queued.');
    }
}
