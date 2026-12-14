import { createRoot } from "react-dom/client";
import { BrowserRouter, Navigate, Route, Routes } from "react-router-dom";
import { AuthProvider, useAuth } from "./auth";
import Landing from "./pages/Landing";
import AuthForm from "./pages/AuthForm";
import Rooms from "./pages/Rooms";
import Chat from "./pages/Chat";

function Protected({ children }) {
    const { user, loading } = useAuth();
    if (loading) return <p className="center muted">Loading…</p>;
    return user ? children : <Navigate to="/" replace />;
}

function GuestOnly({ children }) {
    const { user, loading } = useAuth();
    if (loading) return <p className="center muted">Loading…</p>;
    return user ? <Navigate to="/rooms" replace /> : children;
}

function App() {
    return (
        <AuthProvider>
            <BrowserRouter>
                <Routes>
                    <Route
                        path="/"
                        element={
                            <GuestOnly>
                                <Landing />
                            </GuestOnly>
                        }
                    />
                    <Route
                        path="/login"
                        element={
                            <GuestOnly>
                                <AuthForm mode="login" />
                            </GuestOnly>
                        }
                    />
                    <Route
                        path="/signup"
                        element={
                            <GuestOnly>
                                <AuthForm mode="signup" />
                            </GuestOnly>
                        }
                    />
                    <Route
                        path="/rooms"
                        element={
                            <Protected>
                                <Rooms />
                            </Protected>
                        }
                    />
                    <Route
                        path="/rooms/:id"
                        element={
                            <Protected>
                                <Chat />
                            </Protected>
                        }
                    />
                    <Route path="*" element={<Navigate to="/" replace />} />
                </Routes>
            </BrowserRouter>
        </AuthProvider>
    );
}

createRoot(document.getElementById("root")).render(<App />);
