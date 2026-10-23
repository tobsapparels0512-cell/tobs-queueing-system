<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Player;
use App\Models\ShuttleRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlayerManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_register_and_update_a_player_category(): void
    {
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.players.store'), ['name' => 'Jordan Lee', 'category' => 'Beginner'])
            ->assertRedirect();

        $player = Player::query()->firstOrFail();
        $this->assertDatabaseHas('players', ['id' => $player->id, 'category' => 'Beginner']);

        $this->withSession(['admin_authenticated' => true])
            ->put(route('admin.players.update', $player), ['name' => 'Jordan L.', 'category' => 'Advance'])
            ->assertRedirect(route('admin.players'));

        $this->assertDatabaseHas('players', [
            'id' => $player->id,
            'name' => 'Jordan L.',
            'category' => 'Advance',
        ]);
    }

    public function test_admin_can_add_a_new_player_to_todays_queue_from_the_court_page(): void
    {
        $this->from(route('admin.queue'))
            ->withSession(['admin_authenticated' => true])
            ->post(route('admin.queue.player.store'), [
                'name' => 'Casey Morgan',
                'category' => 'Intermediate',
                'queue_modal' => '1',
            ])
            ->assertRedirect(route('admin.queue'))
            ->assertSessionHas('success', 'Player added to the roster and today’s queue.');

        $player = Player::query()->firstOrFail();
        $this->assertDatabaseHas('players', [
            'id' => $player->id,
            'name' => 'Casey Morgan',
            'category' => 'Intermediate',
        ]);
        $this->assertDatabaseHas('queue_entries', [
            'queue_date' => today()->toDateString(),
            'player_id' => $player->id,
            'status' => 'waiting',
        ]);
    }

    public function test_quick_add_modal_reopens_after_invalid_player_details(): void
    {
        $this->from(route('admin.queue'))
            ->withSession(['admin_authenticated' => true])
            ->post(route('admin.queue.player.store'), [
                'name' => 'Casey Morgan',
                'category' => 'Expert',
                'queue_modal' => '1',
            ])
            ->assertRedirect(route('admin.queue'))
            ->assertSessionHasErrors('category');

        $this->get(route('admin.queue'))
            ->assertOk()
            ->assertSee("document.getElementById('quick-add-player-modal')?.showModal();", false)
            ->assertSee('value="Casey Morgan"', false);

        $this->assertDatabaseCount('players', 0);
        $this->assertDatabaseCount('queue_entries', 0);
    }

    public function test_admin_cannot_delete_a_player_with_a_shuttle_record(): void
    {
        $player = Player::create(['name' => 'Jordan Lee', 'category' => 'Intermediate']);
        $game = Game::create([
            'game_date' => today()->toDateString(),
            'court_number' => 1,
            'shuttle_number' => 1,
            'status' => 'finished',
            'started_at' => now(),
            'finished_at' => now(),
        ]);
        ShuttleRecord::create([
            'game_id' => $game->id,
            'player_id' => $player->id,
            'player_category' => $player->category,
            'paid' => false,
        ]);

        $this->withSession(['admin_authenticated' => true])
            ->delete(route('admin.players.destroy', $player))
            ->assertSessionHasErrors('player');

        $this->assertModelExists($player);
        $this->assertDatabaseHas('shuttle_records', ['game_id' => $game->id, 'player_id' => $player->id]);
    }

    public function test_admin_cannot_register_an_unknown_category(): void
    {
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.players.store'), ['name' => 'Jordan Lee', 'category' => 'Expert'])
            ->assertSessionHasErrors('category');

        $this->assertDatabaseCount('players', 0);
    }

    public function test_players_roster_does_not_show_shuttle_charge_counts(): void
    {
        $player = Player::create(['name' => 'Jordan Lee', 'category' => 'Intermediate']);
        $game = Game::create([
            'game_date' => today()->toDateString(),
            'court_number' => 1,
            'shuttle_number' => 1,
            'status' => 'finished',
            'started_at' => now(),
            'finished_at' => now(),
        ]);
        ShuttleRecord::create([
            'game_id' => $game->id,
            'player_id' => $player->id,
            'player_category' => $player->category,
            'paid' => true,
        ]);

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.players'))
            ->assertOk()
            ->assertSee('Jordan Lee')
            ->assertDontSee('1 shuttle</span>');
    }
}
