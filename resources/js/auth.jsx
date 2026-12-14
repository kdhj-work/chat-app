import { createContext, useContext, useEffect, useState } from "react";
import { api, getToken, setToken } from "./api";

const AuthContext = createContext(null);
export const useAuth = () => useContext(AuthContext);

export function AuthProvider({ children }) {
    const [user, setUser] = useState(null);
    const [loading, setLoading] = useState(!!getToken());

    // Restore the session from a saved token.
    useEffect(() => {
        if (!getToken()) return;
        api("/me")
            .then((d) => setUser(d.user))
            .catch(() => setToken(null))
            .finally(() => setLoading(false));
    }, []);

    const authenticate = async (path, body) => {
        const d = await api(path, { method: "POST", body });
        setToken(d.token);
        setUser(d.user);
    };

    const value = {
        user,
        loading,
        login: (email, password) => authenticate("/login", { email, password }),
        register: (name, email, password) => authenticate("/register", { name, email, password }),
        logout: async () => {
            try {
                await api("/logout", { method: "POST" });
            } catch {
                /* token may already be invalid */
            }
            setToken(null);
            setUser(null);
        },
    };

    return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}
