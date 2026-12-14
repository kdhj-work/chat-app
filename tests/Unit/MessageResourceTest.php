<?php

namespace Tests\Unit;

use App\Http\Resources\MessageResource;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MessageResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_timestamp_is_an_iso_8601_utc_string_the_browser_can_parse(): void
    {
        Carbon::setTestNow('2026-12-14 09:30:05');
        $message = Message::factory()->create();

        $json = json_decode(json_encode((new MessageResource($message->load('user')))->resolve()), true);

        $this->assertSame('2026-12-14T09:30:05.000000Z', $json['created_at']);
    }

    public function test_text_is_returned_exactly_as_stored_for_the_browser_to_escape(): void
    {
        // React escapes on render; encoding here would show "&lt;b&gt;" to readers.
        $message = Message::factory()->create(['message' => '<b>bold?</b> & "quotes" 😀']);

        $json = (new MessageResource($message->load('user')))->resolve();

        $this->assertSame('<b>bold?</b> & "quotes" 😀', $json['message']);
    }

    public function test_author_of_a_message_is_reported_even_after_a_rename(): void
    {
        $author = User::factory()->create(['name' => 'Ann']);
        $message = Message::factory()->for($author)->create();
        $author->update(['name' => 'Ann Lee']);

        $json = (new MessageResource($message->fresh()->load('user')))->resolve();

        $this->assertSame(['id' => $author->id, 'name' => 'Ann Lee'], $json['user']);
    }
}
