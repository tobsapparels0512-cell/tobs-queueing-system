@extends('layouts.app')

@section('title', 'Payments')

@section('content')
    <div class="page-heading">
        <div>
            <p class="eyebrow">Shuttle accounting</p>
            <h1>Payments</h1>
            <p class="muted">Search for a player and date to review shuttles, mark payments, and see the amount owed.</p>
        </div>
        <a class="button secondary" href="{{ route('admin.queue') }}">Back to courts</a>
    </div>

    <section class="card">
        <form method="GET" action="{{ route('admin.payments') }}" class="player-form">
            <div class="field">
                <label for="name">Search player name</label>
                <input id="name" name="name" value="{{ $name }}" placeholder="e.g. Alex" maxlength="255">
            </div>
            <div class="field">
                <label for="date">Date</label>
                <input id="date" name="date" type="date" value="{{ $date }}" required>
            </div>
            <button class="button primary" type="submit">Show shuttles</button>
        </form>
        @if ($name !== '' && $players->isEmpty())
            <p class="empty-state">No registered player matches “{{ $name }}”.</p>
        @elseif ($players->count() > 1 && $player === null)
            <p class="empty-state">Several players match. Choose the correct player:</p>
            <div class="matching-players">
                @foreach ($players as $matchingPlayer)
                    <a class="button small secondary" href="{{ route('admin.payments', ['player_id' => $matchingPlayer->id, 'date' => $date]) }}">
                        {{ $matchingPlayer->name }} · {{ $matchingPlayer->category }}
                    </a>
                @endforeach
            </div>
        @endif
    </section>

    @if ($player)
        <section class="card">
            <div class="section-heading">
                <div>
                    <p class="eyebrow">{{ $date }}</p>
                    <h2>{{ $player->name }} · {{ $player->category }}</h2>
                    <p class="muted">{{ $records->count() }} shuttle{{ $records->count() === 1 ? '' : 's' }} used · {{ $unpaidCount }} unpaid</p>
                </div>
                @if ($unpaidCount > 0)
                    <form method="POST" action="{{ route('admin.payments.mark-all') }}">
                        @csrf
                        <input type="hidden" name="player_id" value="{{ $player->id }}">
                        <input type="hidden" name="date" value="{{ $date }}">
                        <button class="button primary" type="submit">Mark all paid</button>
                    </form>
                @endif
            </div>

            @if ($price !== '')
                <p class="amount-owed">Still owed: {{ number_format((float) $amountOwed, 2) }}</p>
            @endif

            @forelse ($records as $record)
                <article class="payment-row">
                    <div>
                        <strong>Game #{{ $record->game->shuttle_number }} · Shuttle {{ $record->usage_number }} · Court {{ $record->game->court_number }}</strong>
                        <span class="muted"> · {{ $record->game->started_at->format('g:i A') }}</span>
                        <p class="muted small-text">
                            Played with:
                            {{ $record->game->shuttleRecords
                                ->where('usage_number', $record->usage_number)
                                ->where('player_id', '!=', $player->id)
                                ->map(fn ($other) => $other->player->name)
                                ->join(', ') }}
                        </p>
                    </div>
                    <form method="POST" action="{{ route('admin.payments.toggle', $record) }}">
                        @csrf
                        <button class="button small {{ $record->paid ? 'secondary' : 'primary' }}" type="submit">
                            {{ $record->paid ? 'Paid · undo' : 'Mark paid' }}
                        </button>
                    </form>
                </article>
            @empty
                <p class="empty-state">No shuttle records for this player on this date.</p>
            @endforelse
        </section>
    @endif

    <section class="card">
        <p class="eyebrow">Optional</p>
        <h2>Price per shuttle</h2>
        <form method="POST" action="{{ route('admin.payments.price') }}" class="player-form">
            @csrf
            <div class="field">
                <label for="price">Amount (leave blank to turn off)</label>
                <input id="price" name="price" type="number" min="0" max="9999.99" step="0.01" value="{{ $price }}" placeholder="0.00">
            </div>
            <button class="button secondary" type="submit">Save price</button>
        </form>
    </section>
@endsection
