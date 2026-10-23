<?php

namespace App\Services;

use App\Models\FixedPair;
use App\Models\Game;
use App\Models\Player;
use App\Models\QueueEntry;
use App\Models\ShuttleRecord;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QueueManager
{
    /**
     * @return list<string>
     */
    public function previewNextPlayerNames(string $date): array
    {
        $playerIds = $this->previewNextPlayerIds($date);

        if ($playerIds === null) {
            return [];
        }

        $players = Player::query()->whereKey($playerIds)->get()->keyBy('id');

        return array_map(fn (int $playerId): string => $players->get($playerId)->name, $playerIds);
    }

    /**
     * @return list<int>|null
     */
    public function previewNextPlayerIds(string $date): ?array
    {
        return $this->upcomingMatchups($date)[0]['player_ids'] ?? null;
    }

    /**
     * @return list<array{matchup_number: int, court_number: int|null, locked: bool, player_ids: list<int>, players: list<Player>}>
     */
    public function upcomingMatchups(string $date): array
    {
        $this->ensureUpcomingMatchups($date);
        $matchups = DB::table('daily_matchups')
            ->where('matchup_date', $date)
            ->orderBy('matchup_number')
            ->get();
        $playerIds = $matchups->flatMap(
            fn (object $matchup): array => $this->decodePlayerIds((string) $matchup->player_ids),
        )->unique()->values();
        $players = Player::query()->whereKey($playerIds)->get()->keyBy('id');

        return $matchups->map(function (object $matchup) use ($players): array {
            $ids = $this->decodePlayerIds((string) $matchup->player_ids);

            return [
                'matchup_number' => (int) $matchup->matchup_number,
                'court_number' => $matchup->court_number === null ? null : (int) $matchup->court_number,
                'locked' => (bool) $matchup->locked,
                'player_ids' => $ids,
                'players' => array_map(fn (int $playerId): Player => $players->get($playerId), $ids),
            ];
        })->all();
    }

    public function setMatchupLocked(string $date, int $matchupNumber, bool $locked): void
    {
        DB::transaction(function () use ($date, $matchupNumber, $locked): void {
            $updated = DB::table('daily_matchups')
                ->where('matchup_date', $date)
                ->where('matchup_number', $matchupNumber)
                ->update(['locked' => $locked, 'updated_at' => now()]);

            if ($updated !== 1) {
                throw ValidationException::withMessages([
                    'matchup' => 'This upcoming matchup is no longer available.',
                ]);
            }

            if (! $locked && ! $this->isCustomMatchupMode($date)) {
                $this->refreshDailyMatchups($date);
            }
        });
    }

    public function isCustomMatchupMode(string $date): bool
    {
        return (bool) DB::table('daily_matchup_settings')
            ->where('matchup_date', $date)
            ->value('custom_mode');
    }

    public function hasRefreshableMatchups(string $date): bool
    {
        $matchups = DB::table('daily_matchups')
            ->where('matchup_date', $date)
            ->get();
        $lockedMatchups = $this->validLockedMatchups($date, $matchups);
        $lockedPlayerIds = $lockedMatchups
            ->flatMap(fn (object $matchup): array => $this->decodePlayerIds((string) $matchup->player_ids))
            ->all();

        return $this->matchWaitingPlayerGroups($date, $lockedPlayerIds) !== [];
    }

    public function refreshUnlockedMatchups(string $date): void
    {
        DB::transaction(function () use ($date): void {
            $matchups = DB::table('daily_matchups')
                ->where('matchup_date', $date)
                ->orderBy('matchup_number')
                ->lockForUpdate()
                ->get();
            $lockedMatchups = $this->validLockedMatchups($date, $matchups);
            $lockedPlayerIds = $lockedMatchups
                ->flatMap(fn (object $matchup): array => $this->decodePlayerIds((string) $matchup->player_ids))
                ->all();

            if ($this->matchWaitingPlayerGroups($date, $lockedPlayerIds) === []) {
                throw ValidationException::withMessages([
                    'matchup' => 'There are not enough eligible waiting players to refresh a matchup.',
                ]);
            }

            DB::table('daily_matchup_settings')->where('matchup_date', $date)->delete();
            $this->refreshDailyMatchups($date);
        });
    }

    /**
     * @param  array<int, int|null>  $assignments
     */
    public function saveCustomMatchups(string $date, array $assignments): void
    {
        DB::transaction(function () use ($date, $assignments): void {
            $entries = QueueEntry::query()
                ->where('queue_date', $date)
                ->where('status', 'waiting')
                ->orderBy('position')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $waitingPlayerIds = $entries->map(fn (QueueEntry $entry): int => (int) $entry->player_id)->all();
            $submittedPlayerIds = array_map('intval', array_keys($assignments));
            sort($waitingPlayerIds);
            sort($submittedPlayerIds);

            if ($waitingPlayerIds !== $submittedPlayerIds) {
                throw ValidationException::withMessages([
                    'assignments' => 'The waiting queue changed. Reload and arrange all current waiting players.',
                ]);
            }

            $assignmentByPlayer = [];

            foreach ($assignments as $playerId => $matchupNumber) {
                $assignmentByPlayer[(int) $playerId] = $matchupNumber;
            }

            $groups = [];

            foreach ($entries as $entry) {
                $matchupNumber = $assignmentByPlayer[(int) $entry->player_id];

                if ($matchupNumber !== null) {
                    $groups[$matchupNumber][] = (int) $entry->player_id;
                }
            }

            foreach ($groups as $group) {
                if (count($group) !== 4) {
                    throw ValidationException::withMessages([
                        'assignments' => 'Each custom matchup must have exactly four players. Leave any remaining players unassigned.',
                    ]);
                }
            }

            $lockedMatchups = DB::table('daily_matchups')
                ->where('matchup_date', $date)
                ->where('locked', true)
                ->get();
            $lockedGroupKeys = [];

            foreach ($lockedMatchups as $lockedMatchup) {
                $lockedPlayerIds = $this->decodePlayerIds((string) $lockedMatchup->player_ids);
                $assignedGroupNumbers = array_unique(array_map(
                    fn (int $playerId): ?int => $assignmentByPlayer[$playerId] ?? null,
                    $lockedPlayerIds,
                ));

                if (count($assignedGroupNumbers) !== 1 || in_array(null, $assignedGroupNumbers, true)) {
                    throw ValidationException::withMessages([
                        'assignments' => 'Unlock a matchup before changing its players.',
                    ]);
                }

                $assignedPlayerIds = $groups[reset($assignedGroupNumbers)] ?? [];
                sort($lockedPlayerIds);
                sort($assignedPlayerIds);

                if ($lockedPlayerIds !== $assignedPlayerIds) {
                    throw ValidationException::withMessages([
                        'assignments' => 'Unlock a matchup before changing its players.',
                    ]);
                }

                $lockedGroupKeys[$this->matchupKey($lockedPlayerIds)] = true;
            }

            foreach (FixedPair::query()->where('queue_date', $date)->get() as $pair) {
                $playerAId = (int) $pair->player_a_id;
                $playerBId = (int) $pair->player_b_id;

                if (
                    (array_key_exists($playerAId, $assignmentByPlayer)
                        || array_key_exists($playerBId, $assignmentByPlayer))
                    && ($assignmentByPlayer[$playerAId] ?? null) !== ($assignmentByPlayer[$playerBId] ?? null)
                ) {
                    throw ValidationException::withMessages([
                        'assignments' => 'Fixed pairs must be assigned to the same matchup or both left unassigned.',
                    ]);
                }
            }

            $courtPreferences = DB::table('daily_matchups')
                ->where('matchup_date', $date)
                ->get()
                ->mapWithKeys(fn (object $matchup): array => [
                    $this->matchupKey($this->decodePlayerIds((string) $matchup->player_ids)) => $matchup->court_number === null
                        ? null
                        : (int) $matchup->court_number,
                ])
                ->all();

            ksort($groups, SORT_NUMERIC);
            $this->setCustomMatchupMode($date);
            DB::table('daily_matchups')->where('matchup_date', $date)->delete();

            foreach (array_values($groups) as $index => $playerIds) {
                $this->insertMatchup(
                    $date,
                    $index + 1,
                    $courtPreferences[$this->matchupKey($playerIds)] ?? null,
                    $playerIds,
                    isset($lockedGroupKeys[$this->matchupKey($playerIds)]),
                );
            }
        });
    }

    public function useAutomaticMatchups(string $date): void
    {
        DB::transaction(function () use ($date): void {
            DB::table('daily_matchup_settings')->where('matchup_date', $date)->delete();
            $this->refreshDailyMatchups($date);
        });
    }

    /**
     * @param  list<int>  $playerIds
     */
    public function updateNextMatchup(string $date, int $matchupNumber, array $playerIds, ?int $courtNumber): ?int
    {
        if (count($playerIds) !== 4 || count(array_unique($playerIds)) !== 4) {
            throw ValidationException::withMessages(['players' => 'Choose exactly four different players for the next matchup.']);
        }

        return DB::transaction(function () use ($date, $matchupNumber, $playerIds, $courtNumber): ?int {
            $matchups = DB::table('daily_matchups')
                ->where('matchup_date', $date)
                ->orderBy('matchup_number')
                ->lockForUpdate()
                ->get();
            $matchup = $matchups->firstWhere('matchup_number', $matchupNumber);

            if ($matchup === null) {
                throw ValidationException::withMessages(['matchup' => 'This upcoming matchup is no longer available.']);
            }

            if ((bool) $matchup->locked) {
                throw ValidationException::withMessages(['matchup' => 'Unlock this matchup before editing its players or court.']);
            }

            $entries = QueueEntry::query()
                ->where('queue_date', $date)
                ->where('status', 'waiting')
                ->whereIn('player_id', $playerIds)
                ->lockForUpdate()
                ->pluck('player_id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if (count($entries) !== 4) {
                throw ValidationException::withMessages(['players' => 'Every player in the next matchup must still be waiting in today’s queue.']);
            }

            $reservedPlayerIds = $matchups
                ->filter(fn (object $row): bool => (int) $row->matchup_number < $matchupNumber)
                ->flatMap(fn (object $row): array => $this->decodePlayerIds((string) $row->player_ids))
                ->all();

            $isCustomMatchupMode = $this->isCustomMatchupMode($date);

            if (! $isCustomMatchupMode && array_intersect($playerIds, $reservedPlayerIds) !== []) {
                throw ValidationException::withMessages(['players' => 'A player already assigned to an earlier matchup cannot be selected again.']);
            }

            $selected = array_flip($playerIds);

            foreach (FixedPair::query()->where('queue_date', $date)->get() as $pair) {
                $containsA = isset($selected[(int) $pair->player_a_id]);
                $containsB = isset($selected[(int) $pair->player_b_id]);

                if ($containsA !== $containsB) {
                    throw ValidationException::withMessages(['players' => 'A fixed pair cannot be split between matchups. Select both players or neither.']);
                }
            }

            foreach ($playerIds as $playerId) {
                $pair = $this->pairForPlayer($date, $playerId);

                if ($pair !== null) {
                    $partnerId = (int) ($pair->player_a_id === $playerId ? $pair->player_b_id : $pair->player_a_id);
                    $partnerIsWaiting = QueueEntry::query()
                        ->where('queue_date', $date)
                        ->where('player_id', $partnerId)
                        ->where('status', 'waiting')
                        ->exists();

                    if ($partnerIsWaiting && ! isset($selected[$partnerId])) {
                        throw ValidationException::withMessages(['players' => 'A fixed pair cannot be split between matchups.']);
                    }
                }
            }

            if ($isCustomMatchupMode) {
                $this->updateCustomMatchup(
                    $date,
                    $matchupNumber,
                    $playerIds,
                    $courtNumber,
                    $matchups,
                );

                return $courtNumber;
            }

            $lockedTail = $matchups
                ->filter(fn (object $row): bool => (int) $row->matchup_number > $matchupNumber && (bool) $row->locked)
                ->values();
            $lockedTailPlayerIds = $lockedTail
                ->flatMap(fn (object $row): array => $this->decodePlayerIds((string) $row->player_ids))
                ->all();

            if (array_intersect($playerIds, $lockedTailPlayerIds) !== []) {
                throw ValidationException::withMessages(['players' => 'Players in a locked matchup cannot be moved. Unlock that matchup first.']);
            }

            $tailCourtPreferences = $matchups
                ->filter(fn (object $row): bool => (int) $row->matchup_number > $matchupNumber)
                ->mapWithKeys(fn (object $row): array => [
                    $this->matchupKey($this->decodePlayerIds((string) $row->player_ids)) => $row->court_number === null
                        ? null
                        : (int) $row->court_number,
                ])
                ->all();

            DB::table('daily_matchups')
                ->where('matchup_date', $date)
                ->where('matchup_number', $matchupNumber)
                ->update([
                    'player_ids' => json_encode($playerIds, JSON_THROW_ON_ERROR),
                    'court_number' => $courtNumber,
                    'updated_at' => now(),
                ]);

            DB::table('daily_matchups')
                ->where('matchup_date', $date)
                ->where('matchup_number', '>', $matchupNumber)
                ->delete();

            $reservedPlayerIds = [...$reservedPlayerIds, ...$playerIds, ...$lockedTailPlayerIds];
            $remainingGroups = $this->matchWaitingPlayerGroups($date, $reservedPlayerIds);
            $this->replaceMatchupTail($date, $matchupNumber + 1, $matchups, $remainingGroups, $tailCourtPreferences, $lockedTail);

            return $courtNumber;
        });
    }

    /**
     * @param  list<int>  $playerIds
     */
    public function addPlayers(string $date, array $playerIds): void
    {
        $playerIds = array_values(array_unique($playerIds));

        if ($playerIds === [] || Player::whereKey($playerIds)->count() !== count($playerIds)) {
            throw ValidationException::withMessages(['players' => 'Choose at least one registered player.']);
        }

        DB::transaction(function () use ($date, $playerIds): void {
            $alreadyQueued = QueueEntry::query()
                ->where('queue_date', $date)
                ->whereIn('player_id', $playerIds)
                ->exists();
            $alreadyPlaying = Game::query()
                ->where('game_date', $date)
                ->where('status', 'playing')
                ->whereHas('players', fn ($query) => $query->whereIn('players.id', $playerIds))
                ->exists();

            if ($alreadyQueued || $alreadyPlaying) {
                throw ValidationException::withMessages(['players' => 'A selected player is already in today’s queue or playing.']);
            }

            $position = (int) QueueEntry::query()->where('queue_date', $date)->max('position');

            foreach ($playerIds as $playerId) {
                QueueEntry::create([
                    'queue_date' => $date,
                    'player_id' => $playerId,
                    'status' => 'waiting',
                    'position' => ++$position,
                ]);
            }

            $this->refreshDailyMatchups($date);
        });
    }

    public function registerAndQueuePlayer(string $date, string $name, string $category): Player
    {
        return DB::transaction(function () use ($date, $name, $category): Player {
            $player = Player::create([
                'name' => $name,
                'category' => $category,
            ]);

            $this->addPlayers($date, [(int) $player->id]);

            return $player;
        });
    }

    public function moveWaitingPlayer(string $date, int $playerId, string $direction): void
    {
        DB::transaction(function () use ($date, $playerId, $direction): void {
            $entries = QueueEntry::query()
                ->where('queue_date', $date)
                ->where('status', 'waiting')
                ->orderBy('position')
                ->orderBy('id')
                ->get();
            $ids = $entries->modelKeys();
            $index = array_search($playerId, $ids, true);

            if ($index === false) {
                throw ValidationException::withMessages(['player' => 'Only waiting players can be reordered.']);
            }

            $target = $direction === 'up' ? $index - 1 : $index + 1;

            if (! isset($ids[$target])) {
                return;
            }

            [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];

            foreach ($ids as $position => $id) {
                QueueEntry::query()
                    ->where('queue_date', $date)
                    ->whereKey($id)
                    ->update(['position' => $position + 1]);
            }

            $this->refreshDailyMatchups($date);
        });
    }

    public function removeFromQueue(string $date, int $playerId): void
    {
        DB::transaction(function () use ($date, $playerId): void {
            $entry = QueueEntry::query()
                ->where('queue_date', $date)
                ->where('player_id', $playerId)
                ->firstOrFail();

            if ($entry->status === 'playing') {
                throw ValidationException::withMessages(['player' => 'A player on court cannot be removed from the queue.']);
            }

            if ($entry->status !== 'waiting') {
                throw ValidationException::withMessages(['player' => 'Only waiting players can be moved to resting.']);
            }

            $pair = $this->pairForPlayer($date, $playerId);

            if ($pair !== null) {
                $pairEntries = QueueEntry::query()
                    ->where('queue_date', $date)
                    ->whereIn('player_id', [$pair->player_a_id, $pair->player_b_id])
                    ->get();

                if ($pairEntries->count() !== 2 || $pairEntries->contains('status', 'playing')) {
                    throw ValidationException::withMessages(['player' => 'Both members of a fixed pair must be off court before moving them to resting.']);
                }

                QueueEntry::query()
                    ->whereKey($pairEntries->modelKeys())
                    ->update(['status' => 'resting']);
            } else {
                $entry->update(['status' => 'resting']);
            }

            $this->refreshDailyMatchups($date);
        });
    }

    public function removeRestingPlayer(string $date, int $playerId): int
    {
        return DB::transaction(function () use ($date, $playerId): int {
            $entry = QueueEntry::query()
                ->where('queue_date', $date)
                ->where('player_id', $playerId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($entry->status !== 'resting') {
                throw ValidationException::withMessages([
                    'player' => 'Only resting players can be removed from today’s queue.',
                ]);
            }

            $playerIds = [$playerId];
            $pair = $this->pairForPlayer($date, $playerId);

            if ($pair !== null) {
                $playerIds = [(int) $pair->player_a_id, (int) $pair->player_b_id];
                $pairEntries = QueueEntry::query()
                    ->where('queue_date', $date)
                    ->whereIn('player_id', $playerIds)
                    ->lockForUpdate()
                    ->get();

                if (
                    $pairEntries->count() !== 2
                    || $pairEntries->contains(fn (QueueEntry $pairEntry): bool => $pairEntry->status !== 'resting')
                ) {
                    throw ValidationException::withMessages([
                        'player' => 'Both members of a fixed pair must be resting before they can be removed.',
                    ]);
                }

                $pair->delete();
            }

            QueueEntry::query()
                ->where('queue_date', $date)
                ->whereIn('player_id', $playerIds)
                ->delete();

            $this->refreshDailyMatchups($date);

            return count($playerIds);
        });
    }

    public function requeue(string $date, ?int $playerId = null): void
    {
        DB::transaction(function () use ($date, $playerId): void {
            $resting = QueueEntry::query()
                ->where('queue_date', $date)
                ->where('status', 'resting')
                ->orderBy('position')
                ->orderBy('id')
                ->get()
                ->keyBy('player_id');

            if ($playerId !== null) {
                if (! $resting->has($playerId)) {
                    throw ValidationException::withMessages(['player' => 'Only resting players can be re-queued.']);
                }

                $pair = $this->pairForPlayer($date, $playerId);
                $playerIds = [$playerId];

                if ($pair !== null) {
                    $partnerId = (int) ($pair->player_a_id === $playerId ? $pair->player_b_id : $pair->player_a_id);
                    $partner = QueueEntry::query()
                        ->where('queue_date', $date)
                        ->where('player_id', $partnerId)
                        ->first();

                    if ($partner === null || $partner->status === 'playing') {
                        throw ValidationException::withMessages(['player' => 'Both members of a fixed pair must be off court to re-queue them.']);
                    }

                    $playerIds = [$pair->player_a_id, $pair->player_b_id];
                }

                $this->appendAsWaiting($date, $playerIds);
                $this->refreshDailyMatchups($date);

                return;
            }

            $alreadyAdded = [];
            $groups = [];

            foreach ($resting as $entry) {
                $playerId = (int) $entry->player_id;

                if (isset($alreadyAdded[$playerId])) {
                    continue;
                }

                $pair = $this->pairForPlayer($date, $playerId);

                if ($pair !== null) {
                    $pairIds = [(int) $pair->player_a_id, (int) $pair->player_b_id];
                    $bothResting = $resting->has($pairIds[0]) && $resting->has($pairIds[1]);

                    if (! $bothResting) {
                        continue;
                    }

                    $groups[] = $pairIds;
                    $alreadyAdded[$pairIds[0]] = true;
                    $alreadyAdded[$pairIds[1]] = true;

                    continue;
                }

                $groups[] = [$playerId];
                $alreadyAdded[$playerId] = true;
            }

            foreach ($groups as $playerIds) {
                $this->appendAsWaiting($date, $playerIds);
            }

            $this->refreshDailyMatchups($date);
        });
    }

    public function pair(string $date, int $playerAId, int $playerBId): FixedPair
    {
        if ($playerAId === $playerBId) {
            throw ValidationException::withMessages(['players' => 'Choose two different players.']);
        }

        return DB::transaction(function () use ($date, $playerAId, $playerBId): FixedPair {
            $entries = QueueEntry::query()
                ->where('queue_date', $date)
                ->whereIn('player_id', [$playerAId, $playerBId])
                ->get()
                ->keyBy('player_id');

            if ($entries->count() !== 2 || $entries->contains('status', 'playing')) {
                throw ValidationException::withMessages(['players' => 'Both players must be in today’s queue and off court before pairing.']);
            }

            if ($this->pairForPlayer($date, $playerAId) !== null || $this->pairForPlayer($date, $playerBId) !== null) {
                throw ValidationException::withMessages(['players' => 'A player can belong to only one fixed pair per day.']);
            }

            $matchupByPlayer = [];

            foreach (DB::table('daily_matchups')
                ->where('matchup_date', $date)
                ->get() as $matchup) {
                foreach ($this->decodePlayerIds((string) $matchup->player_ids) as $playerId) {
                    $matchupByPlayer[$playerId] = [
                        'matchup_number' => (int) $matchup->matchup_number,
                        'locked' => (bool) $matchup->locked,
                    ];
                }
            }

            $matchupA = $matchupByPlayer[$playerAId] ?? null;
            $matchupB = $matchupByPlayer[$playerBId] ?? null;
            $sameMatchup = $matchupA !== null
                && $matchupB !== null
                && $matchupA['matchup_number'] === $matchupB['matchup_number'];
            $crossesLockedMatchup = ($matchupA['locked'] ?? false)
                || ($matchupB['locked'] ?? false);

            if (
                ! $sameMatchup
                && ($crossesLockedMatchup || ($this->isCustomMatchupMode($date) && ($matchupA !== null || $matchupB !== null)))
            ) {
                throw ValidationException::withMessages([
                    'players' => 'Players in a locked or custom matchup can only be paired with a player in the same matchup.',
                ]);
            }

            $playerIds = [$playerAId, $playerBId];
            sort($playerIds);

            $pair = FixedPair::create([
                'queue_date' => $date,
                'player_a_id' => $playerIds[0],
                'player_b_id' => $playerIds[1],
            ]);

            if ($entries->contains('status', 'resting')) {
                QueueEntry::query()
                    ->where('queue_date', $date)
                    ->whereIn('player_id', $playerIds)
                    ->update(['status' => 'resting']);
            }

            $this->refreshDailyMatchups($date);

            return $pair;
        });
    }

    public function unpair(FixedPair $pair): void
    {
        DB::transaction(function () use ($pair): void {
            $date = $pair->queue_date->format('Y-m-d');
            $pair->delete();
            $this->refreshDailyMatchups($date);
        });
    }

    public function advanceCourt(string $date, int $courtNumber): ?Game
    {
        return DB::transaction(function () use ($date, $courtNumber): ?Game {
            $this->ensureUpcomingMatchups($date);
            $currentGame = Game::query()
                ->where('game_date', $date)
                ->where('court_number', $courtNumber)
                ->where('status', 'playing')
                ->first();

            if ($currentGame !== null) {
                $currentGame->update([
                    'status' => 'finished',
                    'finished_at' => now(),
                ]);
                QueueEntry::query()
                    ->where('queue_date', $date)
                    ->whereIn('player_id', $currentGame->players()->pluck('players.id'))
                    ->update(['status' => 'resting']);
            }

            $matchup = DB::table('daily_matchups')
                ->where('matchup_date', $date)
                ->orderBy('matchup_number')
                ->where(fn ($query) => $query
                    ->whereNull('court_number')
                    ->orWhere('court_number', $courtNumber))
                ->first();

            if ($matchup === null) {
                if ($currentGame !== null) {
                    $this->refreshDailyMatchups($date);
                }

                return null;
            }

            $playerIds = $this->decodePlayerIds((string) $matchup->player_ids);
            $shuttleNumber = (int) Game::query()->where('game_date', $date)->max('shuttle_number') + 1;
            $game = Game::create([
                'game_date' => $date,
                'court_number' => $courtNumber,
                'shuttle_number' => $shuttleNumber,
                'status' => 'playing',
                'started_at' => now(),
            ]);
            $players = Player::query()->whereKey($playerIds)->get()->keyBy('id');

            foreach ($playerIds as $playerId) {
                $game->players()->attach($playerId, [
                    'player_category' => $players->get($playerId)->category,
                ]);
            }

            QueueEntry::query()
                ->where('queue_date', $date)
                ->whereIn('player_id', $playerIds)
                ->update(['status' => 'playing']);
            DB::table('daily_matchups')->where('id', $matchup->id)->delete();
            $this->refreshDailyMatchups($date);

            return $game;
        });
    }

    /**
     * @return array{matchup_number: int, court_number: int|null, player_ids: list<int>, players: list<Player>}|null
     */
    public function nextMatchupForCourt(string $date, int $courtNumber): ?array
    {
        foreach ($this->upcomingMatchups($date) as $matchup) {
            if ($matchup['court_number'] === null || $matchup['court_number'] === $courtNumber) {
                return $matchup;
            }
        }

        return null;
    }

    public function addShuttleToCourt(string $date, int $courtNumber): ?int
    {
        return DB::transaction(function () use ($date, $courtNumber): ?int {
            $game = Game::query()
                ->where('game_date', $date)
                ->where('court_number', $courtNumber)
                ->where('status', 'playing')
                ->lockForUpdate()
                ->first();

            if ($game === null) {
                return null;
            }

            $currentPlayers = $game->players()->get()->keyBy('id');

            if ($currentPlayers->count() !== 4) {
                throw ValidationException::withMessages([
                    'court' => 'This court does not have exactly four recorded players. Edit the game before adding a shuttle.',
                ]);
            }

            $usageNumber = (int) $game->shuttleRecords()->max('usage_number') + 1;

            foreach ($currentPlayers as $player) {
                ShuttleRecord::create([
                    'game_id' => $game->id,
                    'player_id' => $player->id,
                    'player_category' => $player->pivot->player_category,
                    'usage_number' => $usageNumber,
                    'paid' => false,
                ]);
            }

            return $usageNumber;
        });
    }

    /**
     * @param  list<int>  $playerIds
     */
    public function updateGame(Game $game, array $playerIds): void
    {
        $playerIds = array_values(array_unique($playerIds));

        if (count($playerIds) !== 4 || Player::whereKey($playerIds)->count() !== 4) {
            throw ValidationException::withMessages(['players' => 'A game must contain exactly four different registered players.']);
        }

        DB::transaction(function () use ($game, $playerIds): void {
            $otherCourtPlayer = Game::query()
                ->where('status', 'playing')
                ->whereDate('game_date', $game->game_date->format('Y-m-d'))
                ->whereKeyNot($game->id)
                ->whereHas('players', fn ($query) => $query->whereIn('players.id', $playerIds))
                ->exists();

            if ($otherCourtPlayer) {
                throw ValidationException::withMessages(['players' => 'A selected player is already playing on another court.']);
            }

            $gameDate = $game->game_date->format('Y-m-d');
            if ($game->status === 'playing') {
                DB::table('daily_matchups')->where('matchup_date', $gameDate)->delete();
            }

            foreach (FixedPair::query()->where('queue_date', $gameDate)->get() as $pair) {
                if ($game->started_at->lt($pair->created_at)) {
                    continue;
                }

                $containsA = in_array((int) $pair->player_a_id, $playerIds, true);
                $containsB = in_array((int) $pair->player_b_id, $playerIds, true);

                if ($containsA !== $containsB) {
                    throw ValidationException::withMessages(['players' => 'A fixed pair cannot be split between games.']);
                }
            }

            $oldParticipants = $game->players()->get()->keyBy('id');
            $oldRecords = $game->shuttleRecords()->get();
            $oldRecordsByPlayerAndUsage = $oldRecords->keyBy(
                fn (ShuttleRecord $record): string => $record->player_id.'-'.$record->usage_number,
            );
            $oldPlayerIds = $oldParticipants->keys()->map(fn ($id): int => (int) $id)->all();
            $usageCount = (int) $oldRecords->max('usage_number');
            $players = Player::query()->whereKey($playerIds)->get()->keyBy('id');
            $participantCategories = [];

            foreach ($playerIds as $playerId) {
                $participantCategories[$playerId] = $oldParticipants->get($playerId)?->pivot->player_category
                    ?? $players->get($playerId)->category;
            }

            $game->shuttleRecords()->delete();
            $game->players()->detach();

            foreach ($playerIds as $playerId) {
                $game->players()->attach($playerId, [
                    'player_category' => $participantCategories[$playerId],
                ]);
            }

            for ($usageNumber = 1; $usageNumber <= $usageCount; $usageNumber++) {
                foreach ($playerIds as $playerId) {
                    $oldRecord = $oldRecordsByPlayerAndUsage->get($playerId.'-'.$usageNumber);

                    ShuttleRecord::create([
                        'game_id' => $game->id,
                        'player_id' => $playerId,
                        'player_category' => $oldRecord?->player_category ?? $participantCategories[$playerId],
                        'usage_number' => $usageNumber,
                        'paid' => (bool) ($oldRecord?->paid ?? false),
                    ]);
                }
            }

            if ($game->status !== 'playing') {
                return;
            }

            $removedPlayerIds = array_values(array_diff($oldPlayerIds, $playerIds));

            if ($removedPlayerIds !== []) {
                $this->putAtQueueFront($game->game_date->format('Y-m-d'), $removedPlayerIds);
            }

            $date = $game->game_date->format('Y-m-d');
            $position = (int) QueueEntry::query()->where('queue_date', $date)->min('position') - 1;

            foreach ($playerIds as $playerId) {
                QueueEntry::updateOrCreate(
                    ['queue_date' => $date, 'player_id' => $playerId],
                    ['status' => 'playing', 'position' => $position++],
                );
            }

            $this->refreshDailyMatchups($date);
        });
    }

    public function deleteGame(Game $game): void
    {
        DB::transaction(function () use ($game): void {
            $date = $game->game_date->format('Y-m-d');

            if ($game->status === 'playing') {
                $playerIds = $game->players()
                    ->pluck('players.id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();
                $this->putAtQueueFront($date, $playerIds);
            }

            $game->delete();
            $this->refreshDailyMatchups($date);
        });
    }

    /**
     * @param  list<int>  $excludedPlayerIds
     * @return list<list<int>>
     */
    private function matchWaitingPlayerGroups(string $date, array $excludedPlayerIds = []): array
    {
        $entries = QueueEntry::query()
            ->with('player')
            ->where('queue_date', $date)
            ->where('status', 'waiting')
            ->when($excludedPlayerIds !== [], fn ($query) => $query->whereNotIn('player_id', $excludedPlayerIds))
            ->orderBy('position')
            ->orderBy('id')
            ->get();
        $entryByPlayer = $entries->keyBy('player_id');
        $pairByPlayer = [];

        foreach (FixedPair::query()->where('queue_date', $date)->get() as $pair) {
            $pairByPlayer[$pair->player_a_id] = $pair;
            $pairByPlayer[$pair->player_b_id] = $pair;
        }

        $units = [];
        $visited = [];

        foreach ($entries as $entry) {
            $playerId = (int) $entry->player_id;

            if (isset($visited[$playerId])) {
                continue;
            }

            $pair = $pairByPlayer[$playerId] ?? null;

            if ($pair !== null) {
                $partnerId = (int) ($pair->player_a_id === $playerId ? $pair->player_b_id : $pair->player_a_id);

                if (! $entryByPlayer->has($partnerId)) {
                    $visited[$playerId] = true;

                    continue;
                }

                $partnerEntry = $entryByPlayer->get($partnerId);
                $visited[$playerId] = true;
                $visited[$partnerId] = true;
                $players = [$entry->player, $partnerEntry->player];
                $order = min((int) $entry->position, (int) $partnerEntry->position);
            } else {
                $visited[$playerId] = true;
                $players = [$entry->player];
                $order = (int) $entry->position;
            }

            $units[] = [
                'ids' => array_map(fn (Player $player): int => (int) $player->id, $players),
                'order' => $order,
                'skill' => array_sum(array_map(fn (Player $player): int => $this->skillRank($player->category), $players)) / count($players),
                'ranks' => array_map(fn (Player $player): int => $this->skillRank($player->category), $players),
            ];
        }

        usort($units, fn (array $left, array $right): int => $left['order'] <=> $right['order']);
        $groups = [];
        $homogeneousUnitsByRank = [];

        foreach ($units as $unit) {
            if (count(array_unique($unit['ranks'])) === 1) {
                $rank = $unit['ranks'][0];
                $homogeneousUnitsByRank[$rank][] = $unit;
            }
        }

        $completeRankCount = count(array_filter(
            $homogeneousUnitsByRank,
            fn (array $rankUnits): bool => array_sum(array_map(fn (array $unit): int => count($unit['ids']), $rankUnits)) >= 4,
        ));

        if ($completeRankCount >= 2) {
            $usedPlayerIds = [];

            foreach ($homogeneousUnitsByRank as $rankUnits) {
                usort($rankUnits, fn (array $left, array $right): int => $left['order'] <=> $right['order']);
                $selectedUnits = [];
                $selectedCount = 0;

                foreach ($rankUnits as $unit) {
                    if ($selectedCount + count($unit['ids']) > 4) {
                        continue;
                    }

                    $selectedUnits[] = $unit;
                    $selectedCount += count($unit['ids']);

                    if ($selectedCount === 4) {
                        break;
                    }
                }

                if ($selectedCount !== 4) {
                    continue;
                }

                $groups[] = [
                    'player_ids' => array_merge(...array_column($selectedUnits, 'ids')),
                    'order' => max(array_column($selectedUnits, 'order')),
                ];
                $usedPlayerIds = [...$usedPlayerIds, ...array_merge(...array_column($selectedUnits, 'ids'))];
            }

            usort($groups, fn (array $left, array $right): int => $left['order'] <=> $right['order']);
            $units = array_values(array_filter(
                $units,
                fn (array $unit): bool => array_intersect($unit['ids'], $usedPlayerIds) === [],
            ));
        }

        $scheduledGroups = array_column($groups, 'player_ids');

        while (true) {
            $anchor = $units[0] ?? null;

            if ($anchor === null) {
                break;
            }

            $otherUnits = array_slice($units, 1);
            usort($otherUnits, fn (array $left, array $right): int => (
                abs($left['skill'] - $anchor['skill']) <=> abs($right['skill'] - $anchor['skill'])
            ) ?: ($left['order'] <=> $right['order']));
            $selectedUnits = [$anchor];
            $selectedCount = count($anchor['ids']);

            foreach ($otherUnits as $unit) {
                if ($selectedCount + count($unit['ids']) > 4) {
                    continue;
                }

                $selectedUnits[] = $unit;
                $selectedCount += count($unit['ids']);

                if ($selectedCount === 4) {
                    break;
                }
            }

            if ($selectedCount !== 4) {
                break;
            }

            usort($selectedUnits, fn (array $left, array $right): int => $left['order'] <=> $right['order']);
            $selectedPlayerIds = array_merge(...array_column($selectedUnits, 'ids'));
            $scheduledGroups[] = $selectedPlayerIds;
            $units = array_values(array_filter(
                $units,
                fn (array $unit): bool => array_intersect($unit['ids'], $selectedPlayerIds) === [],
            ));
        }

        return $scheduledGroups;
    }

    /**
     * @return list<int>
     */
    private function decodePlayerIds(string $encodedPlayerIds): array
    {
        return array_map('intval', json_decode($encodedPlayerIds, true, flags: JSON_THROW_ON_ERROR));
    }

    private function ensureUpcomingMatchups(string $date): void
    {
        if ($this->isCustomMatchupMode($date)) {
            return;
        }

        $scheduledPlayerIds = DB::table('daily_matchups')
            ->where('matchup_date', $date)
            ->orderBy('matchup_number')
            ->get()
            ->flatMap(fn (object $matchup): array => $this->decodePlayerIds((string) $matchup->player_ids))
            ->sort()
            ->values()
            ->all();
        $expectedPlayerIds = collect($this->matchWaitingPlayerGroups($date))
            ->flatten()
            ->sort()
            ->values()
            ->all();

        if ($scheduledPlayerIds !== $expectedPlayerIds) {
            $this->refreshDailyMatchups($date);
        }
    }

    private function refreshDailyMatchups(string $date): void
    {
        if ($this->isCustomMatchupMode($date)) {
            $this->refreshCustomMatchups($date);

            return;
        }

        $existingMatchups = DB::table('daily_matchups')
            ->where('matchup_date', $date)
            ->orderBy('matchup_number')
            ->get();
        $courtPreferences = $existingMatchups->mapWithKeys(fn (object $matchup): array => [
            $this->matchupKey($this->decodePlayerIds((string) $matchup->player_ids)) => $matchup->court_number === null
                ? null
                : (int) $matchup->court_number,
        ])
            ->all();
        $lockedMatchups = $this->validLockedMatchups($date, $existingMatchups);
        $lockedPlayerIds = $lockedMatchups
            ->flatMap(fn (object $matchup): array => $this->decodePlayerIds((string) $matchup->player_ids))
            ->all();
        $groups = $this->matchWaitingPlayerGroups($date, $lockedPlayerIds);

        $this->replaceMatchupRows($date, $existingMatchups, $groups, $courtPreferences, $lockedMatchups);
    }

    /**
     * @param  list<int>  $playerIds
     * @param  iterable<object>  $matchups
     */
    private function updateCustomMatchup(
        string $date,
        int $matchupNumber,
        array $playerIds,
        ?int $courtNumber,
        iterable $matchups,
    ): void {
        $selectedPlayerIds = array_flip($playerIds);
        $groups = [];

        foreach ($matchups as $matchup) {
            $existingPlayerIds = $this->decodePlayerIds((string) $matchup->player_ids);

            if (
                (int) $matchup->matchup_number !== $matchupNumber
                && array_intersect($existingPlayerIds, array_keys($selectedPlayerIds)) !== []
            ) {
                throw ValidationException::withMessages([
                    'players' => 'Use “Arrange all waiting players manually” to move players between custom matchups.',
                ]);
            }

            if ((int) $matchup->matchup_number === $matchupNumber) {
                $groups[] = ['player_ids' => $playerIds, 'court_number' => $courtNumber];

                continue;
            }

            $groups[] = [
                'player_ids' => $existingPlayerIds,
                'court_number' => $matchup->court_number === null ? null : (int) $matchup->court_number,
                'locked' => (bool) $matchup->locked,
            ];
        }

        DB::table('daily_matchups')->where('matchup_date', $date)->delete();

        foreach ($groups as $index => $group) {
            $this->insertMatchup(
                $date,
                $index + 1,
                $group['court_number'],
                $group['player_ids'],
                $group['locked'],
            );
        }
    }

    /**
     * @param  Collection<int, object>  $existingMatchups
     * @param  list<list<int>>  $groups
     * @param  array<string, int|null>  $courtPreferences
     * @param  Collection<int, object>  $lockedMatchups
     */
    private function replaceMatchupRows(
        string $date,
        Collection $existingMatchups,
        array $groups,
        array $courtPreferences,
        Collection $lockedMatchups,
    ): void {
        $lockedByNumber = $lockedMatchups->keyBy('matchup_number');
        $scheduled = [];
        $groupIndex = 0;

        foreach ($existingMatchups as $existingMatchup) {
            $lockedMatchup = $lockedByNumber->get($existingMatchup->matchup_number);

            if ($lockedMatchup !== null) {
                $scheduled[] = [
                    'player_ids' => $this->decodePlayerIds((string) $lockedMatchup->player_ids),
                    'court_number' => $lockedMatchup->court_number === null
                        ? null
                        : (int) $lockedMatchup->court_number,
                    'locked' => true,
                ];

                continue;
            }

            if (isset($groups[$groupIndex])) {
                $playerIds = $groups[$groupIndex++];
                $scheduled[] = [
                    'player_ids' => $playerIds,
                    'court_number' => $courtPreferences[$this->matchupKey($playerIds)] ?? null,
                    'locked' => false,
                ];
            }
        }

        while (isset($groups[$groupIndex])) {
            $playerIds = $groups[$groupIndex++];
            $scheduled[] = [
                'player_ids' => $playerIds,
                'court_number' => $courtPreferences[$this->matchupKey($playerIds)] ?? null,
                'locked' => false,
            ];
        }

        DB::table('daily_matchups')->where('matchup_date', $date)->delete();

        foreach ($scheduled as $index => $matchup) {
            $this->insertMatchup(
                $date,
                $index + 1,
                $matchup['court_number'],
                $matchup['player_ids'],
                $matchup['locked'],
            );
        }
    }

    /**
     * @param  list<list<int>>  $groups
     * @param  Collection<int, object>  $existingMatchups
     * @param  array<string, int|null>  $courtPreferences
     * @param  Collection<int, object>  $lockedTail
     */
    private function replaceMatchupTail(
        string $date,
        int $firstMatchupNumber,
        Collection $existingMatchups,
        array $groups,
        array $courtPreferences,
        Collection $lockedTail,
    ): void {
        $tailRows = $existingMatchups->filter(
            fn (object $matchup): bool => (int) $matchup->matchup_number >= $firstMatchupNumber,
        );
        $lockedByNumber = $lockedTail->keyBy('matchup_number');
        $scheduled = [];
        $groupIndex = 0;

        foreach ($tailRows as $tailRow) {
            $lockedMatchup = $lockedByNumber->get($tailRow->matchup_number);

            if ($lockedMatchup !== null) {
                $scheduled[] = [
                    'player_ids' => $this->decodePlayerIds((string) $lockedMatchup->player_ids),
                    'court_number' => $lockedMatchup->court_number === null
                        ? null
                        : (int) $lockedMatchup->court_number,
                    'locked' => true,
                ];

                continue;
            }

            if (isset($groups[$groupIndex])) {
                $playerIds = $groups[$groupIndex++];
                $scheduled[] = [
                    'player_ids' => $playerIds,
                    'court_number' => $courtPreferences[$this->matchupKey($playerIds)] ?? null,
                    'locked' => false,
                ];
            }
        }

        while (isset($groups[$groupIndex])) {
            $playerIds = $groups[$groupIndex++];
            $scheduled[] = [
                'player_ids' => $playerIds,
                'court_number' => $courtPreferences[$this->matchupKey($playerIds)] ?? null,
                'locked' => false,
            ];
        }

        DB::table('daily_matchups')
            ->where('matchup_date', $date)
            ->where('matchup_number', '>=', $firstMatchupNumber)
            ->delete();

        foreach ($scheduled as $index => $matchup) {
            $this->insertMatchup(
                $date,
                $firstMatchupNumber + $index,
                $matchup['court_number'],
                $matchup['player_ids'],
                $matchup['locked'],
            );
        }
    }

    private function refreshCustomMatchups(string $date): void
    {
        $waitingPlayerIds = QueueEntry::query()
            ->where('queue_date', $date)
            ->where('status', 'waiting')
            ->pluck('player_id')
            ->map(fn ($playerId): int => (int) $playerId)
            ->all();
        $waitingPlayerIdLookup = array_fill_keys($waitingPlayerIds, true);
        $matchups = DB::table('daily_matchups')
            ->where('matchup_date', $date)
            ->orderBy('matchup_number')
            ->get();
        $validMatchups = [];
        $matchupByPlayer = [];
        $invalidMatchupNumbers = [];

        foreach ($matchups as $matchup) {
            $playerIds = $this->decodePlayerIds((string) $matchup->player_ids);
            $uniquePlayerIds = array_unique($playerIds);

            if (
                count($playerIds) !== 4
                || count($uniquePlayerIds) !== 4
                || array_diff($playerIds, array_keys($waitingPlayerIdLookup)) !== []
            ) {
                $invalidMatchupNumbers[(int) $matchup->matchup_number] = true;

                continue;
            }

            $validMatchups[] = $matchup;

            foreach ($playerIds as $playerId) {
                $matchupByPlayer[$playerId] = (int) $matchup->matchup_number;
            }
        }

        foreach (FixedPair::query()->where('queue_date', $date)->get() as $pair) {
            $playerAId = (int) $pair->player_a_id;
            $playerBId = (int) $pair->player_b_id;

            if (
                isset($waitingPlayerIdLookup[$playerAId], $waitingPlayerIdLookup[$playerBId])
                && ($matchupByPlayer[$playerAId] ?? null) !== ($matchupByPlayer[$playerBId] ?? null)
            ) {
                if (isset($matchupByPlayer[$playerAId])) {
                    $invalidMatchupNumbers[$matchupByPlayer[$playerAId]] = true;
                }

                if (isset($matchupByPlayer[$playerBId])) {
                    $invalidMatchupNumbers[$matchupByPlayer[$playerBId]] = true;
                }
            }
        }

        DB::table('daily_matchups')->where('matchup_date', $date)->delete();
        $matchupNumber = 1;

        foreach ($validMatchups as $matchup) {
            if (isset($invalidMatchupNumbers[(int) $matchup->matchup_number])) {
                continue;
            }

            $this->insertMatchup(
                $date,
                $matchupNumber++,
                $matchup->court_number === null ? null : (int) $matchup->court_number,
                $this->decodePlayerIds((string) $matchup->player_ids),
                (bool) $matchup->locked,
            );
        }
    }

    /**
     * @param  Collection<int, object>  $matchups
     * @return Collection<int, object>
     */
    private function validLockedMatchups(string $date, Collection $matchups): Collection
    {
        $waitingPlayerIds = QueueEntry::query()
            ->where('queue_date', $date)
            ->where('status', 'waiting')
            ->pluck('player_id')
            ->map(fn ($playerId): int => (int) $playerId)
            ->all();
        $waitingPlayerIdLookup = array_fill_keys($waitingPlayerIds, true);
        $lockedMatchups = $matchups->filter(function (object $matchup) use ($waitingPlayerIdLookup): bool {
            if (! (bool) $matchup->locked) {
                return false;
            }

            $playerIds = $this->decodePlayerIds((string) $matchup->player_ids);

            return count($playerIds) === 4
                && count(array_unique($playerIds)) === 4
                && array_diff($playerIds, array_keys($waitingPlayerIdLookup)) === [];
        });
        $lockedMatchupByPlayer = [];

        foreach ($lockedMatchups as $matchup) {
            foreach ($this->decodePlayerIds((string) $matchup->player_ids) as $playerId) {
                $lockedMatchupByPlayer[$playerId] = (int) $matchup->matchup_number;
            }
        }

        $invalidMatchupNumbers = [];

        foreach (FixedPair::query()->where('queue_date', $date)->get() as $pair) {
            $playerAId = (int) $pair->player_a_id;
            $playerBId = (int) $pair->player_b_id;

            if (
                isset($waitingPlayerIdLookup[$playerAId], $waitingPlayerIdLookup[$playerBId])
                && isset($lockedMatchupByPlayer[$playerAId])
                && $lockedMatchupByPlayer[$playerAId] !== ($lockedMatchupByPlayer[$playerBId] ?? null)
            ) {
                $invalidMatchupNumbers[$lockedMatchupByPlayer[$playerAId]] = true;
                if (isset($lockedMatchupByPlayer[$playerBId])) {
                    $invalidMatchupNumbers[$lockedMatchupByPlayer[$playerBId]] = true;
                }
            }

            if (
                isset($waitingPlayerIdLookup[$playerAId], $waitingPlayerIdLookup[$playerBId])
                && isset($lockedMatchupByPlayer[$playerBId])
                && ! isset($lockedMatchupByPlayer[$playerAId])
            ) {
                $invalidMatchupNumbers[$lockedMatchupByPlayer[$playerBId]] = true;
            }
        }

        return $lockedMatchups->reject(
            fn (object $matchup): bool => isset($invalidMatchupNumbers[(int) $matchup->matchup_number]),
        );
    }

    private function setCustomMatchupMode(string $date): void
    {
        DB::table('daily_matchup_settings')->updateOrInsert(
            ['matchup_date' => $date],
            ['custom_mode' => true, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    /**
     * @param  list<int>  $playerIds
     */
    private function matchupKey(array $playerIds): string
    {
        sort($playerIds);

        return implode('-', $playerIds);
    }

    /**
     * @param  list<int>  $playerIds
     */
    private function insertMatchup(
        string $date,
        int $matchupNumber,
        ?int $courtNumber,
        array $playerIds,
        bool $locked = false,
    ): void {
        DB::table('daily_matchups')->insert([
            'matchup_date' => $date,
            'matchup_number' => $matchupNumber,
            'court_number' => $courtNumber,
            'locked' => $locked,
            'player_ids' => json_encode($playerIds, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function skillRank(string $category): int
    {
        return match ($category) {
            'Beginner' => 0,
            'Intermediate' => 1,
            'Advance' => 2,
            default => throw new \UnexpectedValueException('Unknown player category.'),
        };
    }

    private function pairForPlayer(string $date, int $playerId): ?FixedPair
    {
        return FixedPair::query()
            ->where('queue_date', $date)
            ->where(fn ($query) => $query->where('player_a_id', $playerId)->orWhere('player_b_id', $playerId))
            ->first();
    }

    /**
     * @param  list<int>  $playerIds
     */
    private function appendAsWaiting(string $date, array $playerIds): void
    {
        $position = (int) QueueEntry::query()->where('queue_date', $date)->max('position');

        foreach ($playerIds as $playerId) {
            QueueEntry::query()
                ->where('queue_date', $date)
                ->where('player_id', $playerId)
                ->update(['status' => 'waiting', 'position' => ++$position]);
        }
    }

    /**
     * @param  list<int>  $playerIds
     */
    private function putAtQueueFront(string $date, array $playerIds): void
    {
        $position = (int) QueueEntry::query()->where('queue_date', $date)->min('position') - count($playerIds);

        foreach ($playerIds as $playerId) {
            QueueEntry::updateOrCreate(
                ['queue_date' => $date, 'player_id' => $playerId],
                ['status' => 'waiting', 'position' => $position++],
            );
        }
    }
}
