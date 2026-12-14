<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Room;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;

class ChatSocketController extends Controller
{
    /** GET /api/ws/chat/{roomId}: tells the client what to subscribe to. */
    public function show(Request $request, int $roomId)
    {
        $room = Room::findOrFail($roomId);

        abort_unless($this->isMember($request, $room->id), 403, 'You are not a member of this room.');

        return response()->json([
            'provider' => 'pusher',
            'key' => config('broadcasting.connections.pusher.key'),
            'cluster' => config('broadcasting.connections.pusher.options.cluster'),
            'channel' => "private-chat.{$room->id}",
            'event' => 'message.sent',
            'auth_endpoint' => url('/api/broadcasting/auth'),
        ]);
    }

    /** POST /api/broadcasting/auth: Pusher calls this (via the client) to authorize a private channel. */
    public function auth(Request $request)
    {
        $validated = $request->validate([
            'socket_id' => ['required', 'string', 'regex:/^\d+\.\d+$/'],
            'channel_name' => ['required', 'string', 'regex:/^private-chat\.\d+$/'],
        ]);

        $roomId = (int) str($validated['channel_name'])->after('private-chat.')->toString();

        abort_unless($this->isMember($request, $roomId), 403);

        $pusher = Broadcast::connection('pusher')->getPusher();

        return response(
            $pusher->authorizeChannel($validated['channel_name'], $validated['socket_id']),
            200,
            ['Content-Type' => 'application/json']
        );
    }

    private function isMember(Request $request, int $roomId): bool
    {
        return $request->user()->rooms()->where('rooms.id', $roomId)->exists();
    }
}
