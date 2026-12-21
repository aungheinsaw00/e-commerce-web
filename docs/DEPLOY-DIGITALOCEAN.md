# DigitalOcean VPS deployment: 333 Car Spare Parts & Accessories

These instructions prepare a release for review. **Do not run the production rollout until the owner approves the development branch `feature/333-membership-pricing`.** No production deployment is performed by these changes.

The trials/preorder/announcement release also requires working email verification and the hourly membership expiry command via the existing scheduler. Review [the feature upgrade guide](TRIALS-PREORDERS-ANNOUNCEMENTS.md) before rollout.

The photo-catalogue release adds private ZIP import and multiple-photo review. Read [FACEBOOK-CATALOGUE-PHOTOS.md](FACEBOOK-CATALOGUE-PHOTOS.md) for source-file handling, preview/apply commands, upload limits, staging checks and verified photo selection. Product photos and the source ZIP must remain outside the public repository and web root.

## Runtime and services

Use Ubuntu 24.04 LTS with Nginx, PHP 8.3 FPM and CLI, MySQL 8, Redis, Supervisor, Composer 2, and Node 22.12+ for the asset build. The app requires PHP extensions `ctype`, `curl`, `dom`, `fileinfo`, `filter`, `hash`, `mbstring`, `openssl`, `pcre`, `pdo`, `pdo_mysql`, `session`, `tokenizer`, `xml`, and Redis (`phpredis`). The photo catalogue importer also requires ZipArchive (`ext-zip`). Use SQLite/PDO SQLite and GD for the isolated automated tests.

On an Ubuntu server with the standard PHP 8.3 packages:

```bash
sudo apt update
sudo apt install nginx mysql-server redis-server supervisor git unzip curl   php8.3-fpm php8.3-cli php8.3-mysql php8.3-sqlite3 php8.3-mbstring   php8.3-xml php8.3-curl php8.3-zip php8.3-gd php8.3-bcmath php8.3-redis   certbot python3-certbot-nginx
```

Install Composer and a maintained Node 22 release using their official installation instructions, then check `php -v`, `composer --version`, and `node -v`. Run `composer check-platform-reqs` against the installed lock file before rollout; do not use `--ignore-platform-reqs`.

Use a non-root deploy user with SSH keys. In the DigitalOcean cloud firewall, allow SSH from the administrator's IP and HTTP/HTTPS publicly. Keep MySQL and Redis bound to loopback, or private networking with source restrictions. Enable Droplet backups and monitoring, plus independent database and upload backups. Configure DNS for the HTTPS domain before requesting a certificate.

## Preserve existing data first

1. Record the current commit, environment configuration, PHP-FPM/Nginx versions, and upload disk configuration. Preserve the existing `APP_KEY`; changing it can invalidate encrypted data and sessions.
2. Back up MySQL with a consistent backup (`mysqldump --single-transaction --routines --triggers` for the application database), and copy the entire existing `storage` tree and any external upload bucket. Store backups outside the web root and test restoring them into staging. Do not print credentials into shell history.
3. Restore a database and upload copy in staging and rehearse this exact migration and private-image conversion. Review existing product values: numeric `base_price` and `price_override` values are retained and treated as **THB**. If they were actually another currency, an administrator must audit and deliberately update them before reopening sales. No automatic currency guess or bulk rewrite is performed.
4. Existing orders keep their stored totals, item prices, and currencies. New orders use MMK snapshots; updating today's exchange rate never recalculates old orders. Monetary analytics use MMK orders and retain original currencies in historical order history.
5. Existing members are not silently granted paid membership. They can sign in and submit a membership transfer proof; the admin verifies it before access is activated.

Never run `migrate:fresh`, `db:wipe`, demo seeders, or `composer run setup` on an existing production database. The setup script is for disposable development environments.

## Release layout

Use `/var/www/333/releases/<release-id>` for code, `/var/www/333/shared/.env` for secrets, `/var/www/333/shared/storage` for persistent uploads/logs, and `/var/www/333/current` for the active code symlink. A release switch must never replace shared storage with an empty directory.

Create the parent directories as the deploy user and allow `www-data` to write **only** shared storage and each release's `bootstrap/cache`. Keep source code read-only to the web worker. Use directory group ownership and `g+rwX` permissions as needed; do not use `chmod 777`.

Copy `.env.digitalocean.example` into shared `.env`, replace every placeholder, set the final HTTPS domain, and restrict access (for example, owner `deploy`, group `www-data`, mode `0640`). For an existing app, transfer the original `APP_KEY`. For a brand new app only, generate a key once with `php artisan key:generate` after linking `.env`. Configure real SMTP and Pusher credentials; the existing notification system continues to use Pusher. Pusher secrets stay server-side; `VITE_*` values are public and must contain only intended public settings.

Use a dedicated MySQL account for this application's database, with the schema privileges necessary for the release migrations. Create the database with `utf8mb4`. Use an audited backup restore for existing data; do not create empty replacement tables over an existing database.

For each new release, fetch the approved commit into its own release directory and link shared files before booting Laravel:

```bash
# Run as deploy user, inside the new release directory.
ln -s /var/www/333/shared/.env .env
# On a new code checkout only: preserve its initial framework storage directories
# in shared storage if they do not already exist, then replace the checkout's
# empty storage directory with a symlink to /var/www/333/shared/storage.
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs
npm ci
npm run build
```

Retain required shared subdirectories: `storage/app/private`, `storage/app/public`, `storage/framework/cache/data`, `storage/framework/sessions`, `storage/framework/views`, and `storage/logs`. Preserve all old uploads when initializing these directories. Build assets only after setting public `VITE_*` values. Alternatively, build assets in CI and ship `public/build` with the release. Never expose the repository root through Nginx; use `public` only.

## Web server, HTTPS, workers, and scheduler

Adapt [the Nginx example](../deploy/digitalocean/nginx.conf) to the domain and PHP-FPM socket, install it in `/etc/nginx/sites-available`, and enable it in `sites-enabled`. Validate with `sudo nginx -t` before reloading Nginx. Obtain a certificate with `sudo certbot --nginx -d parts.example.com`, replacing the example domain, enable the HTTP-to-HTTPS redirect, and verify certificate renewal with `sudo certbot renew --dry-run`.

The Nginx rule blocking `/storage/products/` is required defense in depth for previously public product images. Keep it before any generic static asset handling and retain it after release rollback. If old product files used other public path prefixes, block those prefixes too. Do not cache authenticated HTML or `/product-media/` responses at Nginx, Cloudflare, or another CDN; product-image responses require session authorization on every request.

Install [the Supervisor example](../deploy/digitalocean/supervisor.conf) as `/etc/supervisor/conf.d/333-worker.conf`, then use `sudo supervisorctl reread`, `sudo supervisorctl update`, and `sudo supervisorctl status`. The worker uses Redis and the shared log directory. Its 60-second timeout is below this repository's 90-second Redis retry interval. If you change those values, keep worker timeout lower than retry interval to prevent concurrent retry processing.

Install a cron entry for the web worker user:

```cron
* * * * * cd /var/www/333/current && /usr/bin/php artisan schedule:run >> /var/www/333/shared/storage/logs/scheduler.log 2>&1
```

Membership expiration is checked on each protected request. It does not depend on cron or a background task. The scheduler retains the existing notification cleanup jobs.

## Approved production rollout

Do this only after approval, successful staging checks, and a verified backup:

1. Put the current application into maintenance mode (`php artisan down`). Pause workers that can write orders/payments and wait for in-flight jobs to finish. Install/verify the Nginx public product-path deny rule before private-image conversion; maintenance mode alone does not block public static files.
2. In the prepared release, clear obsolete configuration (`php artisan optimize:clear`), then run `php artisan migrate --force`. Migrations add membership/rate/snapshot tables and fields without deleting existing product/order records. The exchange rate starts at **1 THB = 160 MMK**.
3. Inspect a dry run, then move legacy product images behind authorization:

   ```bash
   php artisan products:privatize-images --source-disk=public --dry-run
   php artisan products:privatize-images --source-disk=public
   ```

   The command copies and verifies referenced product files and legacy files under `products/` to the private disk before removing public originals and can be resumed. Resolve every reported failure before reopening. For a configured S3/custom legacy disk, use its configured source disk name instead; keep the original credentials available until conversion succeeds. Configure that bucket's product objects as private and purge old public/CDN copies. Review unreferenced legacy product files and custom public path prefixes as well. Files already downloaded by users cannot be recalled. Do not create a public symlink to `storage/app/private`.
4. `php artisan storage:link` may remain for public branding/category assets only. Product images and membership proof files are served by authorized controllers from private storage. Verify the deployed server denies direct old product URLs regardless of login.
5. Build caches with `php artisan config:cache`, `php artisan route:cache`, and `php artisan view:cache`. Check `php artisan migrate:status` and `php artisan route:list`.
6. Atomically update `/var/www/333/current` to the approved prepared release. Reload PHP-FPM to refresh OPcache, restart workers (`php artisan queue:restart` and verify Supervisor restarts them), then run the smoke checks below before `php artisan up`. Keep maintenance enabled if a data or authorization check fails.
7. Confirm the owner/admin account is valid, active, and has `role=admin`. Use the existing trusted admin account. Do not seed the documented demo admin/password in production. An admin verifies membership transfers through **Memberships & Payments**, manages inventory in **Inventory**, and updates the global rate in **Exchange Rate**.

For an initial deployment with no active current symlink, keep access restricted at the firewall/web-server layer until the release, TLS, data migration, and smoke checks are complete.

## Verification before reopening sales

Use separate guest, inactive/expired, active-member, and admin sessions on staging, then repeat essential checks on the approved VPS:

- `/up` returns 200 and HTTPS/cookies work; SMTP password reset and email verification work.
- Guests see product names and descriptions without photo URLs, prices, discount amounts, cart, or order-history controls. Price filters cannot infer hidden prices.
- Pending/unpaid/expired memberships cannot retrieve product images directly or reach cart/checkout/orders. Account and membership payment screens remain available for renewal.
- Submit a **5,000 MMK** membership proof; admin can review/reject it or approve **six calendar months**. Repeated approval does not add another term. Renewal extends an unexpired membership without losing remaining days.
- Active members see converted MMK prices and can add stock to cart, check out, submit order payment, and view only their own orders.
- Change **160** to another rate in admin; new catalog/cart prices update. An order created before the change retains its stored rate, currency, totals, and line prices after confirmation.
- Admin product create/edit prices are labeled THB. Inventory adjustments respect reservations and produce audit movements. Existing orders, payments, refunds, categories, and notifications remain functional.
- Direct old static product paths return 404; authenticated images return `Cache-Control: private, no-store`; membership proofs are never publicly accessible.
- Supervisor reports the worker running, queues drain, scheduler runs, logs have no new exceptions, and database/upload backups can be restored.

Automated tests must run against a disposable database before deployment, never production. Run `php artisan test` with `APP_ENV=testing`, SQLite in memory, and the configured test drivers; `phpunit.xml` provides the isolated test configuration. Build frontend assets with `npm run build`.

## Rollback and operations

Keep the previous release, database backup, and storage backup. If a release fails, keep maintenance mode and static image blocks active while investigating; prefer a fix-forward release for the initial membership rollout. Subsequent rollbacks should target a previously tested membership-aware release. Do not run `migrate:rollback` automatically: dropping snapshot/membership columns would discard new business data. Restoring a database backup loses intervening orders/payments, so reconcile those records before any restore. Restoring formerly public images must not make them publicly readable again.

Monitor disk space, PHP/Nginx errors, queue failures (`php artisan queue:failed`), backup completion, membership verification backlog, and exchange-rate changes. Back up both MySQL and `shared/storage/app/private`; private local image/proof storage must persist across every release. Test restore and TLS renewal periodically.

## Official references

- [Laravel 12 deployment and Nginx guidance](https://laravel.com/php/docs/12.x/deployment)
- [Laravel queue worker configuration](https://laravel.com/docs/12.x/queues#supervisor-configuration)
- [Laravel task scheduling](https://laravel.com/docs/12.x/scheduling#running-the-scheduler)
- [DigitalOcean production-ready Droplet setup](https://docs.digitalocean.com/products/droplets/getting-started/recommended-droplet-setup/)
- [DigitalOcean firewall quickstart](https://docs.digitalocean.com/products/networking/firewalls/getting-started/quickstart/)
- [DigitalOcean backup setup](https://docs.digitalocean.com/products/backups/getting-started/quickstart/)
