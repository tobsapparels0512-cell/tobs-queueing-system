@extends('layouts.app')

@section('title', 'Today’s queue')

@section('content')
    <div class="page-heading">
        <div>
            <p class="eyebrow">{{ \Illuminate\Support\Carbon::parse($date)->format('l, F j, Y') }}</p>
            <h1>Today’s courts</h1>
            <p class="muted">Choose players for today. Finished players rest until you re-queue them.</p>
        </div>
        <div class="row-actions">
            <button class="button primary" type="button" data-open-dialog="quick-add-player-modal">Add player</button>
            <a class="button secondary" href="{{ route('admin.players') }}">Manage players</a>
        </div>
    </div>

    <section class="card next-matchup-card" aria-labelledby="next-matchup-heading">
        <div class="section-heading">
            <div>
                <p class="eyebrow">Coming up</p>
                <h2 id="next-matchup-heading">Upcoming matchups</h2>
                <p class="muted small-text">Court preferences are optional. Open courts take the earliest eligible matchup; if its preferred court is busy, the next eligible matchup can go first.</p>
            </div>
            <span class="status-pill {{ $upcomingMatchups !== [] ? 'playing' : 'vacant' }}">
                {{ count($upcomingMatchups) }} {{ count($upcomingMatchups) === 1 ? 'matchup' : 'matchups' }}
            </span>
        </div>
        <div class="matchup-toolbar">
            <p class="muted small-text">Refresh rebuilds unlocked matchups from the waiting queue while preserving locked groups.</p>
            <form method="POST" action="{{ route('admin.queue.matchups.refresh') }}">
                @csrf
                <button class="button secondary" type="submit" @disabled(! $canRefreshMatchups)>
                    Refresh unlocked matchups
                </button>
            </form>
        </div>
        <details class="matchup-editor custom-matchup-editor" @if ($errors->has('assignments')) open @endif>
            <summary>Arrange all waiting players manually</summary>
            <p class="muted small-text">Choose a group for each player. Every matchup needs exactly four players; anyone left unassigned stays waiting. Fixed pairs must share a group.</p>
            @if ($entries->where('status', 'waiting')->isNotEmpty())
                <form method="POST" action="{{ route('admin.queue.matchups.custom') }}" class="stack top-gap">
                    @csrf
                    <label for="custom-player-search">Search waiting players</label>
                    <input id="custom-player-search" type="search" placeholder="Type a player name…" autocomplete="off">
                    <fieldset class="player-picker custom-player-picker">
                        <legend>Assign players to matchups</legend>
                        @foreach ($entries->where('status', 'waiting') as $entry)
                            <label class="custom-assignment-row" data-custom-player-option data-player-name="{{ \Illuminate\Support\Str::lower($entry->player->name) }}">
                                <span class="player-details">
                                    <strong>{{ $entry->player->name }}</strong>
                                    <span class="category">{{ $entry->player->category }}</span>
                                    @if ($pairs->contains(fn ($pair) => $pair->player_a_id === $entry->player_id || $pair->player_b_id === $entry->player_id))
                                        <span class="pair-tag">Fixed pair</span>
                                    @endif
                                </span>
                                <select id="custom-player-group-{{ $entry->player_id }}" name="assignments[{{ $entry->player_id }}]" aria-label="Matchup for {{ $entry->player->name }}">
                                    <option value="" @selected(old('assignments.'.$entry->player_id, $matchupAssignments[$entry->player_id] ?? '') === '')>Unassigned — stays waiting</option>
                                    @foreach (range(1, $customMatchupGroupCount) as $groupNumber)
                                        <option value="{{ $groupNumber }}" @selected((int) old('assignments.'.$entry->player_id, $matchupAssignments[$entry->player_id] ?? 0) === $groupNumber)>Matchup {{ $groupNumber }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endforeach
                        <p id="custom-player-no-results" class="empty-state" hidden>No waiting players match this search.</p>
                    </fieldset>
                    @error('assignments')
                        <p class="form-error" role="alert">{{ $message }}</p>
                    @enderror
                    <div class="row-actions">
                        <button class="button primary" type="submit">Save custom matchups</button>
                        @if ($isCustomMatchupMode)
                            <button class="button secondary" type="submit" formaction="{{ route('admin.queue.matchups.automatic') }}" formnovalidate>Restore automatic matching</button>
                        @endif
                    </div>
                </form>
            @else
                <p class="empty-state">Add waiting players before arranging custom matchups.</p>
                @if ($isCustomMatchupMode)
                    <form method="POST" action="{{ route('admin.queue.matchups.automatic') }}" class="top-gap">
                        @csrf
                        <button class="button secondary" type="submit">Restore automatic matching</button>
                    </form>
                @endif
            @endif
        </details>
        @forelse ($upcomingMatchups as $matchup)
            <article class="upcoming-matchup">
                <div class="matchup-heading">
                    <div>
                        <span class="matchup-number">{{ $matchup['matchup_number'] }}</span>
                        <strong>Matchup {{ $matchup['matchup_number'] }}</strong>
                    </div>
                    <div class="row-actions">
                        <span class="status-pill {{ $matchup['locked'] ? 'playing' : 'vacant' }}">
                            {{ $matchup['locked'] ? 'Locked' : ($matchup['court_number'] === null ? 'Any open court' : 'Prefers Court '.$matchup['court_number']) }}
                        </span>
                        <form method="POST" action="{{ route('admin.queue.matchup.lock', $matchup['matchup_number']) }}">
                            @csrf
                            <input type="hidden" name="locked" value="{{ $matchup['locked'] ? '0' : '1' }}">
                            <button class="button small secondary" type="submit">
                                {{ $matchup['locked'] ? 'Unlock matchup' : 'Lock matchup' }}
                            </button>
                        </form>
                    </div>
                </div>
                <ol class="matchup-player-list">
                    @foreach ($matchup['players'] as $nextPlayer)
                        <li class="matchup-player">
                            <strong>{{ $nextPlayer->name }}</strong>
                            <span class="category">{{ $nextPlayer->category }}</span>
                            @if ($pairs->contains(fn ($pair) => $pair->player_a_id === $nextPlayer->id || $pair->player_b_id === $nextPlayer->id))
                                <span class="pair-tag">Fixed pair</span>
                            @endif
                        </li>
                    @endforeach
                </ol>

                @if ($matchup['locked'])
                    <p class="muted small-text matchup-locked-note">This group will stay unchanged when waiting players are added or reordered.</p>
                @else
                    <details class="matchup-editor">
                        <summary>Edit players or court</summary>
                        <form method="POST" action="{{ route('admin.queue.matchup.update', $matchup['matchup_number']) }}" class="stack top-gap">
                            @csrf
                            @method('PUT')
                            <label for="matchup-player-search-{{ $matchup['matchup_number'] }}">Search waiting players</label>
                            <input id="matchup-player-search-{{ $matchup['matchup_number'] }}" type="search" data-matchup-search="{{ $matchup['matchup_number'] }}" placeholder="Type a player name…" autocomplete="off">
                            <p class="matchup-selection-count" id="matchup-selection-count-{{ $matchup['matchup_number'] }}" aria-live="polite"></p>
                            <fieldset class="player-picker matchup-picker">
                                <legend>Select exactly four. Fixed pairs must stay together.</legend>
                                @foreach ($entries->where('status', 'waiting') as $entry)
                                    <label class="check-row matchup-player-option" data-matchup-option="{{ $matchup['matchup_number'] }}" data-player-name="{{ \Illuminate\Support\Str::lower($entry->player->name) }}">
                                        <input type="checkbox" name="players[]" value="{{ $entry->player_id }}" @checked(in_array((int) $entry->player_id, $matchup['player_ids'], true))>
                                        <span>{{ $entry->player->name }}</span>
                                        <span class="category">{{ $entry->player->category }}</span>
                                        @if ($pairs->contains(fn ($pair) => $pair->player_a_id === $entry->player_id || $pair->player_b_id === $entry->player_id))
                                            <span class="pair-tag">Fixed pair</span>
                                        @endif
                                    </label>
                                @endforeach
                                <p id="matchup-player-no-results-{{ $matchup['matchup_number'] }}" class="empty-state" hidden>No waiting players match this search.</p>
                            </fieldset>
                            <label for="matchup-court-{{ $matchup['matchup_number'] }}">Assigned court (optional)</label>
                            <select id="matchup-court-{{ $matchup['matchup_number'] }}" name="court_number">
                                <option value="" @selected($matchup['court_number'] === null)>Any open court</option>
                                @foreach (range(1, 3) as $courtOption)
                                    <option value="{{ $courtOption }}" @selected($matchup['court_number'] === $courtOption)>Prefer Court {{ $courtOption }}</option>
                                @endforeach
                            </select>
                            <button class="button secondary" type="submit">Save matchup</button>
                        </form>
                    </details>
                @endif
            </article>
        @empty
            <p class="empty-state">There are not enough eligible waiting players to make a complete matchup. Waiting players stay in line until a full group can be formed.</p>
        @endforelse
    </section>

    <section class="court-grid" aria-label="Courts">
        @foreach (range(1, 3) as $court)
            @php
                $activeGame = $games->first(fn ($game) => $game->court_number == $court && $game->status === 'playing');
                $activePlayers = $activeGame?->players ?? collect();
                $shuttleCount = $activeGame?->shuttleRecords->max('usage_number') ?? 0;
                $nextMatchup = $nextMatchupsByCourt[$court];
                $nextMatchupNames = $nextMatchup !== null
                    ? array_map(fn ($player) => $player->name, $nextMatchup['players'])
                    : [];
            @endphp
            <article class="card court-card">
                <div class="section-heading">
                    <div>
                        <p class="eyebrow">Court {{ $court }}</p>
                        <h2>{{ $activeGame ? 'Playing now' : 'Court vacant' }}</h2>
                    </div>
                    <span class="status-pill {{ $activeGame ? 'playing' : 'vacant' }}">{{ $activeGame ? 'LIVE' : 'OPEN' }}</span>
                </div>
                @if ($activeGame)
                    <p class="muted">Game #{{ $activeGame->shuttle_number }} · {{ $activeGame->started_at->format('g:i A') }}</p>
                    <p class="shuttle-count" aria-live="polite">
                        <span aria-hidden="true">🏸</span>
                        {{ $shuttleCount }} shuttle{{ $shuttleCount === 1 ? '' : 's' }} charged · {{ $shuttleCount }} charge{{ $shuttleCount === 1 ? '' : 's' }} per player
                    </p>
                    <ul class="player-list compact">
                        @foreach ($activePlayers as $courtPlayer)
                            <li>
                                <span>
                                    {{ $courtPlayer->name }}
                                    @if ($pairs->contains(fn ($pair) => $pair->player_a_id === $courtPlayer->id || $pair->player_b_id === $courtPlayer->id))
                                        <span class="pair-tag">Fixed pair · same side</span>
                                    @endif
                                </span>
                                <span class="category">{{ $courtPlayer->pivot->player_category }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <a class="text-link" href="{{ route('admin.games.edit', $activeGame) }}">Edit this game</a>
                @else
                    @if ($nextMatchup !== null)
                        <p class="muted">Next up: {{ implode(', ', $nextMatchupNames) }}</p>
                    @else
                        <p class="muted">No complete matchup is available for this court right now.</p>
                    @endif
                @endif
                @if ($activeGame)
                    <div class="court-actions">
                        <form method="POST" action="{{ route('admin.courts.shuttle', $court) }}">
                            @csrf
                            <button class="button secondary full-width" type="submit">🏸 Add shuttle</button>
                        </form>
                        <form method="POST" action="{{ route('admin.courts.advance', $court) }}"
                              data-confirm-title="{{ $nextMatchup !== null ? 'Vacate Court '.$court.' and call next?' : 'Finish game on Court '.$court.'?' }}"
                              data-confirm-label="{{ $nextMatchup !== null ? 'Vacate & call next' : 'Finish game' }}"
                              data-confirm-message="{{ $nextMatchup !== null
                                  ? 'These players will play on this court:'
                                  : 'No eligible next matchup is available for this court yet.' }}"
                              @if ($nextMatchup !== null)
                                  data-confirm-players="{{ json_encode($nextMatchupNames, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) }}"
                              @endif>
                            @csrf
                            <button class="button primary full-width" type="submit">{{ $nextMatchup !== null ? 'Vacate & call next' : 'Finish game' }}</button>
                        </form>
                    </div>
                @elseif ($nextMatchup !== null)
                    <form method="POST" action="{{ route('admin.courts.advance', $court) }}"
                          data-court-fill-form
                          data-confirm-title="Fill Court {{ $court }} from the queue?"
                          data-confirm-label="Fill Court {{ $court }}"
                          data-confirm-message="These players will play on this court:"
                          data-confirm-players="{{ json_encode($nextMatchupNames, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) }}">
                        @csrf
                        <button class="button secondary full-width" type="button" data-court-fill-trigger>Fill from queue</button>
                    </form>
                @endif
            </article>
        @endforeach
    </section>

    <dialog class="app-modal" id="quick-add-player-modal" aria-labelledby="quick-add-player-title">
        <div class="modal-icon" aria-hidden="true">🏸</div>
        <h2 id="quick-add-player-title">Add player to today’s queue</h2>
        <p>Register a new player and add them to the waiting queue.</p>
        <form method="POST" action="{{ route('admin.queue.player.store') }}" class="stack">
            @csrf
            <input type="hidden" name="queue_modal" value="1">
            <label for="quick-player-name">Player name</label>
            <input id="quick-player-name" name="name" value="{{ old('name') }}" maxlength="255" required>
            <label for="quick-player-category">Category</label>
            <select id="quick-player-category" name="category" required>
                @foreach (['Beginner', 'Intermediate', 'Advance'] as $category)
                    <option value="{{ $category }}" @selected(old('category', 'Beginner') === $category)>{{ $category }}</option>
                @endforeach
            </select>
            <div class="modal-actions">
                <button class="button secondary" type="button" data-close-dialog>Cancel</button>
                <button class="button primary" type="submit">Add to today’s queue</button>
            </div>
        </form>
    </dialog>

    <div class="two-column">
        <section class="card">
            <div class="section-heading">
                <div>
                    <p class="eyebrow">Queue</p>
                    <h2>Waiting ({{ $entries->where('status', 'waiting')->count() }})</h2>
                </div>
            </div>
            @if ($entries->where('status', 'waiting')->isEmpty())
                <p class="empty-state">No one is waiting. Add registered players below.</p>
            @else
                <ol class="queue-list">
                    @foreach ($entries->where('status', 'waiting') as $entry)
                        @php
                            $waitingPair = $pairs->first(fn ($pair) => $pair->player_a_id === $entry->player_id || $pair->player_b_id === $entry->player_id);
                            $restingMessage = $entry->player->name.' will move to resting.';

                            if ($waitingPair !== null) {
                                $partner = $waitingPair->player_a_id === $entry->player_id
                                    ? $waitingPair->playerB
                                    : $waitingPair->playerA;
                                $restingMessage = $entry->player->name.' and '.$partner->name.' are a fixed pair and will both move to resting.';
                            }
                        @endphp
                        <li class="queue-row">
                            <span class="queue-number">{{ $loop->iteration }}</span>
                            <div class="player-details">
                                <strong>{{ $entry->player->name }}</strong>
                                <span class="category">{{ $entry->player->category }}</span>
                                @if ($waitingPair !== null)
                                    <span class="pair-tag">Fixed pair</span>
                                @endif
                            </div>
                            <div class="row-actions">
                                <form method="POST" action="{{ route('admin.queue.move', $entry->player) }}">
                                    @csrf
                                    <input type="hidden" name="direction" value="up">
                                    <button class="icon-button" type="submit" aria-label="Move {{ $entry->player->name }} up">↑</button>
                                </form>
                                <form method="POST" action="{{ route('admin.queue.move', $entry->player) }}">
                                    @csrf
                                    <input type="hidden" name="direction" value="down">
                                    <button class="icon-button" type="submit" aria-label="Move {{ $entry->player->name }} down">↓</button>
                                </form>
                                <form method="POST"
                                      action="{{ route('admin.queue.destroy', $entry->player) }}"
                                      data-confirm-title="Move player to resting?"
                                      data-confirm-label="Move to resting"
                                      data-confirm-message="{{ $restingMessage }}">
                                    @csrf
                                    @method('DELETE')
                                    <button class="button small danger" type="submit" aria-label="Move {{ $entry->player->name }} to resting">Move to resting</button>
                                </form>
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>

        <section class="card">
            <p class="eyebrow">Late arrivals</p>
            <h2>Add to today’s queue</h2>
            @if ($availablePlayers->isEmpty())
                <p class="empty-state">Every registered player is already queued or playing.</p>
            @else
                <form method="POST" action="{{ route('admin.queue.store') }}" class="stack">
                    @csrf
                    <label for="queue-player-search">Search players</label>
                    <input id="queue-player-search" type="search" placeholder="Type a player name…" autocomplete="off">
                    <fieldset class="player-picker">
                        <legend>Select one or more players</legend>
                        @foreach ($availablePlayers as $player)
                            <label class="check-row queue-player-option" data-player-name="{{ \Illuminate\Support\Str::lower($player->name) }}">
                                <input type="checkbox" name="players[]" value="{{ $player->id }}">
                                <span>{{ $player->name }}</span>
                                <span class="category">{{ $player->category }}</span>
                            </label>
                        @endforeach
                        <p id="queue-player-no-results" class="empty-state" hidden>No players match this search.</p>
                    </fieldset>
                    <button class="button primary" type="submit">Add selected players</button>
                </form>
            @endif
        </section>
    </div>

    <div class="two-column">
        <section class="card">
            <div class="section-heading">
                <div>
                    <p class="eyebrow">After a game</p>
                    <h2>Resting ({{ $entries->where('status', 'resting')->count() }})</h2>
                </div>
                @if ($entries->where('status', 'resting')->isNotEmpty())
                    <form method="POST" action="{{ route('admin.queue.requeue') }}">
                        @csrf
                        <button class="button secondary" type="submit">Re-queue all</button>
                    </form>
                @endif
            </div>
            @forelse ($entries->where('status', 'resting') as $entry)
                @php
                    $restingPair = $pairs->first(fn ($pair) => $pair->player_a_id === $entry->player_id || $pair->player_b_id === $entry->player_id);
                    $removeMessage = $entry->player->name.' will be removed from today’s queue. Their player profile and game/shuttle history will be kept.';

                    if ($restingPair !== null) {
                        $partner = $restingPair->player_a_id === $entry->player_id
                            ? $restingPair->playerB
                            : $restingPair->playerA;
                        $removeMessage = $entry->player->name.' and '.$partner->name.' are a fixed pair and will both be removed from today’s queue. Their player profiles and game/shuttle history will be kept.';
                    }
                @endphp
                <div class="resting-row">
                    <div>
                        <strong>{{ $entry->player->name }}</strong>
                        <span class="category">{{ $entry->player->category }}</span>
                        @if ($restingPair !== null)
                            <span class="pair-tag">Fixed pair</span>
                        @endif
                    </div>
                    <div class="row-actions">
                        <form method="POST" action="{{ route('admin.queue.requeue') }}">
                            @csrf
                            <input type="hidden" name="player_id" value="{{ $entry->player_id }}">
                            <button class="button small secondary" type="submit">Re-queue</button>
                        </form>
                        <form method="POST"
                              action="{{ route('admin.queue.resting.destroy', $entry->player) }}"
                              data-confirm-title="Remove player from today’s queue?"
                              data-confirm-label="{{ $restingPair !== null ? 'Remove pair' : 'Remove' }}"
                              data-confirm-message="{{ $removeMessage }}">
                            @csrf
                            @method('DELETE')
                            <button class="button small danger" type="submit" aria-label="{{ $restingPair !== null ? 'Remove fixed pair including '.$entry->player->name : 'Remove '.$entry->player->name }} from today’s queue">Remove</button>
                        </form>
                    </div>
                </div>
            @empty
                <p class="empty-state">Finished players appear here and never rejoin automatically.</p>
            @endforelse
        </section>

        <section class="card">
            <p class="eyebrow">Today only</p>
            <h2>Fixed pairs</h2>
            <p class="muted">Paired players are treated as one unit and never split across games.</p>
            @forelse ($pairs as $pair)
                <div class="resting-row">
                    <strong>{{ $pair->playerA->name }} + {{ $pair->playerB->name }}</strong>
                    <form method="POST" action="{{ route('admin.pairs.destroy', $pair) }}">
                        @csrf
                        @method('DELETE')
                        <button class="button small danger" type="submit">Unpair</button>
                    </form>
                </div>
            @empty
                <p class="empty-state">No fixed pairs for today.</p>
            @endforelse
            @php
                $pairableEntries = $entries->whereIn('status', ['waiting', 'resting']);
            @endphp
            @if ($pairableEntries->count() >= 2)
                <form method="POST" action="{{ route('admin.pairs.store') }}" class="stack top-gap">
                    @csrf
                    <label for="player_a_id">Pair two queued players</label>
                    <div class="pair-form">
                        <select id="player_a_id" name="player_a_id" required>
                            <option value="">First player</option>
                            @foreach ($pairableEntries as $entry)
                                <option value="{{ $entry->player_id }}">{{ $entry->player->name }}</option>
                            @endforeach
                        </select>
                        <select name="player_b_id" aria-label="Second player" required>
                            <option value="">Second player</option>
                            @foreach ($pairableEntries as $entry)
                                <option value="{{ $entry->player_id }}">{{ $entry->player->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <button class="button secondary" type="submit">Create fixed pair</button>
                </form>
            @endif
        </section>
    </div>

    <section class="card">
        <p class="eyebrow">Today’s record</p>
        <h2>Games</h2>
        @forelse ($games as $game)
            <div class="game-history-row">
                <div>
                    <strong>Game #{{ $game->shuttle_number }} · Court {{ $game->court_number }}</strong>
                    <span class="muted"> · {{ $game->started_at->format('g:i A') }} · {{ ucfirst($game->status) }}</span>
                    <div class="muted">
                        {{ $game->players->map(fn ($player) => $player->name)->join(', ') }}
                        · {{ $game->shuttleRecords->max('usage_number') ?? 0 }} shuttle{{ $game->shuttleRecords->max('usage_number') === 1 ? '' : 's' }} charged
                    </div>
                </div>
                <div class="row-actions">
                    <a class="button small secondary" href="{{ route('admin.games.edit', $game) }}">Edit</a>
                    <form method="POST" action="{{ route('admin.games.destroy', $game) }}">
                        @csrf
                        @method('DELETE')
                        <button class="button small danger" type="submit">Delete</button>
                    </form>
                </div>
            </div>
        @empty
            <p class="empty-state">No games have been played today.</p>
        @endforelse
    </section>
@endsection
