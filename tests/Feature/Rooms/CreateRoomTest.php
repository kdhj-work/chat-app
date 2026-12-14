<?php

namespace Tests\Feature\Rooms;

use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CreateRoomTest extends TestCase
{
    use RefreshDatabase;

    private function create(array $input)
    {
        return $this->withToken($this->tokenFor(User::factory()->create()))->postJson('/api/rooms', $input);
    }

    public function test_signed_in_user_creates_a_room_that_everyone_then_sees_first(): void
    {
        Room::factory()->count(2)->create(['created_at' => now()->subHour()]);

        $response = $this->create(['name' => 'Release planning', 'description' => 'Ship dates and blockers'])
            ->assertCreated()
            ->assertJsonPath('message', 'Room created successfully')
            ->assertJsonPath('data.name', 'Release planning')
            ->assertJsonPath('data.description', 'Ship dates and blockers');

        $id = $response->json('data.id');
        $this->assertDatabaseHas('rooms', ['id' => $id, 'name' => 'Release planning']);

        // Another user sees it at the top of the list.
        $this->freshClient()
            ->withToken($this->tokenFor(User::factory()->create()))
            ->getJson('/api/rooms')
            ->assertJsonPath('data.0.id', $id);
    }

    public function test_signed_out_visitors_cannot_create_rooms(): void
    {
        $this->postJson('/api/rooms', ['name' => 'Lobby'])->assertUnauthorized();

        $this->assertDatabaseCount('rooms', 0);
    }

    public function test_description_is_optional_and_blank_means_none(): void
    {
        $this->create(['name' => 'No description'])->assertCreated()->assertJsonPath('data.description', null);
        $this->freshClient()->create(['name' => 'Blank', 'description' => '   '])->assertCreated()->assertJsonPath('data.description', null);

        $this->assertSame(2, Room::whereNull('description')->count());
    }

    public function test_surrounding_spaces_are_removed_from_the_name(): void
    {
        $this->create(['name' => '   Lobby  '])->assertCreated()->assertJsonPath('data.name', 'Lobby');
    }

    public function test_longest_allowed_name_and_description_are_accepted(): void
    {
        $this->create(['name' => str_repeat('n', 255), 'description' => str_repeat('d', 1000)])->assertCreated();
    }

    public static function invalidRooms(): array
    {
        return [
            'name missing' => [['description' => 'x'], 'name'],
            'name only spaces' => [['name' => '   '], 'name'],
            'name too long' => [['name' => str_repeat('n', 256)], 'name'],
            'name not text' => [['name' => ['Lobby']], 'name'],
            'description too long' => [['name' => 'Lobby', 'description' => str_repeat('d', 1001)], 'description'],
            'description not text' => [['name' => 'Lobby', 'description' => ['x']], 'description'],
        ];
    }

    #[DataProvider('invalidRooms')]
    public function test_invalid_room_is_rejected_and_not_saved(array $input, string $field): void
    {
        $this->create($input)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('rooms', 0);
    }
}
