<?php

namespace Tests\Feature\Broadcasting;

use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * POST /api/broadcasting/auth: the socket server only lets a browser join a private or
 * presence channel if Laravel signs the request. pusher-js posts it form-encoded.
 */
class ChannelAuthTest extends TestCase
{
    use RefreshDatabase;

    private const SOCKET_ID = '1234.5678';

    private User $ann;

    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useSigningBroadcaster();
        $this->ann = User::factory()->create(['name' => 'Ann', 'email' => 'ann@example.com']);
        $this->room = Room::factory()->create();
    }

    private function authorize(string $channel, ?User $as = null, array $extra = [])
    {
        return $this->withToken($this->tokenFor($as ?? $this->ann))
            ->withHeader('Accept', 'application/json')
            ->post('/api/broadcasting/auth', ['socket_id' => self::SOCKET_ID, 'channel_name' => $channel] + $extra);
    }

    private function signature(string $stringToSign): string
    {
        return self::SOCKET_KEY.':'.hash_hmac('sha256', $stringToSign, self::SOCKET_SECRET);
    }

    public function test_signed_in_user_gets_a_valid_signature_for_a_rooms_message_channel(): void
    {
        $channel = "private-chat.{$this->room->id}";

        $this->authorize($channel)
            ->assertOk()
            ->assertExactJson(['auth' => $this->signature(self::SOCKET_ID.':'.$channel)]);
    }

    public function test_presence_identity_is_the_token_owner_with_name_only(): void
    {
        $channel = "presence-room.{$this->room->id}";

        $response = $this->authorize($channel)->assertOk();

        $channelData = $response->json('channel_data');
        // The Pusher protocol sends user_id as a string; realtime.js compares ids as strings.
        $this->assertSame(
            ['user_id' => (string) $this->ann->id, 'user_info' => ['id' => $this->ann->id, 'name' => 'Ann']],
            json_decode($channelData, true),
        );
        $this->assertStringNotContainsString('ann@example.com', $response->getContent());
        // The signature covers the identity, so the browser can't swap in another user.
        $this->assertSame($this->signature(self::SOCKET_ID.':'.$channel.':'.$channelData), $response->json('auth'));
    }

    public function test_identity_fields_in_the_request_are_ignored(): void
    {
        $bob = User::factory()->create(['name' => 'Bob']);

        $response = $this->authorize("presence-room.{$this->room->id}", extra: [
            'user_id' => $bob->id,
            'channel_data' => json_encode(['user_id' => $bob->id, 'user_info' => ['name' => 'Bob']]),
        ])->assertOk();

        $this->assertSame((string) $this->ann->id, json_decode($response->json('channel_data'), true)['user_id']);
    }

    public function test_every_signed_in_user_may_join_any_existing_room(): void
    {
        $stranger = User::factory()->create();

        $this->authorize("private-chat.{$this->room->id}", $stranger)->assertOk();
        $this->freshClient()->authorize("presence-room.{$this->room->id}", $stranger)->assertOk();
    }

    public function test_signed_out_visitors_get_no_signature(): void
    {
        $this->withHeader('Accept', 'application/json')
            ->post('/api/broadcasting/auth', ['socket_id' => self::SOCKET_ID, 'channel_name' => "private-chat.{$this->room->id}"])
            ->assertUnauthorized();
    }

    public function test_channels_for_rooms_that_do_not_exist_are_refused(): void
    {
        $this->authorize('private-chat.999999')->assertForbidden();
        $this->freshClient()->authorize('presence-room.999999')->assertForbidden();
        $this->freshClient()->authorize('private-chat.abc')->assertForbidden();
    }

    public function test_channels_the_app_does_not_define_are_refused(): void
    {
        foreach (['private-admin', 'private-chat', 'presence-chat-admins', "private-App.Models.User.{$this->ann->id}x"] as $channel) {
            $this->freshClient()->authorize($channel)->assertForbidden();
        }
    }

    public function test_a_user_may_join_their_own_notification_channel_but_not_someone_elses(): void
    {
        $bob = User::factory()->create();

        $this->authorize("private-App.Models.User.{$this->ann->id}")->assertOk();
        $this->freshClient()->authorize("private-App.Models.User.{$bob->id}")->assertForbidden();
    }

    public function test_request_without_a_channel_name_is_refused(): void
    {
        $this->withToken($this->tokenFor($this->ann))
            ->withHeader('Accept', 'application/json')
            ->post('/api/broadcasting/auth', ['socket_id' => self::SOCKET_ID])
            ->assertForbidden();
    }

    public function test_malformed_socket_id_is_rejected_as_bad_input_not_a_server_error(): void
    {
        // Previously each of these crashed inside the Pusher library with a 500.
        foreach (['', 'abc', '1234', '1234.5678:private-chat.1', '1.2.3'] as $socketId) {
            $this->freshClient()
                ->withToken($this->tokenFor($this->ann))
                ->withHeader('Accept', 'application/json')
                ->post('/api/broadcasting/auth', ['socket_id' => $socketId, 'channel_name' => "private-chat.{$this->room->id}"])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('socket_id')
                ->assertJsonMissingPath('auth');
        }
    }

    public function test_socket_id_is_checked_only_after_the_caller_is_known(): void
    {
        // A signed-out caller learns nothing about input rules: plain 401.
        $this->withHeader('Accept', 'application/json')
            ->post('/api/broadcasting/auth', ['socket_id' => 'abc', 'channel_name' => 'private-chat.1'])
            ->assertUnauthorized();
    }
}
