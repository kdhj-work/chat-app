import { Link } from "react-router-dom";

export default function Landing() {
    return (
        <main className="center landing">
            <h1>Chat</h1>
            <p className="muted">Public rooms. Real-time messages.</p>
            <div className="row">
                <Link className="btn primary" to="/signup">
                    Sign up
                </Link>
                <Link className="btn" to="/login">
                    Log in
                </Link>
            </div>
        </main>
    );
}
