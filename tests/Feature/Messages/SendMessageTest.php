<?php

namespace Tests\Feature\Messages;

use App\Events\MessageSent;
use App\Models\Room;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RecordingBroadcaster;
use Tests\TestCase;

class SendMessageTest extends TestCase
{
    use RefreshDatabase;

    private RecordingBroadcaster $sockets;

    private Room $room;

    private User $ann;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sockets = $this->recordBroadcasts();
        $this->room = Room::factory()->create();
        $this->ann = User::factory()->create(['name' => 'Ann']);
    }

    private function send(array $input, ?User $as = null, ?int $roomId = null)
    {
        return $this->withToken($this->tokenFor($as ?? $this->ann))
            ->postJson('/api/rooms/'.($roomId ?? $this->room->id).'/messages', $input);
    }

    public function test_message_is_saved_and_pushed_live_to_the_room(): void
    {
        $response = $this->send(['message' => 'Hello everyone'])
            ->assertCreated()
            ->assertJsonPath('data.message', 'Hello everyone')
            ->assertJsonPath('data.room_id', $this->room->id)
            ->assertJsonPath('data.user', ['id' => $this->ann->id, 'name' => 'Ann']);

        $this->assertDatabaseHas('messages', [
            'id' => $response->json('data.id'),
            'room_id' => $this->room->id,
            'user_id' => $this->ann->id,
            'message' => 'Hello everyone',
        ]);

        $this->assertCount(1, $this->sockets->sent);
        $broadcast = $this->sockets->sent[0];
        $this->assertSame(["private-chat.{$this->room->id}"], $broadcast['channels']);
        $this->assertSame('message.sent', $broadcast['event']);
        // Live listeners get exactly what the sender got, so both render the same message.
        $this->assertSame($response->json('data'), json_decode(json_encode(array_diff_key($broadcast['payload'], ['socket' => 0])), true));
    }

    public function test_message_appears_in_the_rooms_history(): void
    {
        $id = $this->send(['message' => 'Remember the standup'])->json('data.id');

        $this->freshClient()
            ->withToken($this->tokenFor(User::factory()->create()))
            ->getJson("/api/rooms/{$this->room->id}/messages")
            ->assertJsonPath('data.0.id', $id);
    }

    public function test_author_and_room_come_from_the_token_and_url_not_the_body(): void
    {
        $bob = User::factory()->create();
        $otherRoom = Room::factory()->create();

        $this->send(['message' => 'Not Bob', 'user_id' => $bob->id, 'room_id' => $otherRoom->id])
            ->assertCreated()
            ->assertJsonPath('data.user.id', $this->ann->id)
            ->assertJsonPath('data.room_id', $this->room->id);

        $this->assertDatabaseMissing('messages', ['user_id' => $bob->id]);
        $this->assertDatabaseMissing('messages', ['room_id' => $otherRoom->id]);
    }

    public function test_signed_out_visitors_cannot_post(): void
    {
        $this->postJson("/api/rooms/{$this->room->id}/messages", ['message' => 'hi'])->assertUnauthorized();

        $this->assertDatabaseCount('messages', 0);
        $this->assertSame([], $this->sockets->sent);
    }

    public function test_posting_to_a_room_that_does_not_exist_is_not_found(): void
    {
        $this->send(['message' => 'hello?'], roomId: 999999)->assertNotFound();

        $this->assertDatabaseCount('messages', 0);
        $this->assertSame([], $this->sockets->sent);
    }

    public function test_outer_spaces_are_trimmed_but_line_breaks_inside_are_kept(): void
    {
        $this->send(['message' => "   first line\nsecond line   "])
            ->assertCreated()
            ->assertJsonPath('data.message', "first line\nsecond line");
    }

    public function test_two_thousand_characters_is_accepted(): void
    {
        $this->send(['message' => str_repeat('a', 2000)])->assertCreated();
    }

    public function test_long_non_latin_message_that_fits_the_live_channel_is_delivered(): void
    {
        $this->send(['message' => str_repeat('가', 1500)])->assertCreated();

        $this->assertCount(1, $this->sockets->sent);
        $this->assertLessThanOrEqual(MessageSent::MAX_PAYLOAD_BYTES, strlen(json_encode($this->sockets->sent[0]['payload'])));
    }

    public static function undeliverableMessages(): array
    {
        // Within 2,000 characters, but over 10 KB once JSON-escaped for Pusher/Reverb.
        // Before the size check these were saved (201) and silently never delivered live.
        return [
            '2,000 Korean characters' => [str_repeat('가', 2000)],
            '1,000 emoji' => [str_repeat('😀', 1000)],
        ];
    }

    #[DataProvider('undeliverableMessages')]
    public function test_message_too_big_to_deliver_live_is_refused_with_a_clear_reason(string $text): void
    {
        $this->assertLessThanOrEqual(2000, mb_strlen($text));

        $this->send(['message' => $text])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['message' => 'too long to deliver']);

        $this->assertDatabaseCount('messages', 0);
        $this->assertSame([], $this->sockets->sent);
    }

    public static function invalidMessages(): array
    {
        return [
            'missing' => [[]],
            'empty' => [['message' => '']],
            'only spaces and newlines' => [['message' => "  \n\t  "]],
            '2,001 characters' => [['message' => str_repeat('a', 2001)]],
            'not text' => [['message' => ['hello']]],
            'a number' => [['message' => 42]],
        ];
    }

    #[DataProvider('invalidMessages')]
    public function test_invalid_message_is_rejected_saved_nowhere_and_not_broadcast(array $input): void
    {
        $this->send($input)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('message');

        $this->assertDatabaseCount('messages', 0);
        $this->assertSame([], $this->sockets->sent);
    }

    public function test_message_is_kept_even_when_the_live_service_is_down(): void
    {
        Exceptions::fake();
        $this->useBroadcaster(fn () => new class extends RecordingBroadcaster
        {
            public function broadcast(array $channels, $event, array $payload = [])
            {
                throw new BroadcastException('Pusher error: cURL error 7: Failed to connect.');
            }
        });

        $response = $this->send(['message' => 'Is anyone there?'])->assertCreated();

        $this->assertDatabaseHas('messages', ['id' => $response->json('data.id')]);
        Exceptions::assertReported(BroadcastException::class);
    }

    public function test_sending_is_limited_to_sixty_messages_a_minute_per_person(): void
    {
        $token = $this->tokenFor($this->ann);

        for ($i = 1; $i <= 60; $i++) {
            $this->withToken($token)->postJson("/api/rooms/{$this->room->id}/messages", ['message' => "msg {$i}"])->assertCreated();
        }

        $this->withToken($token)->postJson("/api/rooms/{$this->room->id}/messages", ['message' => 'one too many'])
            ->assertTooManyRequests();
        $this->assertDatabaseCount('messages', 60);

        // The limit is per person: someone else in the same room is unaffected.
        $this->freshClient()->send(['message' => 'I can still talk'], User::factory()->create())->assertCreated();

        // And Ann can talk again after the minute.
        $this->travel(61)->seconds();
        $this->freshClient()->withToken($token)
            ->postJson("/api/rooms/{$this->room->id}/messages", ['message' => 'back again'])
            ->assertCreated();
    }
}
