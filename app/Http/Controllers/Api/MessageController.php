<?php

namespace App\Http\Controllers\Api;

use App\Events\MessageSent;
use App\Http\Controllers\Controller;
use App\Http\Resources\MessageResource;
use App\Models\Message;
use App\Models\Room;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * All rooms are public: any authenticated user can read and post in any room.
 */
class MessageController extends Controller
{
    /** GET /api/rooms/{room}/messages  (latest 50, oldest first) */
    public function index(Room $room): JsonResponse
    {
        $messages = Message::query()
            ->where('room_id', $room->id)
            ->with('user:id,name')
            ->latest('id')
            ->limit(50)
            ->get()
            ->reverse()
            ->values();

        return response()->json([
            'room' => ['id' => $room->id, 'name' => $room->name, 'description' => $room->description],
            'data' => MessageResource::collection($messages)->resolve(),
        ]);
    }

    /** POST /api/rooms/{room}/messages */
    public function store(Request $request, Room $room): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['bail', 'required', 'string', 'max:2000', function (string $attribute, string $value, \Closure $fail) use ($request, $room) {
                // Measure the real broadcast payload: saving a message that can't be
                // delivered live would leave everyone else in the room without it.
                $draft = new Message(['room_id' => $room->id, 'user_id' => $request->user()->id, 'message' => $value]);
                $draft->id = PHP_INT_MAX;
                $draft->created_at = now();
                $draft->setRelation('user', $request->user());

                if (! MessageSent::fitsTransport($draft)) {
                    $fail('This message is too long to deliver. Shorten it: emoji and non-Latin characters take more space.');
                }
            }],
        ]);

        $message = Message::create([
            'room_id' => $room->id,
            'user_id' => $request->user()->id,
            'message' => $validated['message'],
        ])->load('user:id,name');

        // Message is already saved; a Pusher outage must not fail the request.
        try {
            broadcast(new MessageSent($message));
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['data' => (new MessageResource($message))->resolve()], 201);
    }
}
