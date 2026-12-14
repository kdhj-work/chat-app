# Deployment: Local (Docker) vs Vercel

| Concern         | Local (Docker Compose)            | Vercel (serverless)                                     |
| --------------- | --------------------------------- | ------------------------------------------------------- |
| Runtime         | `php-fpm` + `nginx` containers    | `vercel-php` function (`api/index.php`)                 |
| Env file        | `.env` from `.env.docker.example` | Vercel dashboard / `vercel env` (`.env.vercel.example`) |
| Database        | MySQL container (`DB_HOST=mysql`) | External managed DB via `DB_URL`                        |
| Cache / session | Redis container                   | `array`/`cookie` (or external Redis)                    |
| Queue           | `queue` container (`queue:work`)  | None (`sync`) or external worker                        |
| WebSockets      | Reverb container on :8080         | Not possible, use Pusher/Ably                           |
| Filesystem      | Writable bind mount               | Read-only except `/tmp`                                 |
| Logs            | `storage/logs`                    | `stderr` (Vercel logs)                                  |
| Migrations      | Auto on `app` start               | Run from your machine / CI                              |
| Debug           | `APP_DEBUG=true`                  | `APP_DEBUG=false`                                       |

## Local

```powershell
.\scripts\setup-local.ps1          # build + start
.\scripts\setup-local.ps1 -Fresh   # reset data
.\scripts\setup-local.ps1 -Down    # stop
docker compose exec app php artisan test
```

## Vercel

```powershell
npm i -g vercel
vercel login
.\scripts\deploy-vercel.ps1 -Prod -Migrate
```
