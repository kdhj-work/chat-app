import Pusher from "pusher-js";
import { getToken } from "./api";

const env = import.meta.env;

// Hosted Pusher when its key is set (Vercel); otherwise the self-hosted Reverb
// server, which speaks the same protocol (local Docker).
function options() {
    const auth = {
        channelAuthorization: {
            endpoint: "/api/broadcasting/auth",
            transport: "ajax",
            headersProvider: () => ({
                Authorization: `Bearer ${getToken()}`,
                Accept: "application/json",
            }),
        },
    };

    if (env.VITE_PUSHER_APP_KEY) {
        return { key: env.VITE_PUSHER_APP_KEY, cluster: env.VITE_PUSHER_APP_CLUSTER, ...auth };
    }

    if (env.VITE_REVERB_APP_KEY) {
        const tls = (env.VITE_REVERB_SCHEME ?? "https") === "https";
        return {
            key: env.VITE_REVERB_APP_KEY,
            cluster: "", // required by pusher-js, unused by Reverb
            wsHost: env.VITE_REVERB_HOST ?? window.location.hostname,
            wsPort: Number(env.VITE_REVERB_PORT ?? 80),
            wssPort: Number(env.VITE_REVERB_PORT ?? 443),
            forceTLS: tls,
            enabledTransports: ["ws", "wss"],
            ...auth,
        };
    }

    return null;
}

let pusher;

/** The shared connection, or null when no real-time service is configured. */
function client() {
    if (pusher === undefined) {
        const o = options();
        if (!o) console.warn("Real-time disabled: set VITE_REVERB_APP_KEY or VITE_PUSHER_APP_KEY.");
        pusher = o ? new Pusher(o.key, o) : null;
    }
    return pusher;
}

/** Subscribe to a room's private channel. Returns an unsubscribe function. */
export function subscribeToRoom(roomId, onMessage) {
    const c = client();
    if (!c) return () => {};

    const name = `private-chat.${roomId}`;
    const channel = c.subscribe(name);
    channel.bind("message.sent", onMessage);

    return () => {
        channel.unbind("message.sent", onMessage);
        c.unsubscribe(name);
    };
}

/**
 * Join a room's presence channel: who is in the room, and who is typing.
 * - onMembers(Set<string>) fires with the ids (as strings) of everyone currently in the
 *   room, including yourself, on join and whenever someone arrives or leaves. A user
 *   with several tabs open stays in the set until their last tab leaves.
 * - onTyping({ id, name }) fires when another member is typing. The sender is identified
 *   by the server-verified user_id, never by the event payload.
 * Returns { typing(), leave() }.
 */
export function joinRoomPresence(roomId, { onMembers = () => {}, onTyping = () => {} } = {}) {
    const c = client();
    if (!c) return { typing() {}, leave() {} };

    const name = `presence-room.${roomId}`;
    const channel = c.subscribe(name);

    const emitMembers = () => {
        const ids = new Set();
        channel.members.each((m) => ids.add(String(m.id)));
        onMembers(ids);
    };
    const onTypingEvent = (_data, meta) => {
        const member = meta?.user_id != null ? channel.members.get(meta.user_id) : null;
        if (member?.info) onTyping({ id: member.info.id, name: member.info.name });
    };

    const bindings = {
        "pusher:subscription_succeeded": emitMembers,
        "pusher:member_added": emitMembers,
        "pusher:member_removed": emitMembers,
        "client-typing": onTypingEvent,
    };
    Object.entries(bindings).forEach(([event, fn]) => channel.bind(event, fn));

    return {
        typing() {
            if (channel.subscribed) channel.trigger("client-typing", {});
        },
        leave() {
            Object.entries(bindings).forEach(([event, fn]) => channel.unbind(event, fn));
            c.unsubscribe(name);
        },
    };
}

/** Fires with the connection state ('connected', 'connecting', 'unavailable', ...). */
export function onConnectionState(cb) {
    const c = client();
    if (!c) {
        cb("offline");
        return () => {};
    }

    const conn = c.connection;
    const handler = (s) => cb(s.current);
    conn.bind("state_change", handler);
    cb(conn.state);
    return () => conn.unbind("state_change", handler);
}
