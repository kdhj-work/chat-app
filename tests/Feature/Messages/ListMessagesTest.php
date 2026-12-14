<?php

namespace Tests\Feature\Messages;

use App\Models\Message;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ListMessagesTest extends TestCase
{
    use RefreshDatabase;

    private function history($roomId)
    {
        return $this->withToken($this->tokenFor(User::factory()->create()))->getJson("/api/rooms/{$roomId}/messages");
    }

    public function test_signed_out_visitors_cannot_read_a_room(): void
    {
        $room = Room::factory()->create();
        Message::factory()->for($room)->create();

        $this->getJson("/api/rooms/{$room->id}/messages")->assertUnauthorized();
    }

    public function test_conversation_is_returned_oldest_first_with_the_room_and_authors(): void
    {
        $room = Room::factory()->create(['name' => 'Lobby', 'description' => 'Say hi']);
        $ann = User::factory()->create(['name' => 'Ann']);
        $bob = User::factory()->create(['name' => 'Bob']);
        Message::factory()->for($room)->for($ann)->create(['message' => 'Morning!']);
        Message::factory()->for($room)->for($bob)->create(['message' => 'Hi Ann']);

        $response = $this->history($room->id)->assertOk();

        $response->assertJsonPath('room', ['id' => $room->id, 'name' => 'Lobby', 'description' => 'Say hi']);
        $this->assertSame(['Morning!', 'Hi Ann'], $response->json('data.*.message'));
        $this->assertSame(['Ann', 'Bob'], $response->json('data.*.user.name'));
        $response->assertJsonPath('data.0.user', ['id' => $ann->id, 'name' => 'Ann']);
    }

    public function test_authors_email_addresses_are_never_exposed(): void
    {
        $room = Room::factory()->create();
        $author = User::factory()->create(['email' => 'private@example.com']);
        Message::factory()->for($room)->for($author)->create();

        $this->assertStringNotContainsString('private@example.com', $this->history($room->id)->getContent());
    }

    public function test_only_this_rooms_messages_are_returned(): void
    {
        [$lobby, $random] = Room::factory()->count(2)->create();
        Message::factory()->for($lobby)->create(['message' => 'in lobby']);
        Message::factory()->for($random)->create(['message' => 'in random']);

        $this->assertSame(['in lobby'], $this->history($lobby->id)->json('data.*.message'));
    }

    public function test_long_conversations_return_the_latest_fifty_in_order(): void
    {
        $room = Room::factory()->create();
        $ids = Message::factory()->for($room)->count(55)->create()->pluck('id')->all();

        $returned = $this->history($room->id)->assertOk()->json('data.*.id');

        $this->assertSame(array_slice($ids, 5), $returned);
    }

    public function test_room_without_messages_returns_an_empty_list(): void
    {
        $room = Room::factory()->create();

        $this->history($room->id)->assertOk()
            ->assertJsonPath('room.id', $room->id)
            ->assertJsonPath('data', []);
    }

    public function test_missing_or_malformed_room_ids_are_not_found(): void
    {
        foreach (['999999', 'abc', '1.5'] as $id) {
            $this->freshClient()->history($id)->assertNotFound();
        }
    }
}
