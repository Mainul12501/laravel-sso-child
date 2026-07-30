<?php

namespace Tests\Feature\Sso;

use App\Models\User;
use App\Services\SsoService;
use Database\Seeders\RoleSeeder;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SsoLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    public function test_visiting_a_protected_route_while_logged_out_redirects_to_login(): void
    {
        $response = $this->get('/dashboard');

        $response->assertRedirect('/login');
    }

    public function test_login_redirects_to_parent_authorize_endpoint_with_expected_params(): void
    {
        config(['services.sso.url' => 'https://parent.example.com']);
        config(['services.sso.client_id' => 'child_test']);
        config(['services.sso.redirect_uri' => 'https://child.example.com/sso/callback']);

        $response = $this->get('/login');

        $response->assertStatus(302);
        $location = $response->headers->get('Location');

        $this->assertStringStartsWith('https://parent.example.com/sso/authorize?', $location);
        $this->assertStringContainsString('client_id=child_test', $location);
        $this->assertStringContainsString('redirect_uri=https%3A%2F%2Fchild.example.com%2Fsso%2Fcallback', $location);
        $this->assertStringContainsString('state=', $location);

        $this->assertNotEmpty(session('sso_state'));
    }

    public function test_callback_with_invalid_state_is_rejected(): void
    {
        $this->withSession(['sso_state' => 'expected-state']);

        $response = $this->get('/sso/callback?code=abc123&state=wrong-state');

        $response->assertStatus(403);
    }

    public function test_callback_without_code_returns_422(): void
    {
        $this->withSession(['sso_state' => 'expected-state']);

        $response = $this->get('/sso/callback?state=expected-state');

        $response->assertStatus(422);
    }

    public function test_callback_without_state_returns_422(): void
    {
        $this->withSession(['sso_state' => 'expected-state']);

        $response = $this->get('/sso/callback?code=abc123');

        $response->assertStatus(422);
    }

    public function test_valid_callback_creates_local_user_and_logs_them_in(): void
    {
        $this->mock(SsoService::class, function ($mock) {
            $mock->shouldReceive('exchangeCode')
                ->once()
                ->with('abc123')
                ->andReturn([
                    'user' => [
                        'id' => 42,
                        'name' => 'Jane Example',
                        'email' => 'jane@example.com',
                        'global_roles' => ['super_admin'],
                        'subscription_tier' => 'pro',
                    ],
                    'access_token' => 'plain-text-token',
                ]);
        });

        $this->withSession(['sso_state' => 'expected-state']);

        $response = $this->get('/sso/callback?code=abc123&state=expected-state');

        $response->assertRedirect();
        $this->assertAuthenticated();

        $user = User::where('parent_user_id', 42)->first();
        $this->assertNotNull($user);
        $this->assertSame('Jane Example', $user->name);
        $this->assertSame('jane@example.com', $user->email);
        $this->assertSame(['super_admin'], $user->global_roles);
        $this->assertSame('pro', $user->subscription_tier);
        $this->assertSame('plain-text-token', decrypt($user->sso_access_token));
        $this->assertTrue($user->hasRole('member'));
    }

    public function test_repeat_callback_updates_existing_user_instead_of_duplicating(): void
    {
        $this->mock(SsoService::class, function ($mock) {
            $mock->shouldReceive('exchangeCode')->twice()->andReturn([
                'user' => [
                    'id' => 42,
                    'name' => 'Jane Example',
                    'email' => 'jane@example.com',
                    'global_roles' => [],
                    'subscription_tier' => null,
                ],
                'access_token' => 'token-one',
            ], [
                'user' => [
                    'id' => 42,
                    'name' => 'Jane Renamed',
                    'email' => 'jane@example.com',
                    'global_roles' => [],
                    'subscription_tier' => null,
                ],
                'access_token' => 'token-two',
            ]);
        });

        $this->withSession(['sso_state' => 'state-one']);
        $this->get('/sso/callback?code=abc123&state=state-one');

        $this->assertSame(1, User::count());

        $this->withSession(['sso_state' => 'state-two']);
        $this->get('/sso/callback?code=abc456&state=state-two');

        $this->assertSame(1, User::count());
        $this->assertSame('Jane Renamed', User::first()->name);
    }

    public function test_local_role_assignments_are_preserved_on_resync(): void
    {
        Role::findOrCreate('editor');

        $user = User::factory()->create(['parent_user_id' => 42]);
        $user->syncRoles(['editor']);

        $this->mock(SsoService::class, function ($mock) {
            $mock->shouldReceive('exchangeCode')->once()->andReturn([
                'user' => [
                    'id' => 42,
                    'name' => 'Jane Example',
                    'email' => 'jane@example.com',
                    'global_roles' => [],
                    'subscription_tier' => null,
                ],
                'access_token' => 'token',
            ]);
        });

        $this->withSession(['sso_state' => 'expected-state']);
        $this->get('/sso/callback?code=abc123&state=expected-state');

        $user->refresh();
        $this->assertTrue($user->hasRole('editor'));
        $this->assertFalse($user->hasRole('member'));
    }

    public function test_authenticated_user_can_access_protected_route(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertStatus(200);
    }

    public function test_parent_failure_during_token_exchange_returns_controlled_503(): void
    {
        $this->mock(SsoService::class, function ($mock) {
            $mock->shouldReceive('exchangeCode')
                ->once()
                ->andThrow(new ConnectException('Connection failed', new \GuzzleHttp\Psr7\Request('POST', 'api/sso/token')));
        });

        $this->withSession(['sso_state' => 'expected-state']);
        $response = $this->get('/sso/callback?code=abc123&state=expected-state');

        $response->assertStatus(503);
    }

    public function test_logout_clears_session_and_attempts_parent_revocation(): void
    {
        $user = User::factory()->create([
            'sso_access_token' => encrypt('plain-token'),
        ]);

        $this->mock(SsoService::class, function ($mock) {
            $mock->shouldReceive('revokeToken')
                ->once()
                ->with('plain-token');
        });

        $response = $this->actingAs($user)->post('/logout');

        $response->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_logout_succeeds_locally_even_if_parent_revocation_fails(): void
    {
        $user = User::factory()->create([
            'sso_access_token' => encrypt('plain-token'),
        ]);

        $this->mock(SsoService::class, function ($mock) {
            $mock->shouldReceive('revokeToken')
                ->once()
                ->andThrow(new ConnectException('Connection failed', new \GuzzleHttp\Psr7\Request('POST', 'api/sso/logout')));
        });

        $response = $this->actingAs($user)->post('/logout');

        $response->assertRedirect('/');
        $this->assertGuest();
    }
}
