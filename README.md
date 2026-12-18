# Watchtower

Personal, self-hosted watch library. See `CLAUDE.md`.

- `client/` — React + Vite + Tailwind, built to static files
- `server/` — plain PHP 8.1+ API (needs `pdo_mysql`, `curl`, argon2 support in `password_hash`)

Node is only used on your own PC, to run Vite and build the client. The server needs PHP + MySQL only.

## Local development (WAMP)
1. In phpMyAdmin, run the setup SQL at the top of `server/db/schema.sql`
   (creates `watch_library` and a `watchtower` user with rights on it only).
2. Fill in `DB_PASSWORD`, `DB_PORT` (3306 = MySQL, 3307 = MariaDB in WAMP) and
   `TMDB_READ_TOKEN` in `.env` (template: `.env.example`).
3. `npm install`
4. `npm run migrate`
5. `npm run user:create -- --username dean --name "Dean" --admin`
6. `npm run dev`, then open http://127.0.0.1:5173
   To use it from a phone on the same Wi-Fi, run `npm run dev:lan` instead and open `http://<this PC's IP>:5173` (PHP stays on 127.0.0.1 behind Vite's proxy; keep `SESSION_SECURE=false` for plain http).

`npm run dev` runs Vite on :5173 and PHP's built-in server on :4000 (with the newest WAMP PHP,
or `PHP_BIN` from `.env`); Vite proxies `/api` to PHP.

### Tests
`npm test` checks the parts that can damage someone's watch history: progress, next episode,
Up next, skip times and sync. Run it before every update. MySQL has to be running; it uses its own
database (`watch_library_test`, rebuilt on every run) and fake services, so your own data and
accounts are never touched. The database user needs rights on that database too. One part only:
`npm run test:server -- trakt`. Tests live in `tests/` and are not uploaded.

## Deploying to shared hosting (e.g. Hostinger)
Layout used here: the subdomain **watchtower.example.com** served from `public_html/watchtower/`,
with nothing on the main domain.

```
/home/USER/domains/example.com/   (Hostinger: one folder per domain)
  watchtower-private/      outside every web root
    .env                   secrets
    backups/               weekly backups (created by the sync job)
  public_html/             example.com: blocked (deploy/main-domain/)
    .htaccess  robots.txt
    watchtower/            watchtower.example.com: contents of client/dist/
      api/                 the server/ folder
```

1. `npm run build` on your PC.
2. In hPanel, create the subdomain `watchtower` with the folder `public_html/watchtower`, and turn on SSL for it.
3. Upload the contents of `client/dist/` to `public_html/watchtower/` (includes `.htaccess` and `robots.txt`).
4. Upload the `server/` folder as `public_html/watchtower/api/` (its `.htaccess` only exposes `index.php`).
5. Upload `deploy/main-domain/.htaccess` and `robots.txt` to `public_html/`: example.com then answers
   every request with a 404 and is never indexed. Other subdomains in `public_html/` (e.g. `invoices/`) are not affected. Both Watchtower `.htaccess` files also refuse
   example.com/watchtower/, so the app only answers on its subdomain (they recognise the main domain by
   its shape, name.tld or www.name.tld, so no domain is written in them).
6. Create `watchtower-private/.env` (from `.env.example`) in the folder that holds `public_html/`
   (on Hostinger `/home/USER/domains/example.com/`), **not** inside `public_html/`. Set:
   `APP_URL=https://watchtower.example.com`, `SESSION_SECURE=true`, the host's DB credentials,
   and the API keys.
7. Create the database in hPanel, then either run `php bin/migrate.php` and
   `php bin/create-user.php --username dean --name "Dean" --admin` over SSH from `public_html/watchtower/api/`,
   or import `db/migrations/*.sql` in order through phpMyAdmin (user creation then needs SSH).
8. Sync (AniList/Trakt/MyAnimeList): register `https://watchtower.example.com/auth/anilist/callback`,
   `https://watchtower.example.com/auth/trakt/callback` and `https://watchtower.example.com/auth/mal/callback`
   with them, run the migrations (MyAnimeList needs `012_mal.sql`), and add a cron job in hPanel
   that runs every minute:
   `php /home/USER/domains/example.com/public_html/watchtower/api/bin/sync.php`
   The same job writes a weekly database backup to a `backups/` folder next to `.env`
   (8 kept). Download one now and then: a backup on the same server won't survive losing it.
9. Make `public_html/watchtower/api/storage/` writable by PHP (profile pictures go there).
10. Optional, recommended: invisible reCAPTCHA v3 on sign-in. Create a **v3** key at
   google.com/recaptcha/admin for `watchtower.example.com` and put `RECAPTCHA_SITE_KEY` and
   `RECAPTCHA_SECRET` in `.env`. Leave them empty to keep it off.

Locked out? 5 failed sign-ins block that network for 12 hours, and 5 wrong PINs lock that PIN
for 12 hours (the password still works). `npm run unlock` (or `php bin/unlock.php` over SSH)
clears both.

The site is kept out of search engines and AI crawlers: `robots.txt`, a robots meta tag, an
`X-Robots-Tag` header, and a 403 for known AI crawler user agents in both `.htaccess` files.
