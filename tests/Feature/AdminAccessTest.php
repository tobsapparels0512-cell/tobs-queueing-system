<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_pages_redirect_unauthenticated_visitors_to_login(): void
    {
        $this->get(route('admin.queue'))
            ->assertRedirect(route('admin.login'));
    }

    public function test_admin_login_rejects_an_incorrect_password(): void
    {
        config(['shuttle.admin_password' => 'court-secret']);

        $this->post(route('admin.login.store'), ['password' => 'wrong-password'])
            ->assertSessionHasErrors('password');
        $this->get(route('admin.queue'))
            ->assertRedirect(route('admin.login'));
    }

    public function test_admin_can_log_in_with_the_configured_password(): void
    {
        config(['shuttle.admin_password' => 'court-secret']);

        $this->get(route('admin.login'))->assertOk()->assertSee('Admin login');
        $this->post(route('admin.login.store'), ['password' => 'court-secret'])
            ->assertRedirect(route('admin.queue'));
        $this->get(route('admin.queue'))->assertOk();
    }

    public function test_shuttle_log_is_public_and_read_only(): void
    {
        $this->get(route('shuttle-log.index'))
            ->assertOk()
            ->assertSee('Shuttle log');
    }
}
