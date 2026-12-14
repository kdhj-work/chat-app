<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Room;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoomController extends Controller
{
    /**
     * List chat rooms.
     */
    public function view(Request $request): JsonResponse
    {
        $rooms = Room::query()
            ->select([
                'id',
                'name',
                'description',
                'created_at',
            ])
            ->latest()
            ->latest('id') // tie-break: rooms created in the same second must not shift between pages
            ->paginate(10);

        return response()->json([
            'message' => 'Rooms retrieved successfully',
            'data' => $rooms->items(),
            'meta' => [
                'current_page' => $rooms->currentPage(),
                'per_page' => $rooms->perPage(),
                'total' => $rooms->total(),
                'last_page' => $rooms->lastPage(),
            ],
        ], 200);
    }

    /**
     * Create a chat room.
     */
    public function create(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);

        $room = Room::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
        ]);

        return response()->json([
            'message' => 'Room created successfully',
            'data' => [
                'id' => $room->id,
                'name' => $room->name,
                'description' => $room->description,
                'created_at' => $room->created_at,
            ],
        ], 201);
    }
}
