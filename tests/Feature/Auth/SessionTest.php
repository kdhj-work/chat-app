<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET /api/me and POST /api/logout */
class SessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_me_returns_only_the_public_profile(): void
    {
        $user = User::factory()->create(['name' => 'Ann Lee', 'email' => 'ann@example.com']);

        $this->withToken($this->tokenFor($user))
            ->getJson('/api/me')
            ->assertOk()
            ->assertExactJson(['user' => ['id' => $user->id, 'name' => 'Ann Lee', 'email' => 'ann@example.com']]);
    }

    public function test_me_without_a_token_is_unauthenticated(): void
    {
        $this->getJson('/api/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_forged_or_garbled_tokens_are_rejected(): void
    {
        $user = User::factory()->create();
        [$id] = explode('|', $this->tokenFor($user));

        foreach (['garbage', "{$id}|wrong-secret", '999999|'.str_repeat('x', 40), ''] as $token) {
            $this->freshClient()->withToken($token)->getJson('/api/me')->assertUnauthorized();
        }
    }

    public function test_token_of_a_deleted_account_stops_working(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenFor($user);

        $user->delete();

        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_logout_revokes_the_token_it_was_called_with(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenFor($user);

        $this->withToken($token)->postJson('/api/logout')
            ->assertOk()
            ->assertExactJson(['message' => 'Logged out']);

        $this->assertSame(0, $user->tokens()->count());
        $this->freshClient()->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_logout_on_one_device_keeps_other_devices_signed_in(): void
    {
        $user = User::factory()->create();
        $phone = $this->tokenFor($user);
        $laptop = $this->tokenFor($user);

        $this->withToken($phone)->postJson('/api/logout')->assertOk();

        $this->freshClient()->withToken($laptop)->getJson('/api/me')->assertOk();
        $this->freshClient()->withToken($phone)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_logging_out_twice_with_the_same_token_fails_the_second_time(): void
    {
        $token = $this->tokenFor(User::factory()->create());

        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->freshClient()->withToken($token)->postJson('/api/logout')->assertUnauthorized();
    }

    public function test_logout_without_a_token_is_unauthenticated(): void
    {
        $this->postJson('/api/logout')->assertUnauthorized();
    }
}
