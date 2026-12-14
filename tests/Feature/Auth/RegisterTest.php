<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegisterTest extends TestCase
{
    use RefreshDatabase;

    private function register(array $overrides = [])
    {
        return $this->postJson('/api/register', array_merge([
            'name' => 'Ann Lee',
            'email' => 'ann@example.com',
            'password' => 'correct-horse',
        ], $overrides));
    }

    public function test_new_user_receives_a_token_that_signs_them_in(): void
    {
        $response = $this->register()
            ->assertCreated()
            ->assertJsonPath('user.name', 'Ann Lee')
            ->assertJsonPath('user.email', 'ann@example.com');

        $this->freshClient()
            ->withToken($response->json('token'))
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.id', $response->json('user.id'));
    }

    public function test_password_is_stored_hashed_and_never_returned(): void
    {
        $response = $this->register()->assertCreated();

        $this->assertStringNotContainsString('correct-horse', $response->getContent());
        $response->assertJsonMissingPath('user.password');

        $stored = User::sole()->password;
        $this->assertNotSame('correct-horse', $stored);
        $this->assertTrue(Hash::check('correct-horse', $stored));
    }

    public function test_new_user_can_log_in_with_the_password_they_chose(): void
    {
        // The controller hashes and the model has a "hashed" cast: a double hash would break login.
        $this->register()->assertCreated();

        $this->postJson('/api/login', ['email' => 'ann@example.com', 'password' => 'correct-horse'])
            ->assertOk();
    }

    public function test_email_is_saved_trimmed_and_in_lower_case(): void
    {
        $this->register(['email' => '  Ann@Example.COM '])
            ->assertCreated()
            ->assertJsonPath('user.email', 'ann@example.com');

        $this->assertDatabaseHas('users', ['email' => 'ann@example.com']);
    }

    public function test_email_that_is_taken_in_any_capitalisation_is_rejected(): void
    {
        User::factory()->create(['email' => 'ann@example.com']);

        $this->register(['email' => 'ANN@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('users', 1);
    }

    public function test_longest_name_and_shortest_password_allowed_are_accepted(): void
    {
        $this->register(['name' => str_repeat('a', 255), 'password' => '12345678'])
            ->assertCreated();
    }

    public static function invalidRegistrations(): array
    {
        return [
            'name missing' => [['name' => null], 'name'],
            'name only spaces' => [['name' => '    '], 'name'],
            'name too long' => [['name' => str_repeat('a', 256)], 'name'],
            'name not text' => [['name' => ['Ann']], 'name'],
            'email missing' => [['email' => null], 'email'],
            'email malformed' => [['email' => 'ann.example.com'], 'email'],
            'email too long' => [['email' => str_repeat('a', 244).'@example.com'], 'email'],
            'password missing' => [['password' => null], 'password'],
            'password 7 characters' => [['password' => '1234567'], 'password'],
        ];
    }

    #[DataProvider('invalidRegistrations')]
    public function test_invalid_registration_is_rejected_and_creates_nothing(array $input, string $field): void
    {
        $this->register($input)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_more_than_ten_attempts_a_minute_from_one_client_are_refused(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->register(['email' => 'not-an-email'])->assertUnprocessable();
        }

        $this->register()->assertTooManyRequests();
        $this->assertDatabaseCount('users', 0);

        $this->travel(61)->seconds();
        $this->register()->assertCreated();
    }
}
