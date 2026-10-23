<?php

use App\Http\Controllers\AdminAuthController;
use App\Http\Controllers\CourtController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\PairController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\QueueController;
use App\Http\Controllers\ShuttleLogController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ShuttleLogController::class, 'index'])->name('shuttle-log.index');
Route::get('/shuttle-log', [ShuttleLogController::class, 'index'])->name('shuttle-log');

Route::get('/admin/login', [AdminAuthController::class, 'create'])->name('admin.login');
Route::post('/admin/login', [AdminAuthController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('admin.login.store');

Route::prefix('admin')->name('admin.')->middleware('admin')->group(function (): void {
    Route::post('/logout', [AdminAuthController::class, 'destroy'])->name('logout');
    Route::get('/', [QueueController::class, 'index'])->name('queue');

    Route::get('/players', [PlayerController::class, 'index'])->name('players');
    Route::post('/players', [PlayerController::class, 'store'])->name('players.store');
    Route::post('/queue/player', [PlayerController::class, 'storeAndQueue'])->name('queue.player.store');
    Route::put('/players/{player}', [PlayerController::class, 'update'])->name('players.update');
    Route::delete('/players/{player}', [PlayerController::class, 'destroy'])->name('players.destroy');

    Route::post('/queue', [QueueController::class, 'store'])->name('queue.store');
    Route::post('/queue/matchups/custom', [QueueController::class, 'saveCustomMatchups'])
        ->name('queue.matchups.custom');
    Route::post('/queue/matchups/automatic', [QueueController::class, 'useAutomaticMatchups'])
        ->name('queue.matchups.automatic');
    Route::post('/queue/matchups/refresh', [QueueController::class, 'refreshMatchups'])
        ->name('queue.matchups.refresh');
    Route::post('/queue/matchups/{matchupNumber}/lock', [QueueController::class, 'setMatchupLock'])
        ->whereNumber('matchupNumber')
        ->name('queue.matchup.lock');
    Route::put('/queue/matchups/{matchupNumber}', [QueueController::class, 'updateMatchup'])
        ->whereNumber('matchupNumber')
        ->name('queue.matchup.update');
    Route::post('/queue/{player}/move', [QueueController::class, 'move'])->name('queue.move');
    Route::delete('/queue/resting/{player}', [QueueController::class, 'removeResting'])
        ->name('queue.resting.destroy');
    Route::delete('/queue/{player}', [QueueController::class, 'destroy'])->name('queue.destroy');
    Route::post('/queue/requeue', [QueueController::class, 'requeue'])->name('queue.requeue');

    Route::post('/pairs', [PairController::class, 'store'])->name('pairs.store');
    Route::delete('/pairs/{pair}', [PairController::class, 'destroy'])->name('pairs.destroy');

    Route::post('/courts/{court}/advance', [CourtController::class, 'advance'])
        ->whereIn('court', ['1', '2', '3'])
        ->name('courts.advance');
    Route::post('/courts/{court}/shuttle', [CourtController::class, 'addShuttle'])
        ->whereIn('court', ['1', '2', '3'])
        ->name('courts.shuttle');

    Route::get('/games/{game}/edit', [GameController::class, 'edit'])->name('games.edit');
    Route::put('/games/{game}', [GameController::class, 'update'])->name('games.update');
    Route::delete('/games/{game}', [GameController::class, 'destroy'])->name('games.destroy');

    Route::get('/payments', [PaymentController::class, 'index'])->name('payments');
    Route::post('/payments/records/{record}/toggle', [PaymentController::class, 'toggle'])->name('payments.toggle');
    Route::post('/payments/mark-all-paid', [PaymentController::class, 'markAllPaid'])->name('payments.mark-all');
    Route::post('/payments/price', [PaymentController::class, 'setPrice'])->name('payments.price');
});
