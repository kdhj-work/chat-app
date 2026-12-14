import { useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { useAuth } from "../auth";

export default function AuthForm({ mode }) {
    const isSignup = mode === "signup";
    const { login, register } = useAuth();
    const navigate = useNavigate();

    const [form, setForm] = useState({ name: "", email: "", password: "" });
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);

    const set = (k) => (e) => setForm({ ...form, [k]: e.target.value });

    const submit = async (e) => {
        e.preventDefault();
        setBusy(true);
        setErrors({});
        try {
            if (isSignup) await register(form.name, form.email, form.password);
            else await login(form.email, form.password);
            navigate("/rooms", { replace: true });
        } catch (err) {
            setErrors(
                err.errors && Object.keys(err.errors).length ? err.errors : { form: [err.message] },
            );
        } finally {
            setBusy(false);
        }
    };

    const fieldError = (k) => errors[k] && <small className="error">{errors[k][0]}</small>;

    return (
        <main className="center">
            <form className="card" onSubmit={submit}>
                <h2>{isSignup ? "Create account" : "Welcome back"}</h2>

                {isSignup && (
                    <label>
                        Name
                        <input value={form.name} onChange={set("name")} required autoFocus />
                        {fieldError("name")}
                    </label>
                )}

                <label>
                    Email
                    <input
                        type="email"
                        value={form.email}
                        onChange={set("email")}
                        required
                        autoFocus={!isSignup}
                    />
                    {fieldError("email")}
                </label>

                <label>
                    Password
                    <input
                        type="password"
                        value={form.password}
                        onChange={set("password")}
                        required
                        minLength={isSignup ? 8 : undefined}
                    />
                    {fieldError("password")}
                </label>

                {fieldError("form")}

                <button className="btn primary" disabled={busy}>
                    {busy ? "Please wait…" : isSignup ? "Sign up" : "Log in"}
                </button>

                <p className="muted small">
                    {isSignup ? (
                        <>
                            Have an account? <Link to="/login">Log in</Link>
                        </>
                    ) : (
                        <>
                            New here? <Link to="/signup">Sign up</Link>
                        </>
                    )}
                </p>
            </form>
        </main>
    );
}
