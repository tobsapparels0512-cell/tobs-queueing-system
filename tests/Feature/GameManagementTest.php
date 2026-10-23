<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Player;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class GameManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_editing_a_live_game_returns_removed_players_to_the_front_and_keeps_paid_records(): void
    {
        $players = $this->createPlayers(6);
        $this->addPlayers(array_slice($players, 0, 4))->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();
        $game = Game::query()->firstOrFail();
        $this->postAsAdmin(route('admin.courts.shuttle', 1))->assertRedirect();
        $game->shuttleRecords()->where('player_id', $players[1]->id)->update(['paid' => true]);
        $this->addPlayers(array_slice($players, 4))->assertRedirect();

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.games.edit', $game))
            ->assertOk()
            ->assertSee('Edit game #1');

        $this->putAsAdmin(route('admin.games.update', $game), [
            'players' => [$players[1]->id, $players[2]->id, $players[3]->id, $players[4]->id],
        ])->assertRedirect(route('admin.games.edit', $game));

        $this->assertDatabaseCount('shuttle_records', 4);
        $this->assertDatabaseHas('shuttle_records', [
            'game_id' => $game->id,
            'player_id' => $players[1]->id,
            'paid' => true,
        ]);
        $this->assertDatabaseHas('shuttle_records', [
            'game_id' => $game->id,
            'player_id' => $players[4]->id,
            'paid' => false,
        ]);
        $this->assertDatabaseHas('queue_entries', [
            'queue_date' => today()->toDateString(),
            'player_id' => $players[0]->id,
            'status' => 'waiting',
            'position' => 0,
        ]);
        $this->assertDatabaseHas('queue_entries', [
            'queue_date' => today()->toDateString(),
            'player_id' => $players[4]->id,
            'status' => 'playing',
        ]);
    }

    public function test_game_edit_rejects_duplicate_players_without_changing_records(): void
    {
        $players = $this->createPlayers(4);
        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();
        $game = Game::query()->firstOrFail();

        $this->putAsAdmin(route('admin.games.update', $game), [
            'players' => [$players[0]->id, $players[1]->id, $players[1]->id, $players[3]->id],
        ])->assertSessionHasErrors();

        $this->assertDatabaseCount('shuttle_records', 0);
        $this->assertDatabaseHas('game_players', ['game_id' => $game->id, 'player_id' => $players[2]->id]);
    }

    public function test_game_edit_rejects_a_player_who_is_on_another_court(): void
    {
        $players = $this->createPlayers(8);
        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 2))->assertRedirect();
        $games = Game::query()->orderBy('court_number')->get();
        $this->assertSame(2, Game::query()->where('status', 'playing')->count());
        $this->assertDatabaseHas('game_players', ['game_id' => $games[1]->id, 'player_id' => $players[4]->id]);

        $this->putAsAdmin(route('admin.games.update', $games[0]), [
            'players' => [
                $players[0]->id,
                $players[1]->id,
                $players[2]->id,
                $players[4]->id,
            ],
        ])->assertRedirect()->assertSessionHasErrors('players');

        $this->assertDatabaseCount('shuttle_records', 0);
        $this->assertDatabaseHas('game_players', [
            'game_id' => $games[0]->id,
            'player_id' => $players[3]->id,
        ]);
    }

    public function test_finished_game_edit_corrects_shuttle_records_without_changing_the_live_queue(): void
    {
        $players = $this->createPlayers(5);
        $this->addPlayers(array_slice($players, 0, 4))->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();
        $game = Game::query()->firstOrFail();
        $this->postAsAdmin(route('admin.courts.shuttle', 1))->assertRedirect();
        $game->shuttleRecords()->where('player_id', $players[1]->id)->update(['paid' => true]);

        $this->postAsAdmin(route('admin.courts.advance', 1))->assertSessionHas('notice');
        $this->putAsAdmin(route('admin.games.update', $game), [
            'players' => [$players[0]->id, $players[1]->id, $players[2]->id, $players[4]->id],
        ])->assertRedirect(route('admin.games.edit', $game));

        $this->assertDatabaseCount('shuttle_records', 4);
        $this->assertDatabaseMissing('shuttle_records', ['game_id' => $game->id, 'player_id' => $players[3]->id]);
        $this->assertDatabaseHas('shuttle_records', ['game_id' => $game->id, 'player_id' => $players[1]->id, 'paid' => true]);
        $this->assertDatabaseHas('shuttle_records', ['game_id' => $game->id, 'player_id' => $players[4]->id, 'paid' => false]);
        $this->assertDatabaseMissing('queue_entries', [
            'queue_date' => today()->toDateString(),
            'player_id' => $players[4]->id,
        ]);
    }

    public function test_editing_a_game_preserves_each_shuttle_charge_and_its_payment_status(): void
    {
        $players = $this->createPlayers(5);
        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();
        $game = Game::query()->firstOrFail();
        $this->postAsAdmin(route('admin.courts.shuttle', 1))->assertRedirect();
        $this->postAsAdmin(route('admin.courts.shuttle', 1))->assertRedirect();
        $game->shuttleRecords()
            ->where('player_id', $players[0]->id)
            ->where('usage_number', 2)
            ->update(['paid' => true]);

        $this->putAsAdmin(route('admin.games.update', $game), [
            'players' => [
                $players[0]->id,
                $players[1]->id,
                $players[2]->id,
                $players[4]->id,
            ],
        ])->assertRedirect(route('admin.games.edit', $game));

        $this->assertDatabaseCount('shuttle_records', 8);
        $this->assertDatabaseHas('shuttle_records', [
            'game_id' => $game->id,
            'player_id' => $players[0]->id,
            'usage_number' => 2,
            'paid' => true,
        ]);
        $this->assertDatabaseHas('shuttle_records', [
            'game_id' => $game->id,
            'player_id' => $players[4]->id,
            'usage_number' => 1,
            'paid' => false,
        ]);
        $this->assertDatabaseHas('shuttle_records', [
            'game_id' => $game->id,
            'player_id' => $players[4]->id,
            'usage_number' => 2,
            'paid' => false,
        ]);
    }

    public function test_deleting_a_live_game_deletes_records_and_returns_all_players_to_waiting(): void
    {
        $players = $this->createPlayers(4);
        $this->addPlayers($players)->assertRedirect();
        $this->postAsAdmin(route('admin.courts.advance', 1))->assertRedirect();
        $game = Game::query()->firstOrFail();

        $this->deleteAsAdmin(route('admin.games.destroy', $game))->assertRedirect(route('admin.queue'));

        $this->assertDatabaseCount('games', 0);
        $this->assertDatabaseCount('shuttle_records', 0);

        foreach ($players as $player) {
            $this->assertDatabaseHas('queue_entries', [
                'queue_date' => today()->toDateString(),
                'player_id' => $player->id,
                'status' => 'waiting',
            ]);
        }
    }

    /**
     * @return list<Player>
     */
    private function createPlayers(int $count): array
    {
        $players = [];

        for ($index = 1; $index <= $count; $index++) {
            $players[] = Player::create(['name' => 'Player '.$index, 'category' => 'Intermediate']);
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

    /**
     * @param  array<string, mixed>  $data
     */
    private function putAsAdmin(string $uri, array $data = []): TestResponse
    {
        return $this->withSession(['admin_authenticated' => true])->put($uri, $data);
    }

    private function deleteAsAdmin(string $uri): TestResponse
    {
        return $this->withSession(['admin_authenticated' => true])->delete($uri);
    }
}
