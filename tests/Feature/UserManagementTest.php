<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private function add(array $overrides = [])
    {
        return $this->post('/settings/users', $overrides + [
            'name' => 'Rahim', 'email' => ' Rahim@SeaServiceInt.com ',
            'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1',
        ]);
    }

    public function test_admin_sees_users_and_adds_a_login_that_can_sign_in(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'boss@x.test', 'is_admin' => true]));
        $this->get('/settings/other')->assertOk()->assertSee('Users')->assertSee('boss@x.test');

        $this->add()->assertRedirect('/settings/other')->assertSessionHas('status', 'Login added for rahim@seaserviceint.com.');

        $user = User::where('email', 'rahim@seaserviceint.com')->sole();
        $this->assertFalse($user->is_admin);
        $this->assertTrue(Hash::check('a-long-password-1', $user->password));

        $this->post('/logout');
        $this->post('/login', ['email' => 'rahim@seaserviceint.com', 'password' => 'a-long-password-1'])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_admin_can_add_another_admin(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->add(['is_admin' => '1'])->assertRedirect('/settings/other');
        $this->assertTrue(User::where('email', 'rahim@seaserviceint.com')->sole()->is_admin);
    }

    public function test_non_admin_cannot_see_or_add_users(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get('/settings/other')->assertOk()->assertDontSee('Add user');
        $this->add()->assertForbidden();
        $this->assertSame(1, User::count());
    }

    public function test_bad_input_is_refused(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'boss@x.test', 'is_admin' => true]));
        $this->add(['email' => 'BOSS@x.test'])->assertSessionHasErrors(['email' => 'This email already has a login.']);
        $this->add(['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->add(['password_confirmation' => 'something-else-123'])->assertSessionHasErrors('password');
        $this->add(['email' => 'not-an-email'])->assertSessionHasErrors('email');
        $this->assertSame(1, User::count());
    }

    public function test_guest_is_sent_to_login(): void
    {
        $this->add()->assertRedirect('/login');
        $this->assertSame(0, User::count());
    }

    public function test_server_script_login_is_admin(): void
    {
        $this->artisan('user:create', ['email' => 'owner@x.test'])
            ->expectsQuestion('Password (min 12 characters)', 'a-long-password-1')
            ->assertSuccessful();
        $this->assertTrue(User::where('email', 'owner@x.test')->sole()->is_admin);
    }
}
