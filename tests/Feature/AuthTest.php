<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_privacy_page_is_public(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('operations@seaserviceint.com');
    }

    public function test_guest_is_sent_to_login(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_login_page_loads(): void
    {
        $this->get('/login')->assertOk()->assertSee('Sign in');
    }

    public function test_valid_login_reaches_dashboard(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);

        $this->post('/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->get('/')->assertOk()->assertSee('Dashboard');
    }

    public function test_wrong_password_is_refused(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_sixth_failed_login_in_a_minute_is_throttled(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
        }

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertStatus(429);
    }

    public function test_logout_ends_the_session(): void
    {
        $this->actingAs(User::factory()->create())->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_there_is_no_register_page(): void
    {
        $this->get('/register')->assertNotFound();
    }

    public function test_user_create_makes_a_login(): void
    {
        $this->artisan('user:create', ['email' => 'Boss@Seaservint.com'])
            ->expectsQuestion('Password (min 12 characters)', 'a-long-enough-password')
            ->assertSuccessful();

        $this->assertTrue(User::where('email', 'boss@seaservint.com')->exists());
    }

    public function test_user_create_rejects_short_password(): void
    {
        $this->artisan('user:create', ['email' => 'boss@seaservint.com'])
            ->expectsQuestion('Password (min 12 characters)', 'short')
            ->assertFailed();

        $this->assertFalse(User::where('email', 'boss@seaservint.com')->exists());
    }

    public function test_user_create_reads_env_when_not_interactive(): void
    {
        putenv('ADMIN_EMAIL=env@seaservint.com');
        putenv('ADMIN_PASSWORD=from-the-environment');
        try {
            $this->artisan('user:create', ['--no-interaction' => true])->assertSuccessful();
        } finally {
            putenv('ADMIN_EMAIL');
            putenv('ADMIN_PASSWORD');
        }

        $this->assertTrue(User::where('email', 'env@seaservint.com')->exists());
    }
}
