@extends('layouts.app')

@section('title', 'Public shuttle log')

@section('content')
    <div class="page-heading">
        <div>
            <p class="eyebrow">Public · read-only</p>
            <h1>Shuttle log</h1>
            <p class="muted">A transparent record of every game and its four shuttle charges.</p>
        </div>
    </div>

    <section class="card">
        <form method="GET" action="{{ route('shuttle-log.index') }}" class="player-form date-filter">
            <div class="field">
                <label for="date">Choose a date</label>
                <input id="date" name="date" type="date" value="{{ $date }}" required>
            </div>
            <button class="button primary" type="submit">View log</button>
        </form>
    </section>

    @forelse ($games as $game)
        <section class="card log-game">
            <div class="section-heading">
                <div>
                    <p class="eyebrow">Game #{{ $game->shuttle_number }} · Court {{ $game->court_number }}</p>
                    <h2>{{ $game->started_at->format('g:i A') }}</h2>
                </div>
                <span class="status-pill {{ $game->status === 'playing' ? 'playing' : 'finished' }}">{{ ucfirst($game->status) }}</span>
            </div>
            <p class="muted">
                {{ $game->shuttleRecords->max('usage_number') ?? 0 }} shuttle{{ $game->shuttleRecords->max('usage_number') === 1 ? '' : 's' }} used in this game
            </p>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Player</th><th>Category</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($game->players as $player)
                            <tr>
                                <td>{{ $player->name }}</td>
                                <td>{{ $player->pivot->player_category }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($game->shuttleRecords->isEmpty())
                <p class="empty-state">No shuttles have been charged for this game yet.</p>
            @endif
            @foreach ($game->shuttleRecords->groupBy('usage_number') as $usageNumber => $records)
                <h3 class="shuttle-log-heading">Shuttle {{ $usageNumber }}</h3>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>Player</th><th>Category</th><th>Shuttle payment</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($records as $record)
                                <tr>
                                    <td>{{ $record->player->name }}</td>
                                    <td>{{ $record->player_category }}</td>
                                    <td><span class="paid-indicator {{ $record->paid ? 'is-paid' : 'is-unpaid' }}">{{ $record->paid ? 'Paid' : 'Unpaid' }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
        </section>
    @empty
        <section class="card">
            <p class="empty-state">No games are recorded for {{ \Illuminate\Support\Carbon::parse($date)->format('F j, Y') }}.</p>
        </section>
    @endforelse
@endsection
