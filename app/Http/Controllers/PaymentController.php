<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\Player;
use App\Models\ShuttleRecord;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PaymentController extends Controller
{
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'player_id' => ['nullable', 'integer', 'exists:players,id'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $date = $validated['date'] ?? today()->toDateString();
        $name = trim($validated['name'] ?? '');
        $player = isset($validated['player_id'])
            ? Player::query()->findOrFail($validated['player_id'])
            : null;

        if ($player !== null) {
            $name = $player->name;
        }

        $players = $name === '' || $player !== null
            ? collect()
            : Player::query()->where('name', 'like', '%'.$name.'%')->orderBy('name')->get();

        if ($player === null && $name !== '') {
            $exactMatches = Player::query()
                ->whereRaw('LOWER(name) = ?', [Str::lower($name)])
                ->orderBy('name')
                ->get();

            if ($exactMatches->count() === 1) {
                $player = $exactMatches->first();
            } elseif ($exactMatches->count() > 1) {
                $players = $exactMatches;
            } elseif ($players->count() === 1) {
                $player = $players->first();
            }
        }

        $records = $player === null
            ? collect()
            : ShuttleRecord::query()
                ->with(['game.shuttleRecords.player', 'player'])
                ->where('player_id', $player->id)
                ->whereHas('game', fn ($query) => $query->where('game_date', $date))
                ->orderBy('game_id')
                ->orderBy('usage_number')
                ->get();
        $price = (string) (AppSetting::query()->where('key', 'shuttle_price')->value('value') ?? '');
        $unpaidCount = $records->where('paid', false)->count();
        $priceCents = $price === '' ? 0 : (int) round((float) $price * 100);

        return view('payments.index', [
            'date' => $date,
            'name' => $name,
            'players' => $players,
            'player' => $player,
            'records' => $records,
            'price' => $price,
            'unpaidCount' => $unpaidCount,
            'amountOwed' => number_format(($unpaidCount * $priceCents) / 100, 2, '.', ''),
        ]);
    }

    public function toggle(ShuttleRecord $record): RedirectResponse
    {
        DB::transaction(function () use ($record): void {
            $lockedRecord = ShuttleRecord::query()->lockForUpdate()->findOrFail($record->id);
            $lockedRecord->update(['paid' => ! $lockedRecord->paid]);
        });

        return back()->with('success', 'Payment status updated.');
    }

    public function markAllPaid(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'player_id' => ['required', 'integer', 'exists:players,id'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        DB::transaction(function () use ($validated): void {
            ShuttleRecord::query()
                ->where('player_id', $validated['player_id'])
                ->whereHas('game', fn ($query) => $query->where('game_date', $validated['date']))
                ->update(['paid' => true]);
        });

        return back()->with('success', 'All shuttles for this player and date are marked paid.');
    }

    public function setPrice(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'price' => ['nullable', 'numeric', 'min:0', 'max:9999.99'],
        ]);
        $value = ($validated['price'] ?? null) === null || $validated['price'] === ''
            ? ''
            : number_format((float) $validated['price'], 2, '.', '');

        DB::transaction(function () use ($value): void {
            AppSetting::updateOrCreate(['key' => 'shuttle_price'], ['value' => $value]);
        });

        return back()->with('success', 'Price per shuttle saved.');
    }
}
