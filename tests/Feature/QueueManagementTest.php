<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Player;
use App\Models\QueueEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class QueueManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_courts_group_the_anchor_with_the_closest_skill_levels(): void
    {
        $players = $this->createPlayers([
            'Advance', 'Advance', 'Advance', 'Advance',
            'Beginner', 'Beginner', 'Beginner', 'Beginner',
        ]);

        $this->addPlayers($players)
            ->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();

        $firstGame = Game::query()->where('court_number', 1)->firstOrFail();
        $this->assertSame(
            array_slice(array_map(fn (Player $player): int => $player->id, $players), 0, 4),
            $firstGame->players()->orderBy('players.id')->pluck('players.id')->map(fn ($id): int => (int) $id)->all(),
        );

        $this->postAsAdmin(route('admin.courts.advance', 2))->assertRedirect();
        $secondGame = Game::query()->where('court_number', 2)->firstOrFail();
        $beginnerIds = array_map(fn (Player $player): int => $player->id, array_slice($players, 4));
        $actualIds = $secondGame->players()
            ->orderBy('players.id')
            ->pluck('players.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        sort($beginnerIds);

        $this->assertSame($beginnerIds, $actualIds);
        $this->assertDatabaseCount('shuttle_records', 0);
        $this->assertDatabaseHas('queue_entries', [
            'queue_date' => today()->toDateString(),
            'player_id' => $players[0]->id,
            'status' => 'playing',
        ]);
    }

    public function test_mixed_skill_fixed_pair_plays_as_one_unit_and_requeues_together(): void
    {
        $players = $this->createPlayers(['Advance', 'Beginner', 'Intermediate', 'Intermediate']);
        $ids = array_map(fn (Player $player): int => $player->id, $players);
        $date = today()->toDateString();

        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.pairs.store'), [
            'player_a_id' => $ids[0],
            'player_b_id' => $ids[1],
        ])->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();

        $game = Game::query()->firstOrFail();
        $this->assertDatabaseCount('shuttle_records', 0);
        $this->assertDatabaseHas('game_players', ['game_id' => $game->id, 'player_id' => $ids[0]]);
        $this->assertDatabaseHas('game_players', ['game_id' => $game->id, 'player_id' => $ids[1]]);

        $this->postAsAdmin(route('admin.courts.advance', 1))
            ->assertSessionHas('notice');
        $this->assertDatabaseHas('games', ['id' => $game->id, 'status' => 'finished']);

        $this->postAsAdmin(route('admin.queue.requeue'), ['player_id' => $ids[0]])->assertRedirect();
        $this->assertDatabaseHas('queue_entries', [
            'queue_date' => $date,
            'player_id' => $ids[0],
            'status' => 'waiting',
        ]);
        $this->assertDatabaseHas('queue_entries', [
            'queue_date' => $date,
            'player_id' => $ids[1],
            'status' => 'waiting',
        ]);
    }

    public function test_two_advance_and_two_intermediate_players_are_selected_before_beginner_players(): void
    {
        $players = $this->createPlayers([
            'Advance', 'Intermediate', 'Advance', 'Intermediate',
            'Beginner', 'Beginner', 'Beginner', 'Beginner',
        ]);
        $this->addPlayers($players)->assertRedirect();

        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();

        $game = Game::query()->firstOrFail();
        $selectedIds = $game->players()
            ->orderBy('players.id')
            ->pluck('players.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $expectedIds = array_map(fn (Player $player): int => $player->id, array_slice($players, 0, 4));
        sort($expectedIds);

        $this->assertSame($expectedIds, $selectedIds);
        $this->assertDatabaseCount('shuttle_records', 0);
    }

    public function test_upcoming_matchups_group_four_same_skill_players_and_prioritize_earlier_queue_order(): void
    {
        $players = $this->createPlayers([
            'Intermediate', 'Intermediate', 'Intermediate', 'Intermediate',
            'Advance', 'Advance', 'Advance', 'Advance',
        ]);
        $this->addPlayers($players)->assertRedirect();

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('Upcoming matchups')
            ->assertSee('2 matchups');

        $matchups = DB::table('daily_matchups')
            ->where('matchup_date', today()->toDateString())
            ->orderBy('matchup_number')
            ->get();

        $this->assertCount(2, $matchups);
        $firstGroup = json_decode($matchups[0]->player_ids, true);
        $secondGroup = json_decode($matchups[1]->player_ids, true);
        $this->assertSame(
            array_map(fn (Player $player): int => $player->id, array_slice($players, 0, 4)),
            $firstGroup,
        );
        $this->assertEquals(
            array_map(fn (Player $player): int => $player->id, array_slice($players, 4)),
            $secondGroup,
        );
        $this->assertNull($matchups[0]->court_number);
        $this->assertNull($matchups[1]->court_number);
    }

    public function test_late_arrivals_refresh_upcoming_matchups_and_keep_older_waiters_first(): void
    {
        $players = $this->createPlayers([
            'Advance', 'Advance', 'Advance', 'Advance',
            'Intermediate', 'Intermediate',
            'Intermediate', 'Intermediate',
        ]);
        $this->addPlayers(array_slice($players, 0, 6))->assertRedirect();

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('1 matchup');

        $this->addPlayers(array_slice($players, 6))->assertRedirect();

        $matchups = DB::table('daily_matchups')
            ->where('matchup_date', today()->toDateString())
            ->orderBy('matchup_number')
            ->get();
        $this->assertCount(2, $matchups);

        $this->assertSame(
            array_map(fn (Player $player): int => $player->id, array_slice($players, 0, 4)),
            json_decode($matchups[0]->player_ids, true),
        );
        $this->assertEquals(
            array_map(fn (Player $player): int => $player->id, array_slice($players, 4)),
            json_decode($matchups[1]->player_ids, true),
        );

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('2 matchups')
            ->assertSee('Player 8');
    }

    public function test_locked_matchup_stays_unchanged_when_late_players_arrive_and_can_be_unlocked(): void
    {
        $players = $this->createPlayers(array_fill(0, 8, 'Beginner'));
        $this->addPlayers($players)->assertRedirect();
        $lockedPlayerIds = array_map(fn (Player $player): int => $player->id, array_slice($players, 0, 4));

        $this->postAsAdmin(route('admin.queue.matchup.lock', 1), ['locked' => true])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->withSession(['admin_authenticated' => true])
            ->put(route('admin.queue.matchup.update', 1), [
                'players' => $lockedPlayerIds,
                'court_number' => '',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('matchup');

        $latePlayers = [];

        foreach (range(1, 4) as $index) {
            $latePlayers[] = Player::create([
                'name' => 'Late Player '.$index,
                'category' => 'Advance',
            ]);
        }
        $this->addPlayers($latePlayers)->assertRedirect();

        $matchups = DB::table('daily_matchups')
            ->where('matchup_date', today()->toDateString())
            ->orderBy('matchup_number')
            ->get();
        $this->assertSame(1, (int) $matchups[0]->locked);
        $this->assertSame($lockedPlayerIds, json_decode($matchups[0]->player_ids, true));
        $this->assertSame(
            array_map(fn (Player $player): int => $player->id, array_slice($players, 4)),
            json_decode($matchups[1]->player_ids, true),
        );
        $this->assertSame(
            array_map(fn (Player $player): int => $player->id, $latePlayers),
            json_decode($matchups[2]->player_ids, true),
        );

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('Unlock matchup')
            ->assertSee('Locked');

        $this->postAsAdmin(route('admin.queue.matchup.lock', 1), ['locked' => false])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('daily_matchups', [
            'matchup_date' => today()->toDateString(),
            'locked' => true,
        ]);
    }

    public function test_refresh_matchups_rebuilds_only_unlocked_groups_from_the_waiting_queue(): void
    {
        $players = $this->createPlayers(array_fill(0, 12, 'Beginner'));
        $this->addPlayers($players)->assertRedirect();
        $assignments = [
            $players[0]->id => 1,
            $players[1]->id => 2,
            $players[2]->id => 2,
            $players[3]->id => 2,
            $players[4]->id => 1,
            $players[5]->id => 1,
            $players[6]->id => 1,
            $players[7]->id => 2,
            $players[8]->id => 3,
            $players[9]->id => 3,
            $players[10]->id => 3,
            $players[11]->id => 3,
        ];
        $this->postAsAdmin(route('admin.queue.matchups.custom'), ['assignments' => $assignments])
            ->assertRedirect();
        $this->postAsAdmin(route('admin.queue.matchup.lock', 1), ['locked' => true])
            ->assertRedirect();

        $this->postAsAdmin(route('admin.queue.matchups.refresh'))
            ->assertRedirect()
            ->assertSessionHas('success', 'Unlocked matchups refreshed. Locked matchups were kept unchanged.');

        $matchups = DB::table('daily_matchups')
            ->where('matchup_date', today()->toDateString())
            ->orderBy('matchup_number')
            ->get();
        $this->assertCount(3, $matchups);
        $this->assertSame(1, (int) $matchups[0]->locked);
        $this->assertSame(
            [$players[0]->id, $players[4]->id, $players[5]->id, $players[6]->id],
            json_decode($matchups[0]->player_ids, true),
        );
        $this->assertSame(
            [$players[1]->id, $players[2]->id, $players[3]->id, $players[7]->id],
            json_decode($matchups[1]->player_ids, true),
        );
        $this->assertSame(
            array_map(fn (Player $player): int => $player->id, array_slice($players, 8, 4)),
            json_decode($matchups[2]->player_ids, true),
        );
        $this->assertDatabaseMissing('daily_matchup_settings', [
            'matchup_date' => today()->toDateString(),
            'custom_mode' => true,
        ]);
    }

    public function test_refresh_matchups_is_disabled_without_a_complete_eligible_group_and_rejects_direct_submission(): void
    {
        $players = $this->createPlayers(array_fill(0, 3, 'Beginner'));
        $this->addPlayers($players)->assertRedirect();
        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('Refresh unlocked matchups')
            ->assertSee('disabled', false);

        $this->postAsAdmin(route('admin.queue.matchups.refresh'))
            ->assertRedirect()
            ->assertSessionHasErrors('matchup');

        $this->assertDatabaseCount('daily_matchups', 0);
    }

    public function test_equal_skill_distances_are_broken_by_queue_order(): void
    {
        $players = $this->createPlayers(['Intermediate', 'Advance', 'Beginner', 'Advance', 'Beginner']);
        $this->addPlayers($players)->assertRedirect();

        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();

        $game = Game::query()->firstOrFail();
        $selectedIds = $game->players()
            ->orderBy('players.id')
            ->pluck('players.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $expectedIds = array_map(fn (Player $player): int => $player->id, array_slice($players, 0, 4));
        sort($expectedIds);

        $this->assertSame($expectedIds, $selectedIds);
    }

    public function test_pair_member_waiting_alone_is_not_used_to_fill_a_court(): void
    {
        $players = $this->createPlayers(['Advance', 'Beginner', 'Intermediate', 'Intermediate', 'Intermediate']);
        $ids = array_map(fn (Player $player): int => $player->id, $players);

        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.pairs.store'), [
            'player_a_id' => $ids[0],
            'player_b_id' => $ids[1],
        ])->assertRedirect();

        QueueEntry::query()->where('player_id', $ids[1])->update(['status' => 'resting']);

        $this->postAsAdmin(route('admin.courts.advance', 1))
            ->assertSessionHas('notice');

        $this->assertDatabaseCount('games', 0);
        $this->assertDatabaseHas('queue_entries', ['player_id' => $ids[0], 'status' => 'waiting']);
        $this->assertDatabaseHas('queue_entries', ['player_id' => $ids[1], 'status' => 'resting']);
    }

    public function test_odd_waiting_player_remains_waiting_after_all_available_courts_fill(): void
    {
        $players = $this->createPlayers(['Beginner', 'Beginner', 'Beginner', 'Beginner', 'Advance']);
        $this->addPlayers($players)->assertRedirect();

        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 2))
            ->assertSessionHas('notice');

        $this->assertDatabaseCount('games', 1);
        $this->assertDatabaseHas('queue_entries', [
            'player_id' => $players[4]->id,
            'status' => 'waiting',
        ]);
        $this->assertDatabaseCount('shuttle_records', 0);
    }

    public function test_call_next_confirmation_lists_players_selected_for_the_court(): void
    {
        $players = $this->createPlayers([
            'Advance', 'Advance', 'Advance', 'Advance',
            'Beginner', 'Beginner', 'Beginner', 'Beginner',
        ]);
        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('These players will play on this court:')
            ->assertSee('id="app-modal-players"', false)
            ->assertSee('data-confirm-players="[&quot;Player 5&quot;,&quot;Player 6&quot;,&quot;Player 7&quot;,&quot;Player 8&quot;]"', false);

        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();

        $this->assertDatabaseHas('games', [
            'court_number' => 1,
            'status' => 'finished',
        ]);
        $this->assertDatabaseCount('games', 2);
        $this->assertDatabaseHas('games', [
            'court_number' => 1,
            'status' => 'playing',
        ]);
        $this->assertDatabaseCount('shuttle_records', 0);
    }

    public function test_vacant_court_button_confirmation_shows_the_matchup_players_in_a_list(): void
    {
        $players = $this->createPlayers(['Advance', 'Intermediate', 'Beginner', 'Advance']);
        $this->addPlayers($players)->assertRedirect();

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('Fill Court 1 from the queue?')
            ->assertSee('These players will play on this court:')
            ->assertSee('data-confirm-players="[&quot;Player 1&quot;,&quot;Player 2&quot;,&quot;Player 3&quot;,&quot;Player 4&quot;]"', false)
            ->assertSee('id="app-modal-players"', false)
            ->assertSee('type="button" data-court-fill-trigger', false);
    }

    public function test_today_courts_page_has_an_add_player_modal_without_leaving_the_page(): void
    {
        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('data-open-dialog="quick-add-player-modal"', false)
            ->assertSee('id="quick-add-player-modal"', false)
            ->assertSee('action="'.route('admin.queue.player.store').'"', false)
            ->assertSee('Add player to today’s queue')
            ->assertSee('Add to today’s queue');
    }

    public function test_success_notifications_open_a_modal_instead_of_a_page_banner(): void
    {
        $this->withSession([
            'admin_authenticated' => true,
            'success' => 'Queue order updated.',
        ])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('data-flash-title="Success"', false)
            ->assertSee('data-flash-message="Queue order updated."', false)
            ->assertSee('restoreNotificationScroll')
            ->assertDontSee('class="alert success"', false);
    }

    public function test_validation_errors_open_a_modal_after_redirecting_back_to_the_form(): void
    {
        $this->withSession(['admin_authenticated' => true])
            ->from(route('admin.queue'))
            ->followingRedirects()
            ->post(route('admin.queue.store'), [])
            ->assertOk()
            ->assertSee('data-flash-title="Please check the following"', false)
            ->assertSee('data-flash-message="The players field is required."', false)
            ->assertDontSee('class="alert error"', false);
    }

    public function test_admin_can_edit_next_matchup_players_and_change_its_assigned_court(): void
    {
        $players = $this->createPlayers([
            'Advance', 'Advance', 'Advance', 'Advance',
            'Beginner', 'Beginner', 'Beginner', 'Beginner',
        ]);
        $this->addPlayers($players)->assertRedirect();
        $selectedPlayers = array_slice($players, 4);
        $selectedIds = array_map(fn (Player $player): int => $player->id, $selectedPlayers);

        $this->withSession(['admin_authenticated' => true])
            ->put(route('admin.queue.matchup.update', 1), [
                'players' => $selectedIds,
                'court_number' => 2,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('Upcoming matchups')
            ->assertSee('Edit players or court')
            ->assertSee('Player 5')
            ->assertSee('Any open court')
            ->assertSee('id="app-modal"', false);

        $this->postAsAdmin(route('admin.courts.advance', 1))
            ->assertRedirect();
        $gameOnCourtOne = Game::query()->where('court_number', 1)->firstOrFail();
        $expectedCourtOneIds = array_map(fn (Player $player): int => $player->id, array_slice($players, 0, 4));
        $actualCourtOneIds = $gameOnCourtOne->players()
            ->orderBy('players.id')
            ->pluck('players.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        sort($expectedCourtOneIds);
        $this->assertSame($expectedCourtOneIds, $actualCourtOneIds);

        $this->postAsAdmin(route('admin.courts.advance', 2))->assertRedirect();

        $game = Game::query()->where('court_number', 2)->firstOrFail();
        $actualIds = $game->players()
            ->orderBy('players.id')
            ->pluck('players.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        sort($selectedIds);

        $this->assertSame($selectedIds, $actualIds);
        $this->assertSame(2, (int) $game->court_number);
    }

    public function test_admin_can_edit_a_later_upcoming_matchup_independently(): void
    {
        $players = $this->createPlayers(array_fill(0, 12, 'Beginner'));
        $this->addPlayers($players)->assertRedirect();
        $response = $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk();

        $this->assertSame(3, substr_count($response->getContent(), '<summary>Edit players or court</summary>'));

        $selectedIds = array_map(
            fn (Player $player): int => $player->id,
            [$players[4], $players[5], $players[8], $players[9]],
        );

        $this->withSession(['admin_authenticated' => true])
            ->put(route('admin.queue.matchup.update', 2), [
                'players' => $selectedIds,
                'court_number' => 3,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Matchup 2 updated. Court 3 is preferred.');

        $matchups = DB::table('daily_matchups')
            ->where('matchup_date', today()->toDateString())
            ->orderBy('matchup_number')
            ->get();
        $actualSelectedIds = json_decode($matchups[1]->player_ids, true);
        sort($selectedIds);
        sort($actualSelectedIds);

        $this->assertCount(3, $matchups);
        $this->assertSame(1, (int) $matchups[0]->matchup_number);
        $this->assertSame(2, (int) $matchups[1]->matchup_number);
        $this->assertSame($selectedIds, $actualSelectedIds);
        $this->assertSame(3, (int) $matchups[1]->court_number);
        $this->assertSame(3, (int) $matchups[2]->matchup_number);
    }

    public function test_admin_can_manually_arrange_waiting_players_and_keep_late_arrivals_unassigned(): void
    {
        $players = $this->createPlayers([
            'Advance', 'Advance', 'Advance', 'Advance',
            'Beginner', 'Beginner', 'Beginner', 'Beginner', 'Intermediate',
        ]);
        $this->addPlayers($players)->assertRedirect();
        $assignments = [
            $players[0]->id => 1,
            $players[1]->id => 2,
            $players[2]->id => 2,
            $players[3]->id => 2,
            $players[4]->id => 1,
            $players[5]->id => 1,
            $players[6]->id => 1,
            $players[7]->id => 2,
            $players[8]->id => null,
        ];

        $this->postAsAdmin(route('admin.queue.matchups.custom'), ['assignments' => $assignments])
            ->assertRedirect()
            ->assertSessionHas('success');

        $matchups = DB::table('daily_matchups')
            ->where('matchup_date', today()->toDateString())
            ->orderBy('matchup_number')
            ->get();
        $this->assertCount(2, $matchups);
        $this->assertSame(
            [$players[0]->id, $players[4]->id, $players[5]->id, $players[6]->id],
            json_decode($matchups[0]->player_ids, true),
        );
        $this->assertSame(
            [$players[1]->id, $players[2]->id, $players[3]->id, $players[7]->id],
            json_decode($matchups[1]->player_ids, true),
        );
        $this->assertDatabaseHas('daily_matchup_settings', [
            'matchup_date' => today()->toDateString(),
            'custom_mode' => true,
        ]);
        $scheduledPlayerIds = $matchups
            ->flatMap(fn (object $matchup): array => json_decode($matchup->player_ids, true))
            ->all();
        $this->assertNotContains($players[8]->id, $scheduledPlayerIds);
        $this->assertDatabaseHas('queue_entries', [
            'queue_date' => today()->toDateString(),
            'player_id' => $players[8]->id,
            'status' => 'waiting',
        ]);

        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();
        $game = Game::query()->firstOrFail();
        $playedPlayerIds = $game->players()
            ->orderBy('players.id')
            ->pluck('players.id')
            ->map(fn ($playerId): int => (int) $playerId)
            ->all();
        $expectedPlayedPlayerIds = [$players[0]->id, $players[4]->id, $players[5]->id, $players[6]->id];
        sort($expectedPlayedPlayerIds);
        $this->assertSame($expectedPlayedPlayerIds, $playedPlayerIds);
        $this->assertDatabaseCount('daily_matchups', 1);

        $latePlayer = Player::create(['name' => 'Late arrival', 'category' => 'Intermediate']);
        $this->addPlayers([$latePlayer])->assertRedirect();

        $scheduledPlayerIds = DB::table('daily_matchups')
            ->where('matchup_date', today()->toDateString())
            ->get()
            ->flatMap(fn (object $matchup): array => json_decode($matchup->player_ids, true))
            ->all();
        $this->assertNotContains($latePlayer->id, $scheduledPlayerIds);
        $this->assertDatabaseHas('queue_entries', [
            'queue_date' => today()->toDateString(),
            'player_id' => $latePlayer->id,
            'status' => 'waiting',
        ]);

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('Arrange all waiting players')
            ->assertSee('Late arrival');
    }

    public function test_custom_matchups_cannot_split_a_fixed_pair(): void
    {
        $players = $this->createPlayers(array_fill(0, 8, 'Beginner'));
        $playerIds = array_map(fn (Player $player): int => $player->id, $players);
        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.pairs.store'), [
            'player_a_id' => $playerIds[0],
            'player_b_id' => $playerIds[1],
        ])->assertRedirect();

        $this->postAsAdmin(route('admin.queue.matchups.custom'), [
            'assignments' => [
                $playerIds[0] => 1,
                $playerIds[1] => 2,
                $playerIds[2] => 1,
                $playerIds[3] => 1,
                $playerIds[4] => 1,
                $playerIds[5] => 2,
                $playerIds[6] => 2,
                $playerIds[7] => 2,
            ],
        ])
            ->assertRedirect()
            ->assertSessionHasErrors('assignments');

        $this->assertDatabaseMissing('daily_matchup_settings', [
            'matchup_date' => today()->toDateString(),
            'custom_mode' => true,
        ]);
        $this->assertDatabaseCount('daily_matchups', 2);
    }

    public function test_custom_matchups_reject_groups_that_do_not_contain_exactly_four_players(): void
    {
        $players = $this->createPlayers(array_fill(0, 8, 'Beginner'));
        $this->addPlayers($players)->assertRedirect();
        $assignments = [];

        foreach ($players as $index => $player) {
            $assignments[$player->id] = $index < 3 ? 1 : 2;
        }

        $this->postAsAdmin(route('admin.queue.matchups.custom'), ['assignments' => $assignments])
            ->assertRedirect()
            ->assertSessionHasErrors('assignments');

        $this->assertDatabaseMissing('daily_matchup_settings', [
            'matchup_date' => today()->toDateString(),
            'custom_mode' => true,
        ]);
        $this->assertDatabaseCount('daily_matchups', 2);
    }

    public function test_admin_can_return_custom_matchups_to_automatic_skill_matching(): void
    {
        $players = $this->createPlayers([
            'Advance', 'Advance', 'Advance', 'Advance',
            'Beginner', 'Beginner', 'Beginner', 'Beginner',
        ]);
        $this->addPlayers($players)->assertRedirect();
        $assignments = [];

        foreach ($players as $index => $player) {
            $assignments[$player->id] = $index < 4 ? 2 : 1;
        }

        $this->postAsAdmin(route('admin.queue.matchups.custom'), ['assignments' => $assignments])
            ->assertRedirect();
        $this->postAsAdmin(route('admin.queue.matchups.automatic'))
            ->assertRedirect()
            ->assertSessionHas('success');

        $matchups = DB::table('daily_matchups')
            ->where('matchup_date', today()->toDateString())
            ->orderBy('matchup_number')
            ->get();
        $this->assertDatabaseMissing('daily_matchup_settings', [
            'matchup_date' => today()->toDateString(),
            'custom_mode' => true,
        ]);
        $this->assertSame(
            array_map(fn (Player $player): int => $player->id, array_slice($players, 0, 4)),
            json_decode($matchups[0]->player_ids, true),
        );
        $this->assertSame(
            array_map(fn (Player $player): int => $player->id, array_slice($players, 4)),
            json_decode($matchups[1]->player_ids, true),
        );
    }

    public function test_admin_can_leave_court_unselected_without_persisting_a_court_assignment(): void
    {
        $players = $this->createPlayers([
            'Intermediate', 'Intermediate', 'Intermediate', 'Intermediate',
            'Advance', 'Advance', 'Advance', 'Advance',
        ]);
        $this->addPlayers($players)->assertRedirect();
        $selectedIds = array_map(fn (Player $player): int => $player->id, array_slice($players, 0, 4));

        $this->withSession(['admin_authenticated' => true])
            ->put(route('admin.queue.matchup.update', 1), [
                'players' => $selectedIds,
                'court_number' => '',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Matchup 1 updated. It can fill any open court.');

        $this->assertDatabaseHas('daily_matchups', [
            'matchup_date' => today()->toDateString(),
            'matchup_number' => 1,
            'court_number' => null,
        ]);
    }

    public function test_open_court_uses_the_next_matchup_that_is_not_reserved_for_a_busy_court(): void
    {
        $players = $this->createPlayers(array_fill(0, 12, 'Beginner'));
        $this->addPlayers($players)->assertRedirect();
        DB::table('daily_matchups')
            ->where('matchup_date', today()->toDateString())
            ->whereIn('matchup_number', [1, 2])
            ->update(['court_number' => 1]);
        $expectedPlayerIds = array_map(fn (Player $player): int => $player->id, array_slice($players, 8));

        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();
        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('Next up: Player 9, Player 10, Player 11, Player 12');
        $this->postAsAdmin(route('admin.courts.advance', 2))->assertRedirect();

        $gameOnCourtTwo = Game::query()->where('court_number', 2)->firstOrFail();
        $actualPlayerIds = $gameOnCourtTwo->players()
            ->orderBy('players.id')
            ->pluck('players.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        sort($expectedPlayerIds);

        $this->assertSame($expectedPlayerIds, $actualPlayerIds);
        $this->assertDatabaseHas('daily_matchups', [
            'matchup_date' => today()->toDateString(),
            'matchup_number' => 1,
            'court_number' => 1,
        ]);
    }

    public function test_admin_cannot_save_a_next_matchup_that_splits_a_fixed_pair(): void
    {
        $players = $this->createPlayers(['Advance', 'Beginner', 'Intermediate', 'Intermediate', 'Beginner']);
        $ids = array_map(fn (Player $player): int => $player->id, $players);
        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.pairs.store'), [
            'player_a_id' => $ids[0],
            'player_b_id' => $ids[1],
        ])->assertRedirect();

        $this->withSession(['admin_authenticated' => true])
            ->put(route('admin.queue.matchup.update', 1), [
                'players' => [$ids[0], $ids[2], $ids[3], $ids[4]],
                'court_number' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('players');

        $this->assertDatabaseCount('daily_matchups', 1);
        $this->assertDatabaseHas('daily_matchups', [
            'matchup_date' => today()->toDateString(),
            'matchup_number' => 1,
            'court_number' => null,
        ]);
    }

    public function test_removing_a_waiting_fixed_pair_moves_both_players_to_resting_and_keeps_the_pair(): void
    {
        $players = $this->createPlayers(['Advance', 'Beginner', 'Intermediate', 'Intermediate']);
        $ids = array_map(fn (Player $player): int => $player->id, $players);
        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.pairs.store'), [
            'player_a_id' => $ids[0],
            'player_b_id' => $ids[1],
        ])->assertRedirect();

        $this->withSession(['admin_authenticated' => true])
            ->delete(route('admin.queue.destroy', $players[0]))
            ->assertRedirect()
            ->assertSessionHas('success', 'Player moved to resting.');

        foreach (array_slice($players, 0, 2) as $player) {
            $this->assertDatabaseHas('queue_entries', [
                'queue_date' => today()->toDateString(),
                'player_id' => $player->id,
                'status' => 'resting',
            ]);
        }

        $this->assertDatabaseCount('fixed_pairs', 1);
        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('Resting (2)')
            ->assertSee('Player 1')
            ->assertSee('Player 2');

        $this->postAsAdmin(route('admin.queue.requeue'), ['player_id' => $ids[0]])->assertRedirect();

        foreach (array_slice($players, 0, 2) as $player) {
            $this->assertDatabaseHas('queue_entries', [
                'queue_date' => today()->toDateString(),
                'player_id' => $player->id,
                'status' => 'waiting',
            ]);
        }
    }

    public function test_admin_can_move_a_waiting_player_to_resting_from_the_queue_page(): void
    {
        $players = $this->createPlayers(array_fill(0, 8, 'Beginner'));
        $this->addPlayers($players)->assertRedirect();
        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('Move to resting')
            ->assertSee('data-confirm-title="Move player to resting?"', false);

        $this->withSession(['admin_authenticated' => true])
            ->delete(route('admin.queue.destroy', $players[0]))
            ->assertRedirect()
            ->assertSessionHas('success', 'Player moved to resting.');

        $this->assertDatabaseHas('queue_entries', [
            'queue_date' => today()->toDateString(),
            'player_id' => $players[0]->id,
            'status' => 'resting',
        ]);
        $this->assertDatabaseHas('queue_entries', [
            'queue_date' => today()->toDateString(),
            'player_id' => $players[1]->id,
            'status' => 'waiting',
        ]);
        $this->assertDatabaseMissing('daily_matchups', [
            'matchup_date' => today()->toDateString(),
            'player_ids' => json_encode(array_map(fn (Player $player): int => $player->id, array_slice($players, 0, 4))),
        ]);
    }

    public function test_admin_can_remove_a_resting_player_without_deleting_player_or_shuttle_history(): void
    {
        $players = $this->createPlayers(array_fill(0, 4, 'Beginner'));
        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();
        $game = Game::query()->firstOrFail();
        $this->postAsAdmin(route('admin.courts.shuttle', 1))->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('Remove')
            ->assertSee('data-confirm-title="Remove player from today’s queue?"', false);

        $this->withSession(['admin_authenticated' => true])
            ->delete(route('admin.queue.resting.destroy', $players[0]))
            ->assertRedirect()
            ->assertSessionHas('success', 'Player removed from today’s queue.');

        $this->assertModelExists($players[0]);
        $this->assertDatabaseMissing('queue_entries', [
            'queue_date' => today()->toDateString(),
            'player_id' => $players[0]->id,
        ]);
        $this->assertDatabaseHas('games', ['id' => $game->id, 'status' => 'finished']);
        $this->assertDatabaseCount('shuttle_records', 4);
    }

    public function test_removing_a_resting_fixed_pair_removes_both_queue_entries_and_the_daily_pair(): void
    {
        $players = $this->createPlayers(array_fill(0, 4, 'Beginner'));
        $ids = array_map(fn (Player $player): int => $player->id, $players);
        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.pairs.store'), [
            'player_a_id' => $ids[0],
            'player_b_id' => $ids[1],
        ])->assertRedirect();
        $this->deleteAsAdmin(route('admin.queue.destroy', $players[0]))->assertRedirect();

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('data-confirm-label="Remove pair"', false)
            ->assertSee('Player 1 and Player 2 are a fixed pair', false);

        $this->withSession(['admin_authenticated' => true])
            ->delete(route('admin.queue.resting.destroy', $players[0]))
            ->assertRedirect()
            ->assertSessionHas('success', 'Both fixed-pair players removed from today’s queue.');

        foreach (array_slice($players, 0, 2) as $player) {
            $this->assertModelExists($player);
            $this->assertDatabaseMissing('queue_entries', [
                'queue_date' => today()->toDateString(),
                'player_id' => $player->id,
            ]);
        }

        $this->assertDatabaseCount('fixed_pairs', 0);
        $this->assertDatabaseHas('queue_entries', [
            'queue_date' => today()->toDateString(),
            'player_id' => $players[2]->id,
            'status' => 'waiting',
        ]);
    }

    public function test_only_resting_players_can_be_removed_from_today_queue(): void
    {
        $players = $this->createPlayers(array_fill(0, 4, 'Beginner'));
        $this->addPlayers($players)->assertRedirect();

        $this->withSession(['admin_authenticated' => true])
            ->delete(route('admin.queue.resting.destroy', $players[0]))
            ->assertRedirect()
            ->assertSessionHasErrors([
                'player' => 'Only resting players can be removed from today’s queue.',
            ]);

        $this->assertDatabaseHas('queue_entries', [
            'queue_date' => today()->toDateString(),
            'player_id' => $players[0]->id,
            'status' => 'waiting',
        ]);
    }

    public function test_queue_add_player_form_renders_a_searchable_player_list(): void
    {
        $players = $this->createPlayers(['Beginner', 'Intermediate', 'Advance', 'Beginner', 'Intermediate']);
        $this->addPlayers(array_slice($players, 0, 4))->assertRedirect();

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('id="queue-player-search"', false)
            ->assertSee('data-player-name="player 5"', false)
            ->assertSee('id="matchup-player-search-1"', false)
            ->assertDontSee('window.alert', false);
    }

    public function test_adding_a_court_shuttle_charges_each_current_player_and_keeps_game_playing(): void
    {
        $players = $this->createPlayers(['Beginner', 'Intermediate', 'Advance', 'Intermediate']);
        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();
        $game = Game::query()->firstOrFail();
        $this->assertDatabaseCount('shuttle_records', 0);
        $this->assertDatabaseCount('game_players', 4);
        $this->postAsAdmin(route('admin.courts.shuttle', 1))
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->postAsAdmin(route('admin.courts.shuttle', 1))
            ->assertRedirect()
            ->assertSessionHas('popup_notification');

        $this->assertDatabaseCount('shuttle_records', 8);
        $this->assertDatabaseHas('games', ['id' => $game->id, 'status' => 'playing']);

        foreach ($players as $player) {
            $this->assertDatabaseHas('shuttle_records', [
                'game_id' => $game->id,
                'player_id' => $player->id,
                'usage_number' => 1,
                'paid' => false,
            ]);
            $this->assertDatabaseHas('shuttle_records', [
                'game_id' => $game->id,
                'player_id' => $player->id,
                'usage_number' => 2,
                'paid' => false,
            ]);
            $this->assertDatabaseHas('queue_entries', [
                'queue_date' => today()->toDateString(),
                'player_id' => $player->id,
                'status' => 'playing',
            ]);
        }

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.queue'))
            ->assertOk()
            ->assertSee('2 shuttles charged · 2 charges per player')
            ->assertSee('Add shuttle');

        $this->get(route('shuttle-log.index', ['date' => today()->toDateString()]))
            ->assertOk()
            ->assertSee('Game #1')
            ->assertSee('2 shuttles used in this game');
    }

    public function test_add_shuttle_button_does_not_record_a_shuttle_when_court_is_vacant(): void
    {
        $this->postAsAdmin(route('admin.courts.shuttle', 3))
            ->assertRedirect()
            ->assertSessionHas('notice');

        $this->assertDatabaseCount('shuttle_records', 0);
    }

    /**
     * @param  list<string>  $categories
     * @return list<Player>
     */
    private function createPlayers(array $categories): array
    {
        $players = [];

        foreach ($categories as $index => $category) {
            $players[] = Player::create([
                'name' => 'Player '.($index + 1),
                'category' => $category,
            ]);
        }

        return $players;
    }

    /**
     * @param  list<Player>  $players
     */
    private function addPlayers(array $players): TestResponse
    {
        return $this->postAsAdmin(route('admin.queue.store'), [
            'players' => array_map(fn (Player $player): int => $player->id, $players),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function postAsAdmin(string $uri, array $data = []): TestResponse
    {
        return $this->withSession(['admin_authenticated' => true])->post($uri, $data);
    }

    private function deleteAsAdmin(string $uri): TestResponse
    {
        return $this->withSession(['admin_authenticated' => true])->delete($uri);
    }
}
