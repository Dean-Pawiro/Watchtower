# Project Watchtower

Personal, self-hosted watch library for movies, TV and anime. Tracks what Dean is watching,
where playback stopped and what is finished, and syncs to AniList, MyAnimeList and Trakt.

**The full plan lives in `docs/BUILD_PLAN.md`. Read it before starting any task.**
Work through it phase by phase and tick off the checklist items there as they are done.

## Stack
- Must run on plain PHP shared hosting (e.g. Hostinger): **no Node on the server**. Node is a build tool on the dev PC only.
- Client: React + Vite + Tailwind (`client/`), built locally to static files (`client/dist/`)
- Server: plain PHP 8.1+, no framework, no Composer (`server/`, front controller `server/index.php`)
- Database: MySQL/MariaDB (WAMP locally), via PDO with native prepared statements
- Auth: PHP sessions stored in the `sessions` table, argon2id hashes via `password_hash`
- Metadata: TMDB API (Read Access Token, Bearer header) and AniList GraphQL; Trakt's public API stands in for TMDB while TMDB is unreachable (`src/tmdb_fallback.php`)
- Sync: AniList GraphQL, MyAnimeList API v2, Trakt API (via `sync_queue`, worked by a PHP cron script)

## Commands
- `npm run dev` — starts Vite and the PHP built-in server (`php -S` on :4000) together
- `npm run user:create -- --username dean --name "Dean" --admin` — creates a user (prompts for password)
- `npm run migrate` — applies `server/db/migrations/`
- `npm run build` — builds the client into `client/dist/`
- `npm test` — server and client tests (`tests/`; own database `<DB_NAME>_test`, all services faked). Run before a release; add a test with each fix in tracking, home rows or sync
- `npm run sync` — one sync worker run (`npm run dev` already runs it every minute; it also makes the weekly backup)
- `npm run backup` — database backup now (`backups/`, gitignored)
- `npm run unlock` — clears every sign-in block (12-hour IP blocks and locked PINs)
- On a server without Node: `php bin/migrate.php` and `php bin/create-user.php ...` from the `server/` folder

## Rules
- API keys and secrets stay server-side, read from `.env`. The client only calls `/api/*` on our PHP server. Exception: the login screens load Google's reCAPTCHA v3 script when `RECAPTCHA_SITE_KEY` is set (Dean, 9 Dec 2026).
- Never commit `.env`, `backups/` or any credentials.
- Visitors without an account only get the login screen's code (Dean, 10 Dec 2026): `App.jsx` and `Login.jsx` must not import pages, players or sources; everything after sign-in loads lazily through `AppRoutes.jsx`, which the build puts in `api/app/` and `GET /api/app/{file}` hands to signed-in users only.
- Every `/api` route sits behind `requireAuth`, except `/api/auth/login`, `/api/auth/profiles` and `/api/avatars/{file}` (the "Who's watching?" screen, approved by Dean 9 Dec 2026). Those two show nicknames and pictures only, never usernames.
- Every query on per-user tables (`library`, `progress`, `history`, `reminders`, `skip_times`, `player_memory`, `sync_queue`, `oauth_tokens`) filters by `req.user.id`. Exceptions, admin-only: `GET /api/users` reads everyone's latest `progress` for the "Watching now" status (Dean, 9 Dec 2026), and `GET /api/admin/users/{id}/watched` reads one person's `progress` for the "Watched" overview in Settings → Users (Dean, 12 Dec 2026).
- SQL always uses `?` placeholders; never build SQL strings from input.
- Store progress in seconds and episode numbers only, never in a provider's own format.
- Player-specific code lives only in `client/src/players/sources/<name>.js` (with Auto's order in `sources/order.js`) and implements the adapter contract in `types.js`. Nothing outside `players/sources/` may reference a player source directly.
- The public GitHub repository names no player sources and no live address (Dean, 10 Dec 2026): `client/src/players/sources/`, `docs/BUILD_PLAN.md` and the plan PDF in `docs/` stay out of git (`.gitignore`), and docs and `.htaccess` files use `example.com`. Keep it that way in commits, comments and docs.
- Check `e.origin` on every postMessage from a player iframe.
- Cache TMDB/AniList responses in `api_cache` with the TTLs from the plan.
- Keep the schema compatible with both MySQL 8 and MariaDB 10.5+.
- The server binds to localhost/LAN only.
- The site stays out of search engines and AI crawlers (robots.txt, robots meta, X-Robots-Tag, user-agent 403s in both `.htaccess` files); keep those in place.

## Not sure?
If the plan and the code disagree, or something in the plan is unclear, stop and ask Dean
before inventing a different approach.
