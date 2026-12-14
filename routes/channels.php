<?php

use App\Models\Room;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});

// Rooms are public to every signed-in user, so any authenticated user may listen
// to an existing room. Signed-out visitors can't subscribe (private channel).
Broadcast::channel('chat.{roomId}', function ($user, $roomId) {
    return Room::whereKey($roomId)->exists();
});

// Presence channel for typing indicators. The returned array is the member info other
// clients see; the server attaches the verified user_id to each client event, so a
// user can't pretend to be someone else.
Broadcast::channel('room.{roomId}', function ($user, $roomId) {
    return Room::whereKey($roomId)->exists()
        ? ['id' => $user->id, 'name' => $user->name]
        : false;
});
