# Chat App

A real-time chat application. Users create an account, browse and create chat rooms, and exchange messages inside a room.

- **Backend:** Laravel 13 (PHP 8.4) JSON API
- **Frontend:** React 19 single-page app, built with Vite
- **Local runtime:** Docker Compose (nginx, php-fpm, MySQL, Redis, Reverb, a queue worker and the Vite dev server)
- **Hosted runtime:** Vercel serverless functions (see [DEPLOYMENT.md](DEPLOYMENT.md))

## Contents

1. [Project overview and architecture](#1-project-overview-and-architecture)
2. [Installation and setup](#2-installation-and-setup)
3. [Environment configuration](#3-environment-configuration)
4. [Database migrations](#4-database-migrations)

---

## 1. Project overview and architecture

### 1.1 What the app does

| Feature            | How it works                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Sign up / log in   | `POST /api/register` and `POST /api/login` return a Laravel Sanctum personal access token. The browser stores it in `localStorage` (`chat_token`) and sends it as `Authorization: Bearer <token>`.                                                                                                                                                                                                                                               |
| Rooms              | Any signed-in user can list rooms (paginated, 10 per page) and create new ones. Rooms are public.                                                                                                                                                                                                                                                                                                                                                |
| Messages           | Signed-in users read the latest 50 messages in a room and post new ones (rate-limited to 60 per minute). A message must also fit the 10 KB live-delivery limit: about 1,600 Korean characters or 800 emoji, against 2,000 Latin characters.                                                                                                                                                                                                      |
| Live updates       | Posting a message fires a `MessageSent` event, broadcast on the private channel `private-chat.{roomId}` as `message.sent`. The chat page subscribes with `pusher-js` and shows new messages without a reload.                                                                                                                                                                                                                                    |
| Presence indicator | Each message shows a dot beside the author's name: filled green if they're in the room now, hollow grey if not. It uses the presence channel `presence-room.{roomId}`'s member list, which updates live as people join and leave. A user with several tabs open stays online until their last tab closes. Dots are hidden while your own connection is down, because the list could be stale.                                                    |
| Typing indicator   | While a user types, their browser sends a `client-typing` event on the presence channel `presence-room.{roomId}`, at most once every 2 s. Other members see "Alice is typing…" for 3.5 s after the last signal, or until Alice's message arrives. The event goes browser → Reverb/Pusher → browsers and never hits Laravel. The name shown comes from the server-verified `user_id` and the channel's member list, never from the event payload. |

### 1.2 Technology stack

| Layer                  | Technology                                                                   |
| ---------------------- | ---------------------------------------------------------------------------- |
| API                    | Laravel 13, Laravel Sanctum 4 (token auth)                                   |
| Real-time              | Laravel Reverb locally (self-hosted WebSocket server); Pusher on Vercel      |
| Frontend               | React 19, React Router 7, `pusher-js`, plain CSS (`resources/css/app.css`)   |
| Build tool             | Vite (via `vite-plus`) with `laravel-vite-plugin` and `@vitejs/plugin-react` |
| Database               | MySQL 8.4 locally; an external MySQL or Postgres database on Vercel          |
| Cache, sessions, queue | Redis 7 locally; `array` / `cookie` / `sync` on Vercel                       |

### 1.3 Local architecture (Docker Compose)

```
 Browser
   │  http://localhost:8000          ws://localhost:8080        http://localhost:5173
   ▼                                   ▼                           ▼
┌────────┐   FastCGI :9000   ┌──────────────┐               ┌──────────────┐
│ nginx  │ ────────────────▶ │ app          │               │ vite         │
│ :80    │                   │ php-fpm      │               │ dev server + │
└────────┘                   │ runs         │               │ hot reload   │
                             │ migrations   │               └──────────────┘
                             └──────┬───────┘
          ┌─────────────────────────┼───────────────────────────┐
          ▼                         ▼                           ▼
   ┌────────────┐            ┌────────────┐              ┌────────────┐
   │ mysql      │            │ redis      │◀──── jobs ───│ queue      │
   │ :3306      │            │ cache,     │              │ queue:work │
   │ (host 3307)│            │ sessions,  │              └────────────┘
   └────────────┘            │ queue      │              ┌────────────┐
                             └────────────┘              │ reverb     │
                                                         │ :8080      │
                                                         └────────────┘
```

| Service  | Image / build target         | Purpose                                                                                                                    |
| -------- | ---------------------------- | -------------------------------------------------------------------------------------------------------------------------- |
| `app`    | `Dockerfile`, target `local` | php-fpm. Runs `php artisan migrate` on startup (`RUN_MIGRATIONS=true`). Every other PHP service waits until it is healthy. |
| `nginx`  | `nginx:1.27-alpine`          | Serves `public/` and forwards PHP requests to `app:9000`. Config: [docker/nginx/default.conf](docker/nginx/default.conf).  |
| `vite`   | same image as `app`          | Runs `npm install && npm run dev` and serves JS/CSS with hot reload on port 5173.                                          |
| `queue`  | same image as `app`          | `php artisan queue:work redis`.                                                                                            |
| `reverb` | same image as `app`          | `php artisan reverb:start` on port 8080.                                                                                   |
| `mysql`  | `mysql:8.4`                  | Data is kept in the `mysql-data` volume.                                                                                   |
| `redis`  | `redis:7-alpine`             | Data is kept in the `redis-data` volume.                                                                                   |

The project folder is bind-mounted into the containers, so code changes take effect without a rebuild. `vendor/` and `node_modules/` live in named Docker volumes instead of the bind mount. This keeps them fast on Windows, but it means **you must install packages from inside the containers** (see [2.5](#25-everyday-commands)).

### 1.4 Request flow

1. **Page load.** Every URL that does not start with `/api` matches the catch-all route in [routes/web.php](routes/web.php) and returns [resources/views/app.blade.php](resources/views/app.blade.php). In development, the `@vite` directive reads `public/hot` and points the browser at the Vite dev server for `resources/js/app.jsx` and `resources/css/app.css`.
2. **Client-side routing.** React Router in [resources/js/app.jsx](resources/js/app.jsx) renders the matching page:

    | Path                | Page       | Access      |
    | ------------------- | ---------- | ----------- |
    | `/`                 | `Landing`  | guests only |
    | `/login`, `/signup` | `AuthForm` | guests only |
    | `/rooms`            | `Rooms`    | signed in   |
    | `/rooms/:id`        | `Chat`     | signed in   |

3. **API calls.** [resources/js/api.js](resources/js/api.js) wraps `fetch('/api/...')` and attaches the bearer token. Routes are defined in [routes/api.php](routes/api.php):

    | Method | Endpoint                     | Auth           | Controller                                          |
    | ------ | ---------------------------- | -------------- | --------------------------------------------------- |
    | POST   | `/api/register`              | none (10/min)  | `AuthController@register`                           |
    | POST   | `/api/login`                 | none (10/min)  | `AuthController@login`                              |
    | POST   | `/api/logout`                | token          | `AuthController@logout` (revokes the current token) |
    | GET    | `/api/me`                    | token          | `AuthController@me`                                 |
    | GET    | `/api/rooms?page=N`          | token          | `RoomController@view`                               |
    | POST   | `/api/rooms`                 | token          | `RoomController@create`                             |
    | GET    | `/api/rooms/{room}/messages` | token          | `MessageController@index`                           |
    | POST   | `/api/rooms/{room}/messages` | token (60/min) | `MessageController@store`                           |

4. **Broadcasting.** `MessageController@store` saves the message and calls `broadcast(new MessageSent($message))`. The event implements `ShouldBroadcastNow`, so it is sent during the request rather than through the queue.
5. **Real-time subscription.** [resources/js/realtime.js](resources/js/realtime.js) opens one `pusher-js` connection:
    - to Pusher's hosted service if `VITE_PUSHER_APP_KEY` is set (Vercel),
    - otherwise to Reverb using the `VITE_REVERB_*` values (local Docker). Reverb speaks the Pusher protocol.

    To join `private-chat.{roomId}`, the client calls `POST /api/broadcasting/auth` with its bearer token. The route is registered in [bootstrap/app.php](bootstrap/app.php) with `auth:sanctum`. The rules in [routes/channels.php](routes/channels.php) let any signed-in user join any existing room: `chat.{roomId}` for messages, and the presence channel `room.{roomId}` (returns `{id, name}`) for typing. If neither key is set, real-time is turned off: the page still works, and the header shows "offline".

### 1.5 Known gaps

These issues are in the code today. Fix them before you depend on the features involved.

- **`ChatSocketController` is not routed.** Nothing needs it: channel auth is handled by Laravel's built-in `/api/broadcasting/auth`. It also calls `$user->rooms()`, a room-membership relation that doesn't exist (there is no membership table).
- **Leftover starter-kit files are unused:** `resources/js/app.tsx`, `resources/js/pages/welcome.tsx`, `app/Http/Middleware/HandleInertiaRequests.php`, `config/inertia.php`, `vite.config.old.ts`, and the root-level `entrypoint.sh` and `default.conf`. The Dockerfile uses the copies in `docker/`.
- **Composer's post-update hook fails** with `Please set up Boost with [php artisan boost:install] first.` Packages still install. Run `php artisan boost:install` once, or remove the `boost:update` script from `composer.json`.

### 1.6 Directory layout

```
app/
  Events/MessageSent.php          broadcast event
  Http/Controllers/Api/           Auth, Room, Message (and unused ChatSocket) controllers
  Http/Resources/MessageResource  JSON shape of a message
  Models/                         User, Room, Message
config/                           Laravel config (sanctum.php, reverb.php, broadcasting.php, ...)
database/migrations/              schema (see section 4)
database/factories, seeders/      test data
docker/                           entrypoint.sh, nginx/default.conf, php/local.ini
api/index.php                     Vercel entry point
resources/js/                     React SPA (app.jsx, api.js, auth.jsx, realtime.js, pages/)
resources/views/app.blade.php     HTML shell for the SPA
routes/                           api.php, web.php, channels.php
scripts/                          setup-local.ps1, deploy-vercel.ps1
```

---

## 2. Installation and setup

### 2.1 Prerequisites

| Tool            | Notes                                                                                                                              |
| --------------- | ---------------------------------------------------------------------------------------------------------------------------------- |
| Docker Desktop  | Use the WSL 2 backend on Windows. Docker Compose v2 is included.                                                                   |
| PowerShell 5.1+ | Only needed for the helper scripts in `scripts/`.                                                                                  |
| Git             | Repository settings force LF line endings (`.gitattributes`), which keeps `docker/entrypoint.sh` runnable inside Linux containers. |

PHP, Composer and Node do **not** need to be installed on your machine. They all run inside the containers.

These host ports must be free: **8000** (web), **5173** (Vite), **8080** (Reverb) and **3307** (MySQL). You can change them in `.env` (see section 3).

### 2.2 Quick start (Windows)

```powershell
git clone <repository-url> chat-app
cd chat-app
.\scripts\setup-local.ps1
```

The script:

1. creates `.env` from `.env.docker.example` if `.env` doesn't exist,
2. writes a random `APP_KEY` into `.env` if it's empty, **before** any container is created,
3. builds the images and starts every service (`docker compose up -d --build`).

The first run takes a few minutes while Composer and npm download dependencies. Then open **http://localhost:8000**.

### 2.3 Manual setup (macOS, Linux, WSL)

```bash
cp .env.docker.example .env
sed -i.bak "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env && rm .env.bak
docker compose up -d --build
```

Set the key **before** the first `up`. Containers read `.env` only when they are created, and Laravel ignores the file's `APP_KEY` while the container has an empty one. Generating the key afterwards and running `docker compose restart` leaves every page returning 500. If that has already happened, run `docker compose up -d`: it recreates the containers with the new value.

### 2.4 Check that it works

```bash
docker compose ps                    # app and mysql should show "healthy"
docker compose logs -f vite          # wait for "VITE ... ready"
cat public/hot                       # must be http://localhost:5173, not 0.0.0.0
docker compose exec app php artisan migrate:status
```

Then open http://localhost:8000, sign up, create a room and send a message.

### 2.5 Everyday commands

| Task                             | Command                                                                                       |
| -------------------------------- | --------------------------------------------------------------------------------------------- |
| Start / stop                     | `docker compose up -d` / `docker compose down` (or `.\scripts\setup-local.ps1 -Down`)         |
| Reset all data                   | `.\scripts\setup-local.ps1 -Fresh` (**deletes the database and Redis volumes**)               |
| Follow logs                      | `docker compose logs -f app` (or `vite`, `queue`, `reverb`, `nginx`)                          |
| Run tests                        | `docker compose exec app php artisan test` (in-memory SQLite; never touches the dev database) |
| Artisan                          | `docker compose exec app php artisan <command>`                                               |
| Add a PHP package                | `docker compose exec app composer require <package>`                                          |
| Add a JS package                 | `docker compose exec vite npm install <package>`                                              |
| Rebuild after Dockerfile changes | `docker compose up -d --build`                                                                |

Run `composer` and `npm` **inside** the containers. Running them on the host updates `composer.json` / `package.json` but not the `vendor` and `node_modules` volumes the containers actually use.

### 2.6 Troubleshooting

| Symptom                                                                                              | Cause and fix                                                                                                                                                                                  |
| ---------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Blank white page; the console shows scripts failing to load from `0.0.0.0:5173`                      | The `server` options in [vite.config.js](vite.config.js) must be top-level, with `origin: 'http://localhost:5173'`. Restart with `docker compose restart vite`, then hard-refresh the browser. |
| Blank white page; the console says `Failed to resolve import "<package>"`                            | A JS dependency is missing from `package.json`. Install it with `docker compose exec vite npm install <package>`.                                                                              |
| Chat room page goes blank; the console says `You must pass your app key when you instantiate Pusher` | An old `realtime.js` is cached. Hard-refresh. The current version falls back to Reverb, or to "offline" when no key is set.                                                                    |
| Chat header stays on "connecting" / "unavailable"                                                    | Reverb isn't reachable from the browser. Check `docker compose logs reverb` and that `VITE_REVERB_HOST` / `VITE_REVERB_PORT` match the published port.                                         |
| `Call to undefined method ...::createToken()`                                                        | Sanctum isn't installed or `User` lacks `HasApiTokens`. Both are now fixed. If it comes back, run `docker compose exec app composer install`.                                                  |
| `vendor/autoload.php` not found, or `app` never becomes healthy                                      | The first `composer install` is still running or failed. Check `docker compose logs app`.                                                                                                      |
| Port already in use                                                                                  | Change `APP_PORT`, `REVERB_PORT` or `DB_FORWARD_PORT` in `.env`, then run `docker compose up -d`.                                                                                              |
| `.env` changes have no effect                                                                        | Containers read `.env` when they start. Run `docker compose up -d` (recreates changed services), or `docker compose restart <service>`.                                                        |

### 2.7 Production image

The [Dockerfile](Dockerfile) also has production targets:

- `production`: php-fpm with dependencies installed (`--no-dev`) and compiled frontend assets in `public/build`
- `web`: nginx with a copy of `public/`

The `web` stage does not copy an nginx config yet. Add `COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf` before using it. For Vercel deployment, see [DEPLOYMENT.md](DEPLOYMENT.md).

---

## 3. Environment configuration

### 3.1 Which file to use

| File                  | Use it for                                                                                                                          |
| --------------------- | ----------------------------------------------------------------------------------------------------------------------------------- |
| `.env.docker.example` | **Local Docker development.** Copy it to `.env`.                                                                                    |
| `.env.vercel.example` | Reference list of variables to set in the Vercel dashboard (`vercel env add`). Never commit real values.                            |
| `.env.example`        | Laravel default for running without Docker (SQLite, database-backed queue and cache).                                               |
| `.env`                | Your local copy. Git ignores it and `.dockerignore` keeps it out of images. Compose passes it to the containers through `env_file`. |

### 3.2 Local variables

**Application**

| Variable    | Default                 | Notes                                                                                          |
| ----------- | ----------------------- | ---------------------------------------------------------------------------------------------- |
| `APP_NAME`  | `"Chat App"`            |                                                                                                |
| `APP_ENV`   | `local`                 |                                                                                                |
| `APP_KEY`   | _(empty)_               | Generate with `php artisan key:generate`. Changing it invalidates sessions and encrypted data. |
| `APP_DEBUG` | `true`                  | Must be `false` anywhere that isn't local.                                                     |
| `APP_URL`   | `http://localhost:8000` | Must match the URL you open in the browser.                                                    |
| `APP_PORT`  | `8000`                  | Host port mapped to nginx. Update `APP_URL` if you change it.                                  |

**Database**

| Variable                                      | Default                        | Notes                                                                                   |
| --------------------------------------------- | ------------------------------ | --------------------------------------------------------------------------------------- |
| `DB_CONNECTION`                               | `mysql`                        |                                                                                         |
| `DB_HOST`                                     | `mysql`                        | The Compose service name. Containers reach the database by this name.                   |
| `DB_PORT`                                     | `3306`                         | Port inside the Docker network.                                                         |
| `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | `chat_app` / `chat` / `secret` | The MySQL container also uses these to create the database and user on **first** start. |
| `DB_ROOT_PASSWORD`                            | `rootsecret`                   | MySQL root password. Used by the health check.                                          |
| `DB_FORWARD_PORT`                             | `3307`                         | Host port for GUI clients: connect to `127.0.0.1:3307`.                                 |

The MySQL credentials take effect only when the `mysql-data` volume is first created. To change them later, update the user inside MySQL, or reset the volume with `.\scripts\setup-local.ps1 -Fresh` (this deletes all data).

**Cache, sessions and queue**

| Variable                                              | Default          | Notes                                      |
| ----------------------------------------------------- | ---------------- | ------------------------------------------ |
| `REDIS_CLIENT`                                        | `phpredis`       | The PHP extension is built into the image. |
| `REDIS_HOST` / `REDIS_PORT`                           | `redis` / `6379` |                                            |
| `CACHE_STORE` / `SESSION_DRIVER` / `QUEUE_CONNECTION` | `redis`          |                                            |

**Logging**

| Variable      | Default | Notes                                           |
| ------------- | ------- | ----------------------------------------------- |
| `LOG_CHANNEL` | `stack` | Logs are written to `storage/logs/laravel.log`. |
| `LOG_LEVEL`   | `debug` |                                                 |

**Real-time (Reverb)**

| Variable                                                                               | Default                                             | Notes                                                     |
| -------------------------------------------------------------------------------------- | --------------------------------------------------- | --------------------------------------------------------- |
| `BROADCAST_CONNECTION`                                                                 | `reverb`                                            |                                                           |
| `REVERB_APP_ID` / `REVERB_APP_KEY` / `REVERB_APP_SECRET`                               | `local-app` / `local-key` / `local-secret`          | Use random values on any shared server.                   |
| `REVERB_HOST` / `REVERB_PORT` / `REVERB_SCHEME`                                        | `reverb` / `8080` / `http`                          | How **Laravel** reaches Reverb inside the Docker network. |
| `VITE_REVERB_APP_KEY` / `VITE_REVERB_HOST` / `VITE_REVERB_PORT` / `VITE_REVERB_SCHEME` | `${REVERB_APP_KEY}` / `localhost` / `8080` / `http` | How the **browser** reaches Reverb.                       |

`VITE_*` variables are compiled into the JavaScript and are **visible to anyone who loads the page**. Never put secrets in them. After changing one, restart the dev server (`docker compose restart vite`) or rebuild the assets.

### 3.3 Vercel variables

Set these in Vercel → Project → Settings → Environment Variables. [.env.vercel.example](.env.vercel.example) explains each one. In summary:

- `APP_ENV=production`, `APP_DEBUG=false`, plus a real `APP_KEY` (`php artisan key:generate --show`) and `APP_URL`.
- An **external** database reachable over the internet: `DB_CONNECTION` plus `DB_URL`.
- The filesystem is read-only except `/tmp`, so the `APP_*_CACHE` and `VIEW_COMPILED_PATH` variables point there.
- `LOG_CHANNEL=stderr`, `SESSION_DRIVER=cookie`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`.
- `BROADCAST_CONNECTION=pusher` with the `PUSHER_*` and `VITE_PUSHER_*` values. Vercel cannot host Reverb.
- In the Pusher dashboard, turn on **App Settings → Enable client events**, or the typing indicator won't work. Locally, Reverb already allows client events from channel members (`REVERB_APP_ACCEPT_CLIENT_EVENTS_FROM=members`, the default).

### 3.4 Other configuration files

| File                                                   | Controls                                                             |
| ------------------------------------------------------ | -------------------------------------------------------------------- |
| [vite.config.js](vite.config.js)                       | Entry points and dev-server host, port, origin, HMR and file polling |
| [docker/php/local.ini](docker/php/local.ini)           | PHP memory limit (256M), upload size (20M), OPcache, error display   |
| [docker/nginx/default.conf](docker/nginx/default.conf) | Web server, body size limit (20M), PHP upstream                      |
| [config/sanctum.php](config/sanctum.php)               | Token expiry (default: tokens never expire) and stateful domains     |

---

## 4. Database migrations

### 4.1 Schema

| Migration                                               | Tables                                                                                                             |
| ------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------ |
| `0001_01_01_000000_create_users_table`                  | `users`, `password_reset_tokens`, `sessions`                                                                       |
| `0001_01_01_000001_create_cache_table`                  | `cache`, `cache_locks`                                                                                             |
| `0001_01_01_000002_create_jobs_table`                   | `jobs`, `job_batches`, `failed_jobs`                                                                               |
| `2026_12_14_063945_create_rooms_table`                  | `rooms` (`id`, `name`, `description`, timestamps)                                                                  |
| `2026_12_14_070100_create_messages_table`               | `messages` (`id`, `room_id` → `rooms`, `user_id` → `users`, `message`, timestamps; index on `room_id, created_at`) |
| `2026_12_14_095618_create_personal_access_tokens_table` | `personal_access_tokens` (Sanctum API tokens)                                                                      |

Deleting a room or a user also deletes their messages (`cascadeOnDelete`).

```
users 1───* messages *───1 rooms
users 1───* personal_access_tokens  (polymorphic: tokenable_type, tokenable_id)
```

### 4.2 Automatic migrations (local)

You normally don't need to run migrations by hand. When the `app` container starts, [docker/entrypoint.sh](docker/entrypoint.sh) runs `php artisan migrate --force`. Only `app` sets `RUN_MIGRATIONS=true`, and the queue, reverb and vite services wait for `app` to be healthy, so migrations never run twice at the same time.

To apply new migrations after pulling changes, either restart the container or run them directly:

```bash
docker compose restart app
# or
docker compose exec app php artisan migrate
```

### 4.3 Common commands

Run all of these inside the `app` container: `docker compose exec app php artisan ...`

| Task                               | Command                                         |
| ---------------------------------- | ----------------------------------------------- |
| Show which migrations have run     | `migrate:status`                                |
| Apply pending migrations           | `migrate`                                       |
| Preview the SQL without running it | `migrate --pretend`                             |
| Undo the last batch                | `migrate:rollback`                              |
| Undo the last N migrations         | `migrate:rollback --step=N`                     |
| Create a new table                 | `make:migration create_<things>_table`          |
| Change an existing table           | `make:migration add_<column>_to_<things>_table` |
| Seed test data                     | `db:seed`                                       |
| **Drop everything and rebuild**    | `migrate:fresh --seed`                          |

`migrate:fresh` drops **every table** in the database. Use it only on your local database.

The seeder ([database/seeders/DatabaseSeeder.php](database/seeders/DatabaseSeeder.php)) creates one user: `test@example.com`, password `password`. Factories exist for `User`, `Room` and `Message` if you want more data, e.g. `docker compose exec app php artisan tinker --execute="App\Models\Room::factory(5)->create()"`.

### 4.4 Writing migrations

- Never edit a migration that has already run anywhere shared. Create a new migration that alters the table.
- Always implement `down()` so `migrate:rollback` works.
- Add indexes for the columns you filter or sort on, like `messages(room_id, created_at)`.
- Test with `migrate` → `migrate:rollback` → `migrate` before committing.

### 4.5 Inspecting the database

From the host, connect any MySQL client to `127.0.0.1:3307` with the `DB_USERNAME` / `DB_PASSWORD` from `.env`. Or open a shell in the container:

```bash
docker compose exec mysql mysql -uchat -p chat_app
```

### 4.6 Production (Vercel)

Vercel has no release hook for PHP, so migrations run from your machine against the production database:

```powershell
.\scripts\deploy-vercel.ps1 -Prod -Migrate
```

The script asks for the remote `DB_URL` (input is hidden), runs `php artisan migrate --force`, then deploys. It requires PHP and Composer on your machine, and it assumes Postgres (`DB_CONNECTION=pgsql`). Edit [scripts/deploy-vercel.ps1](scripts/deploy-vercel.ps1) if you use MySQL.

Before migrating production:

1. Back up the database.
2. Preview the changes with `php artisan migrate --pretend`.
3. Deploy code that works with **both** the old and new schema first, then migrate. Remove old columns in a later release.
   #   c h a t - a p p 
    
    
