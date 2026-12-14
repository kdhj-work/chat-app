<?php

namespace Tests\Unit\Models;

use App\Models\Message;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What disappears with a room or an account, and what must survive. */
class DeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_room_removes_its_messages_and_only_its_messages(): void
    {
        [$lobby, $random] = Room::factory()->count(2)->create();
        Message::factory()->for($lobby)->count(3)->create();
        $kept = Message::factory()->for($random)->create();

        $lobby->delete();

        $this->assertSame([$kept->id], Message::pluck('id')->all());
    }

    public function test_deleting_an_account_removes_their_messages_but_not_the_conversation_around_them(): void
    {
        $room = Room::factory()->create();
        $leaver = User::factory()->create();
        $stayer = User::factory()->create();
        Message::factory()->for($room)->for($leaver)->count(2)->create();
        $reply = Message::factory()->for($room)->for($stayer)->create();

        $leaver->delete();

        $this->assertSame([$reply->id], Message::pluck('id')->all());
        $this->assertModelExists($room);
    }
}
