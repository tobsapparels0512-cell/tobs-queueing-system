@extends('layouts.app')

@section('title', 'Edit game')

@section('content')
    <div class="page-heading">
        <div>
            <p class="eyebrow">{{ $game->game_date->format('F j, Y') }} · Court {{ $game->court_number }}</p>
            <h1>Edit game #{{ $game->shuttle_number }}</h1>
            <p class="muted">Select exactly four distinct players. Fixed pairs cannot be split, and players on another court are unavailable.</p>
        </div>
        <a class="button secondary" href="{{ route('admin.queue') }}">Back to today</a>
    </div>

    <section class="card">
        <div class="section-heading">
            <div>
                <h2>{{ ucfirst($game->status) }} game · {{ $game->shuttleRecords->max('usage_number') ?? 0 }} shuttle{{ $game->shuttleRecords->max('usage_number') === 1 ? '' : 's' }} charged</h2>
                <p class="muted">Started {{ $game->started_at->format('F j, Y \a\t g:i A') }}</p>
            </div>
        </div>
        <form method="POST" action="{{ route('admin.games.update', $game) }}" class="stack">
            @csrf
            @method('PUT')
            <fieldset class="player-picker game-picker">
                <legend>Game players</legend>
                @foreach ($players as $player)
                    <label class="check-row">
                        <input type="checkbox" name="players[]" value="{{ $player->id }}" @checked(in_array((int) $player->id, $selectedIds, true))>
                        <span>{{ $player->name }}</span>
                        <span class="category">{{ $player->category }}</span>
                    </label>
                @endforeach
            </fieldset>
            <button class="button primary" type="submit">Save four players</button>
        </form>
        <div class="divider"></div>
        <form method="POST" action="{{ route('admin.games.destroy', $game) }}">
            @csrf
            @method('DELETE')
            <button class="button danger" type="submit">Delete this game and its shuttle records</button>
        </form>
    </section>
@endsection
