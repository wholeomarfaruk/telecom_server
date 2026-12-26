# Putting it on the live server

## Before you start

- PHP 8.2 or newer, MySQL, Composer, and https on the domain.
- The web root is the `public` folder.
- `public/build` (the finished CSS / JS) comes with git, so the server doesn't need Node. After changing CSS, JS or
  Blade files run `npm run build` on your PC and commit it.
- Never upload `public/hot` or your local `.env`.

## A. Update a running server

Do steps 3 to 6 together. The new code needs the new tables: until `migrate` has run, nobody can open the site.

```bash
# 1. Database backup (keep it outside the project folder)
mysqldump -u DB_USER -p DB_NAME > ~/telecom-$(date +%F-%H%M).sql

# 2. Close the site for a moment
php artisan down

# 3. New code
git pull origin main

# 4. Packages
composer install --no-dev --optimize-autoloader

# 5. New tables and permissions
php artisan migrate --force

# 6. Refresh caches, restart what keeps running
php artisan optimize:clear
php artisan optimize
php artisan queue:restart
php artisan reverb:restart      # only with BROADCAST_CONNECTION=reverb

# 7. Open the site
php artisan up
```

No full `db:seed` is needed for an update. For new starter items in the Library only (your own edits stay):
`php artisan db:seed --class=LibrarySeeder --force`.

## B. A new server

```bash
git clone <repository> telecom && cd telecom
composer install --no-dev --optimize-autoloader
cp .env.example .env            # then fill it in, see below
php artisan key:generate
php artisan migrate --force
php artisan db:seed --force     # shows the first login's password once: write it down
php artisan storage:link
php artisan optimize
```

`storage` and `bootstrap/cache` must be writable by the web server.

Sign in at `/admin/login` straight away. The first browser a superadmin signs in with is approved by itself;
every other device then has to be approved by you (Devices → Access Requests).

## .env on the live server

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.com
LOG_LEVEL=warning
SESSION_SECURE_COOKIE=true

DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=...
DB_USERNAME=...
DB_PASSWORD=...

SUPERADMIN_EMAIL=you@your-domain.com   # new server only

BROADCAST_CONNECTION=reverb            # or pusher, on hosting without Reverb
AGENT_SERVER_URL=https://your-domain.com
AGENT_SOCKET_URL=wss://your-domain.com # leave empty with pusher
```

Never change `APP_KEY` on a running server: saved PINs and other encrypted data could not be read any more.
After changing `.env` run `php artisan optimize`.

## What must keep running

**Cron (needed).** It sends waiting requests to the phones, runs queued jobs and cleans up:

```
* * * * * cd /path/to/telecom && php artisan schedule:run >> /dev/null 2>&1
```

**Reverb (only with `BROADCAST_CONNECTION=reverb`).** Keep it alive with Supervisor:

```ini
[program:telecom-reverb]
command=php /path/to/telecom/artisan reverb:start --host=127.0.0.1 --port=8080
user=www-data
autostart=true
autorestart=true
stopwaitsecs=10
```

and let nginx pass the phones' socket on:

```nginx
location /app {
    proxy_pass http://127.0.0.1:8080;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "Upgrade";
    proxy_set_header Host $host;
    proxy_read_timeout 120s;
}
```

## Check after it is up

1. `/up` opens.
2. You can sign in and the POS opens.
3. Phones show online (Agents).
4. One small request goes through and its SMS is matched.

## If something goes wrong

- Every device is blocked: `php artisan devices:approve` lists who is waiting, `php artisan devices:approve 12` lets #12 in.
- An error page: `storage/logs/laravel.log`.
- Go back: check out the commit from before, load the backup from step 1, then `php artisan optimize`.
