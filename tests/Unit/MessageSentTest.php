<?php

namespace Tests\Unit;

use App\Events\MessageSent;
use App\Models\Message;
use App\Models\Room;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MessageSentTest extends TestCase
{
    use RefreshDatabase;

    public function test_broadcasts_during_the_request_not_through_the_queue(): void
    {
        // Vercel runs no queue worker; a queued broadcast would never be sent there.
        $this->assertInstanceOf(ShouldBroadcastNow::class, new MessageSent(Message::factory()->create()));
    }

    public function test_goes_to_the_rooms_private_channel_under_the_name_the_browser_listens_for(): void
    {
        $message = Message::factory()->create();
        $event = new MessageSent($message);

        $channels = $event->broadcastOn();
        $this->assertCount(1, $channels);
        $this->assertInstanceOf(PrivateChannel::class, $channels[0]);
        $this->assertSame("private-chat.{$message->room_id}", $channels[0]->name);
        $this->assertSame('message.sent', $event->broadcastAs()); // realtime.js binds 'message.sent'
    }

    public function test_payload_carries_the_message_and_author_name_but_no_private_data(): void
    {
        $author = User::factory()->create(['name' => 'Ann', 'email' => 'ann@example.com']);
        $message = Message::factory()->for($author)->create(['message' => 'Hi']);
        $message->setRelation('user', $author->fresh()); // fully loaded user, email and all

        $payload = (new MessageSent($message))->broadcastWith();

        $this->assertSame(['id', 'room_id', 'user', 'message', 'created_at'], array_keys($payload));
        $this->assertSame(['id' => $author->id, 'name' => 'Ann'], $payload['user']);
        $this->assertSame('Hi', $payload['message']);
        $this->assertStringNotContainsString('ann@example.com', json_encode($payload));
    }

    public function test_loads_the_author_when_missing_and_reuses_it_when_present(): void
    {
        $author = User::factory()->create(['name' => 'Ann']);
        $message = Message::factory()->for($author)->create();

        $bare = Message::find($message->id);
        $this->assertSame('Ann', (new MessageSent($bare))->broadcastWith()['user']['name']);

        $loaded = Message::with('user')->find($message->id);
        DB::enableQueryLog();
        new MessageSent($loaded);
        $this->assertSame([], DB::getQueryLog(), 'An already-loaded author must not be fetched again.');
    }

    public function test_size_limit_is_exact_at_the_boundary(): void
    {
        $user = User::factory()->create(['name' => 'Ann']);
        $room = Room::factory()->create();
        $draft = fn (string $text) => tap(new Message(['room_id' => $room->id, 'user_id' => $user->id, 'message' => $text]), function ($m) use ($user) {
            $m->id = PHP_INT_MAX;
            $m->created_at = now();
            $m->setRelation('user', $user);
        });

        // Each "a" adds one byte, so pad an empty message up to the limit exactly.
        $base = strlen(json_encode((new MessageSent($draft('')))->broadcastWith()));
        $room_left = MessageSent::MAX_PAYLOAD_BYTES - $base;

        $this->assertTrue(MessageSent::fitsTransport($draft(str_repeat('a', $room_left))));
        $this->assertFalse(MessageSent::fitsTransport($draft(str_repeat('a', $room_left + 1))));
    }

    public function test_non_latin_text_costs_more_than_its_character_count(): void
    {
        $user = User::factory()->create(['name' => 'Ann']);
        $make = fn (string $text) => Message::factory()->for($user)->make(['message' => $text])->setRelation('user', $user);

        $this->assertTrue(MessageSent::fitsTransport($make(str_repeat('a', 2000))));
        $this->assertTrue(MessageSent::fitsTransport($make(str_repeat('가', 1500))));
        $this->assertFalse(MessageSent::fitsTransport($make(str_repeat('가', 2000))));
        $this->assertFalse(MessageSent::fitsTransport($make(str_repeat('😀', 1000))));
    }

    public function test_a_very_long_author_name_counts_against_the_limit(): void
    {
        $longName = User::factory()->create(['name' => str_repeat('😀', 255)]);
        $short = User::factory()->create(['name' => 'Al']);
        $text = str_repeat('가', 1450);

        $as = fn (User $u) => Message::factory()->for($u)->make(['message' => $text])->setRelation('user', $u);

        $this->assertTrue(MessageSent::fitsTransport($as($short)));
        $this->assertFalse(MessageSent::fitsTransport($as($longName)));
    }
}
