@extends('layouts.app')

@section('title', 'Players')

@section('content')
    <div class="page-heading">
        <div>
            <p class="eyebrow">Roster</p>
            <h1>Players</h1>
            <p class="muted">Choose each player’s skill category. Shuttle payment history is available on the Payments page.</p>
        </div>
        <a class="button secondary" href="{{ route('admin.queue') }}">Back to courts</a>
    </div>

    <section class="card">
        <h2>Add a player</h2>
        <form method="POST" action="{{ route('admin.players.store') }}" class="player-form">
            @csrf
            <div class="field">
                <label for="name">Player name</label>
                <input id="name" name="name" value="{{ old('name') }}" maxlength="255" required>
            </div>
            <div class="field">
                <label for="category">Category</label>
                <select id="category" name="category" required>
                    @foreach (['Beginner', 'Intermediate', 'Advance'] as $category)
                        <option value="{{ $category }}" @selected(old('category') === $category)>{{ $category }}</option>
                    @endforeach
                </select>
            </div>
            <button class="button primary" type="submit">Add player</button>
        </form>
    </section>

    <section class="card">
        <h2>Registered players ({{ $players->count() }})</h2>
        @forelse ($players as $player)
            <div class="player-edit-row">
                <form method="POST" action="{{ route('admin.players.update', $player) }}" class="player-form">
                    @csrf
                    @method('PUT')
                    <div class="field">
                        <label for="name-{{ $player->id }}">Name</label>
                        <input id="name-{{ $player->id }}" name="name" value="{{ $player->name }}" maxlength="255" required>
                    </div>
                    <div class="field">
                        <label for="category-{{ $player->id }}">Category</label>
                        <select id="category-{{ $player->id }}" name="category" required>
                            @foreach (['Beginner', 'Intermediate', 'Advance'] as $category)
                                <option value="{{ $category }}" @selected($player->category === $category)>{{ $category }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="player-edit-actions">
                        <button class="button small secondary" type="submit">Save</button>
                    </div>
                </form>
                <form method="POST" action="{{ route('admin.players.destroy', $player) }}">
                    @csrf
                    @method('DELETE')
                    <button class="button small danger" type="submit" @disabled($player->shuttle_records_exists || $player->currently_playing_exists)>Delete</button>
                </form>
            </div>
        @empty
            <p class="empty-state">Add players to begin building today’s queue.</p>
        @endforelse
    </section>
@endsection
