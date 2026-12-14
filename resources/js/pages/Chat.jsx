import { useCallback, useEffect, useRef, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { api } from "../api";
import { useAuth } from "../auth";
import { joinRoomPresence, onConnectionState, subscribeToRoom } from "../realtime";

const TYPING_SEND_EVERY = 2000; // ms between our own "typing" signals
const TYPING_SHOW_FOR = 3500; // ms a typer stays visible without a new signal

function typingLabel(names) {
    if (names.length === 0) return "";
    if (names.length === 1) return `${names[0]} is typing…`;
    if (names.length === 2) return `${names[0]} and ${names[1]} are typing…`;
    return "Several people are typing…";
}

function PresenceDot({ online }) {
    const label = online ? "In this room now" : "Not in this room";
    return (
        <span
            className={`presence ${online ? "on" : ""}`}
            role="img"
            aria-label={label}
            title={label}
        />
    );
}

// Add messages, ignoring duplicates (the sender gets the HTTP response AND the broadcast).
const merge = (list, incoming) => {
    const seen = new Set(list.map((m) => m.id));
    const fresh = incoming.filter((m) => !seen.has(m.id));
    return fresh.length ? [...list, ...fresh].sort((a, b) => a.id - b.id) : list;
};

export default function Chat() {
    const { id } = useParams();
    const { user } = useAuth();
    const [room, setRoom] = useState(null);
    const [messages, setMessages] = useState([]);
    const [text, setText] = useState("");
    const [error, setError] = useState("");
    const [state, setState] = useState("connecting");
    const [typers, setTypers] = useState({}); // userId -> name
    const [online, setOnline] = useState(() => new Set()); // ids (strings) of users in this room now
    const bottom = useRef(null);
    const presence = useRef(null);
    const typingTimers = useRef({});
    const lastTypingSent = useRef(0);

    const stopTyping = useCallback((userId) => {
        clearTimeout(typingTimers.current[userId]);
        delete typingTimers.current[userId];
        setTypers((prev) => {
            if (!(userId in prev)) return prev;
            const next = { ...prev };
            delete next[userId];
            return next;
        });
    }, []);

    const loadHistory = useCallback(async () => {
        try {
            const d = await api(`/rooms/${id}/messages`);
            setRoom(d.room);
            setMessages((prev) => merge(prev, d.data));
        } catch (e) {
            setError(e.status === 404 ? "Room not found." : e.message);
        }
    }, [id]);

    useEffect(() => {
        setMessages([]);
        setRoom(null);
        setError("");

        // Subscribe first, then load history, so nothing is missed in between.
        const unsubscribe = subscribeToRoom(id, (m) => {
            stopTyping(m.user.id); // their message arrived, so they're done typing
            setMessages((prev) => merge(prev, [m]));
        });
        loadHistory();

        setTypers({});
        setOnline(new Set());
        presence.current = joinRoomPresence(id, {
            onMembers: setOnline,
            onTyping: ({ id: userId, name }) => {
                if (userId === user.id) return;
                clearTimeout(typingTimers.current[userId]);
                typingTimers.current[userId] = setTimeout(
                    () => stopTyping(userId),
                    TYPING_SHOW_FOR,
                );
                setTypers((prev) => (prev[userId] === name ? prev : { ...prev, [userId]: name }));
            },
        });

        // Pusher doesn't replay missed events, so refetch after a reconnect.
        let wasDown = false;
        const offState = onConnectionState((s) => {
            setState(s);
            if (s === "connected" && wasDown) loadHistory();
            wasDown = s !== "connected";
        });

        return () => {
            unsubscribe();
            offState();
            presence.current?.leave();
            presence.current = null;
            Object.values(typingTimers.current).forEach(clearTimeout);
            typingTimers.current = {};
        };
    }, [id, loadHistory, stopTyping, user.id]);

    const onInput = (e) => {
        setText(e.target.value);
        const now = Date.now();
        if (e.target.value.trim() && now - lastTypingSent.current > TYPING_SEND_EVERY) {
            lastTypingSent.current = now;
            presence.current?.typing();
        }
    };

    useEffect(() => {
        bottom.current?.scrollIntoView({ behavior: "smooth" });
    }, [messages]);

    const send = async (e) => {
        e.preventDefault();
        const body = text.trim();
        if (!body) return;
        setText("");
        setError("");
        lastTypingSent.current = 0; // next keystroke signals immediately
        try {
            const d = await api(`/rooms/${id}/messages`, {
                method: "POST",
                body: { message: body },
            });
            setMessages((prev) => merge(prev, [d.data]));
        } catch (err) {
            setText(body);
            setError(err.errors?.message?.[0] || err.message);
        }
    };

    return (
        <div className="page chat">
            <header className="topbar">
                <Link to="/rooms">← Rooms</Link>
                <strong>{room?.name ?? "…"}</strong>
                <span className={`dot ${state === "connected" ? "on" : ""}`} title={state}>
                    {state === "connected" ? "Live" : state}
                </span>
            </header>

            <div className="messages">
                {messages.length === 0 && !error && (
                    <p className="muted center">No messages yet. Say hi!</p>
                )}
                {messages.map((m) => (
                    <div key={m.id} className={`msg ${m.user.id === user.id ? "mine" : ""}`}>
                        <div className="meta">
                            {m.user.id === user.id ? (
                                "You"
                            ) : (
                                <>
                                    {/* Only shown while connected: otherwise the member list may be stale. */}
                                    {state === "connected" && (
                                        <PresenceDot online={online.has(String(m.user.id))} />
                                    )}
                                    {m.user.name}
                                </>
                            )}{" "}
                            ·{" "}
                            {new Date(m.created_at).toLocaleTimeString([], {
                                hour: "2-digit",
                                minute: "2-digit",
                            })}
                        </div>
                        <div className="bubble">{m.message}</div>
                    </div>
                ))}
                <div ref={bottom} />
            </div>

            <p className="typing muted small" aria-live="polite">
                {typingLabel(Object.values(typers))}
            </p>

            {error && <p className="error">{error}</p>}

            <form className="composer" onSubmit={send}>
                <input
                    value={text}
                    onChange={onInput}
                    placeholder="Type a message…"
                    maxLength={2000}
                    autoFocus
                />
                <button className="btn primary" disabled={!text.trim()}>
                    Send
                </button>
            </form>
        </div>
    );
}
