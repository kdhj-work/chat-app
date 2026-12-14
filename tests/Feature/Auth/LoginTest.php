<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['email' => 'ann@example.com', 'password' => 'correct-horse']);
    }

    private function login(string $email, string $password)
    {
        return $this->postJson('/api/login', ['email' => $email, 'password' => $password]);
    }

    public function test_correct_credentials_return_a_working_token(): void
    {
        $response = $this->login('ann@example.com', 'correct-horse')
            ->assertOk()
            ->assertJsonPath('user.id', $this->user->id);

        $this->freshClient()
            ->withToken($response->json('token'))
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'ann@example.com');
    }

    public function test_email_capitalisation_and_surrounding_spaces_do_not_matter(): void
    {
        $this->login(' ANN@Example.com ', 'correct-horse')->assertOk();
    }

    public function test_wrong_password_is_rejected_without_issuing_a_token(): void
    {
        $this->login('ann@example.com', 'Correct-horse')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'The provided credentials are incorrect.']);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_unknown_email_gets_the_same_answer_as_a_wrong_password(): void
    {
        // Different answers would let anyone check which emails have accounts.
        $wrongPassword = $this->login('ann@example.com', 'nope-nope');
        $unknownEmail = $this->login('nobody@example.com', 'nope-nope');

        $this->assertSame($wrongPassword->status(), $unknownEmail->status());
        $this->assertSame($wrongPassword->json(), $unknownEmail->json());
    }

    public function test_each_login_is_a_separate_session_and_both_stay_valid(): void
    {
        $phone = $this->login('ann@example.com', 'correct-horse')->json('token');
        $laptop = $this->login('ann@example.com', 'correct-horse')->json('token');

        $this->assertNotSame($phone, $laptop);
        $this->assertSame(2, $this->user->tokens()->count());

        $this->freshClient()->withToken($phone)->getJson('/api/me')->assertOk();
        $this->freshClient()->withToken($laptop)->getJson('/api/me')->assertOk();
    }

    public static function malformedLogins(): array
    {
        return [
            'email missing' => [['password' => 'correct-horse'], 'email'],
            'email malformed' => [['email' => 'ann', 'password' => 'correct-horse'], 'email'],
            'password missing' => [['email' => 'ann@example.com'], 'password'],
            'password empty' => [['email' => 'ann@example.com', 'password' => ''], 'password'],
        ];
    }

    #[DataProvider('malformedLogins')]
    public function test_malformed_login_is_rejected(array $input, string $field): void
    {
        $this->postJson('/api/login', $input)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    }

    public function test_password_guessing_is_stopped_after_ten_attempts_a_minute(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->login('ann@example.com', "guess-{$i}")->assertUnprocessable();
        }

        // Even the right password is refused until the window passes.
        $this->login('ann@example.com', 'correct-horse')->assertTooManyRequests();
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->travel(61)->seconds();
        $this->login('ann@example.com', 'correct-horse')->assertOk();
    }
}
