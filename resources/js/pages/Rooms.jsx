import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { api } from "../api";
import { useAuth } from "../auth";

export default function Rooms() {
    const { user, logout } = useAuth();
    const [rooms, setRooms] = useState([]);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1 });
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState("");
    const [name, setName] = useState("");
    const [description, setDescription] = useState("");
    const [formError, setFormError] = useState("");

    const load = useCallback(async (page = 1) => {
        setLoading(true);
        setError("");
        try {
            const d = await api(`/rooms?page=${page}`);
            setRooms(d.data);
            setMeta(d.meta);
        } catch (e) {
            setError(e.message);
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        load(1);
    }, [load]);

    const create = async (e) => {
        e.preventDefault();
        setFormError("");
        try {
            await api("/rooms", {
                method: "POST",
                body: { name, description: description || null },
            });
            setName("");
            setDescription("");
            load(1);
        } catch (err) {
            setFormError(err.errors?.name?.[0] || err.message);
        }
    };

    return (
        <div className="page">
            <header className="topbar">
                <strong>Rooms</strong>
                <span className="row">
                    <span className="muted small">{user.name}</span>
                    <button className="btn" onClick={logout}>
                        Log out
                    </button>
                </span>
            </header>

            <form className="inline-form" onSubmit={create}>
                <input
                    placeholder="New room name"
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    required
                    maxLength={255}
                />
                <input
                    placeholder="Description (optional)"
                    value={description}
                    onChange={(e) => setDescription(e.target.value)}
                    maxLength={1000}
                />
                <button className="btn primary">Create room</button>
            </form>
            {formError && <small className="error">{formError}</small>}

            {error && <p className="error">{error}</p>}
            {loading && <p className="muted">Loading…</p>}
            {!loading && !error && rooms.length === 0 && (
                <p className="muted">No rooms yet. Create the first one above.</p>
            )}

            <ul className="room-list">
                {rooms.map((r) => (
                    <li key={r.id}>
                        <Link to={`/rooms/${r.id}`}>
                            <strong>{r.name}</strong>
                            {r.description && <span className="muted">{r.description}</span>}
                        </Link>
                    </li>
                ))}
            </ul>

            {meta.last_page > 1 && (
                <div className="row pager">
                    <button
                        className="btn"
                        disabled={meta.current_page <= 1}
                        onClick={() => load(meta.current_page - 1)}
                    >
                        Prev
                    </button>
                    <span className="muted small">
                        Page {meta.current_page} of {meta.last_page}
                    </span>
                    <button
                        className="btn"
                        disabled={meta.current_page >= meta.last_page}
                        onClick={() => load(meta.current_page + 1)}
                    >
                        Next
                    </button>
                </div>
            )}
        </div>
    );
}
