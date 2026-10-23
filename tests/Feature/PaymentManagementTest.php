<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Player;
use App\Models\ShuttleRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_player_payment_search_calculates_owed_amount_and_marks_all_paid(): void
    {
        $players = $this->createPlayers();
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.queue.store'), ['players' => array_map(fn (Player $player): int => $player->id, $players)])
            ->assertRedirect();
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.courts.advance', 1))
            ->assertRedirect();
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.courts.shuttle', 1))
            ->assertRedirect();
        Player::create(['name' => 'Player 10', 'category' => 'Beginner']);
        $record = ShuttleRecord::query()->where('player_id', $players[0]->id)->firstOrFail();
        $date = today()->toDateString();

        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.payments.price'), ['price' => '1.25'])
            ->assertRedirect();
        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.payments', ['name' => 'Player 1', 'date' => $date]))
            ->assertOk()
            ->assertSee('Still owed: 1.25')
            ->assertSee('Mark paid')
            ->assertSee('Player 1 · Beginner')
            ->assertDontSee('Several players match')
            ->assertDontSee('id="player_id"', false);

        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.payments.mark-all'), ['player_id' => $players[0]->id, 'date' => $date])
            ->assertRedirect();
        $this->assertDatabaseHas('shuttle_records', ['id' => $record->id, 'paid' => true]);

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.payments', ['player_id' => $players[0]->id, 'date' => $date]))
            ->assertOk()
            ->assertSee('Still owed: 0.00')
            ->assertSee('Paid · undo');
    }

    public function test_individual_payment_can_be_marked_paid_and_undone_and_public_log_shows_status(): void
    {
        $players = $this->createPlayers();
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.queue.store'), ['players' => array_map(fn (Player $player): int => $player->id, $players)])
            ->assertRedirect();
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.courts.advance', 1))
            ->assertRedirect();
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.courts.shuttle', 1))
            ->assertRedirect();
        $game = Game::query()->firstOrFail();
        $record = ShuttleRecord::query()->where('player_id', $players[0]->id)->firstOrFail();

        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.payments.toggle', $record))
            ->assertRedirect();
        $this->assertDatabaseHas('shuttle_records', ['id' => $record->id, 'paid' => true]);

        $players[0]->update(['category' => 'Advance']);
        $this->get(route('shuttle-log.index', ['date' => today()->toDateString()]))
            ->assertOk()
            ->assertSee($players[0]->name)
            ->assertSee('Beginner')
            ->assertSee('Paid');
        $this->assertDatabaseHas('shuttle_records', ['id' => $record->id, 'player_category' => 'Beginner']);
        $this->assertDatabaseHas('players', ['id' => $players[0]->id, 'category' => 'Advance']);

        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.payments.toggle', $record))
            ->assertRedirect();
        $this->assertDatabaseHas('shuttle_records', ['id' => $record->id, 'paid' => false]);
    }

    public function test_added_shuttle_is_counted_as_an_individual_charge_and_shown_in_log(): void
    {
        $players = $this->createPlayers();
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.queue.store'), ['players' => array_map(fn (Player $player): int => $player->id, $players)])
            ->assertRedirect();
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.courts.advance', 1))
            ->assertRedirect();
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.courts.shuttle', 1))
            ->assertRedirect();
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.courts.shuttle', 1))
            ->assertRedirect();
        $this->withSession(['admin_authenticated' => true])
            ->post(route('admin.payments.price'), ['price' => '1.25'])
            ->assertRedirect();
        $date = today()->toDateString();

        $this->withSession(['admin_authenticated' => true])
            ->get(route('admin.payments', ['player_id' => $players[0]->id, 'date' => $date]))
            ->assertOk()
            ->assertSee('2 shuttles used')
            ->assertSee('Still owed: 2.50')
            ->assertSee('Shuttle 2');

        $this->get(route('shuttle-log.index', ['date' => $date]))
            ->assertOk()
            ->assertSee('2 shuttles used in this game')
            ->assertSee('Shuttle 1')
            ->assertSee('Shuttle 2');
        $this->assertDatabaseCount('shuttle_records', 8);
    }

    /**
     * @return list<Player>
     */
    private function createPlayers(): array
    {
        $players = [];

        for ($index = 1; $index <= 4; $index++) {
            $players[] = Player::create([
                'name' => 'Player '.$index,
                'category' => $index === 1 ? 'Beginner' : 'Intermediate',
            ]);
        }

        return $players;
    }
}
