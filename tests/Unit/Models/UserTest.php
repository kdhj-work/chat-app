<?php

namespace Tests\Unit\Models;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_plain_password_is_hashed_on_save(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse']);

        $this->assertNotSame('correct-horse', $user->getRawOriginal('password'));
        $this->assertTrue(Hash::check('correct-horse', $user->getRawOriginal('password')));
    }

    public function test_an_already_hashed_password_is_not_hashed_twice(): void
    {
        // AuthController::register passes Hash::make(); the "hashed" cast must leave it alone.
        $user = User::factory()->create(['password' => Hash::make('correct-horse')]);

        $this->assertTrue(Hash::check('correct-horse', $user->getRawOriginal('password')));
    }

    public function test_password_and_remember_token_never_appear_when_serialised(): void
    {
        $user = User::factory()->create();

        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertArrayNotHasKey('remember_token', $user->toArray());
        $this->assertStringNotContainsString($user->getRawOriginal('password'), $user->toJson());
    }

    public function test_api_tokens_are_stored_hashed_so_a_database_leak_does_not_leak_sessions(): void
    {
        $user = User::factory()->create();

        $plain = $user->createToken('web')->plainTextToken;
        [, $secret] = explode('|', $plain, 2);

        $stored = $user->tokens()->sole()->token;
        $this->assertNotSame($secret, $stored);
        $this->assertSame(hash('sha256', $secret), $stored);
    }
}
