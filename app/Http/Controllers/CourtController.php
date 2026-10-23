<?php

namespace App\Http\Controllers;

use App\Services\QueueManager;
use Illuminate\Http\RedirectResponse;

class CourtController extends Controller
{
    public function advance(int $court, QueueManager $queueManager): RedirectResponse
    {
        $game = $queueManager->advanceCourt(today()->toDateString(), $court);

        if ($game === null) {
            return back()->with('notice', "Court {$court} is vacant: a complete eligible matchup is not available for this court.");
        }

        return back()->with('success', "Court {$court} is now playing shuttle #{$game->shuttle_number}.");
    }

    public function addShuttle(int $court, QueueManager $queueManager): RedirectResponse
    {
        $usageNumber = $queueManager->addShuttleToCourt(today()->toDateString(), $court);

        if ($usageNumber === null) {
            return back()->with('notice', "Court {$court} is vacant. Fill the court before adding a shuttle.");
        }

        $message = "Court {$court}: shuttle {$usageNumber} recorded. Each of the four players has one additional shuttle charge.";

        return back()->with('success', $message)->with('popup_notification', $message);
    }
}
