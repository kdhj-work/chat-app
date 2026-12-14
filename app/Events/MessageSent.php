<?php

namespace App\Events;

use App\Http\Resources\MessageResource;
use App\Models\Message;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class MessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * Pusher rejects events whose JSON data is over 10 KB. Reverb enforces a similar limit
     * (config/reverb.php max_request_size). The data is JSON-encoded with PHP's default
     * flags, so every non-ASCII character costs 6 bytes ("\uXXXX") and an emoji costs 12.
     * A message within the 2,000-character limit can still be too big to deliver.
     */
    public const MAX_PAYLOAD_BYTES = 10_000;

    /** Whether this message's broadcast payload fits the transport's size limit. */
    public static function fitsTransport(Message $message): bool
    {
        return strlen(json_encode((new self($message))->broadcastWith(), JSON_THROW_ON_ERROR)) <= self::MAX_PAYLOAD_BYTES;
    }

    public function __construct(public Message $message)
    {
        $this->message->loadMissing('user:id,name');
    }

    public function broadcastOn(): array
    {
        // Pusher channel name: "private-chat.{roomId}"
        return [new PrivateChannel('chat.'.$this->message->room_id)];
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return (new MessageResource($this->message))->resolve();
    }
}
