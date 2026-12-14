import { defineConfig } from "vite";
import laravel from "laravel-vite-plugin";
import react from "@vitejs/plugin-react";

export default defineConfig({
    plugins: [
        laravel({
            input: ["resources/css/app.css", "resources/js/app.jsx"],
            refresh: true,
        }),
        react(),
    ],
    // Dev server runs inside Docker: bind to all interfaces, but tell the
    // browser (via public/hot) to load assets from localhost, not 0.0.0.0.
    server: {
        host: "0.0.0.0",
        port: 5173,
        strictPort: true,
        origin: "http://localhost:5173",
        cors: true,
        hmr: { host: "localhost" },
        watch: { usePolling: true },
    },
});
