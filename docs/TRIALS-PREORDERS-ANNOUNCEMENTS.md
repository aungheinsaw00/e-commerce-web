# 333 trials, availability, preorders, and announcements

Implemented on `feature/333-membership-pricing`. Production deployment remains subject to owner approval. Existing private image delivery, THB-to-MMK conversion and historical monetary snapshots remain in place.

## New verified-customer trial

New registrations become eligible for one 30-day trial. Access begins when the customer follows a valid email-verification link, rather than at registration. Existing accounts are not silently backfilled into a trial. Trial members receive the same private-photo, pricing, cart, checkout, preorder and history permissions as paid members. Expiry is checked on every request and does not depend on cron.

A locked user row and persistent claim ledger prevent repeat claims for an account and deletion/re-registration with the same normalized email address. The ledger stores an email digest rather than a second copy of the address. Retain the ledger during backups and migration; deleting it would remove the duplicate-claim history. Distinct verified email identities are not proof of a distinct real-world person.

After expiry, membership can be purchased through the existing manual-verification flow: 5,000 MMK for six calendar months. Early purchase extends access from the latest current trial/paid expiry, retaining unused time. Existing paid expiry dates and approved payment records are not rewritten by the migrations.

Membership information appears at `/membership` and `/dashboard`. Verification must use working mail delivery. For local `MAIL_MAILER=log`, the signed verification email is written to `storage/logs/laravel.log`; production must use a working SMTP provider. Do not activate trials by editing database timestamps.

## Expiry notifications

`php artisan memberships:notify-expiring` creates in-app reminders in the seven-day window, the final day, and at expiry. The scheduler runs it hourly with overlap protection. A ledger deduplicates each stage for each effective access period, including after notification cleanup. Renewing into a new period allows a fresh reminder cycle. Messages point to the existing membership renewal screen. These reminders use the existing in-app/broadcast notification system, not a new email campaign.

For local development, run `./vendor/bin/sail artisan schedule:work` in a separate WSL terminal when you want scheduled reminders to run automatically. Membership expiry restrictions still work without that process. To run a single reminder check manually on a development dataset, use `./vendor/bin/sail artisan memberships:notify-expiring`.

Retain the existing VPS scheduler entry:

```cron
* * * * * cd /var/www/333/current && /usr/bin/php artisan schedule:run >> /var/www/333/shared/storage/logs/scheduler.log 2>&1
```

## Product availability and ETA

Admin product create/edit supports In Stock, Preorder, Special Order, Coming Soon, and Out of Stock. Leaving availability automatic retains inventory-derived behavior for existing products. In Stock always requires real available inventory; an explicit label cannot override insufficient stock. Preorder and Special Order accept advance orders from active trial or paid members. Coming Soon and Out of Stock block purchase through both cart and checkout checks.

Admins can provide a minimum/maximum delivery-day range or an expected arrival date. Days are calendar-day estimates. Both ends of a range are validated, and the maximum cannot be less than the minimum. An explicit date takes display priority. Unchanged old dates can be retained for recordkeeping; public product cards label overdue arrival estimates as awaiting an update. Availability and ETA are public metadata; product photos and prices remain protected.

Each new order line records availability, preorder status and ETA snapshots alongside the existing price/rate snapshots. Later product, rate or ETA edits do not rewrite an existing order's quoted values. Legacy lines receive null estimate fields and `is_preorder=false`; old product/order amounts are preserved.

## Preorder fulfillment and tracking

Preorders use the existing cart, payment selection, transfer-proof upload and admin payment verification. They do not reserve or deduct physical stock at checkout or payment verification. Mixed orders continue to reserve and deduct only their normal in-stock lines.

After payment is confirmed:

1. Receive the incoming quantities through **Admin > Inventory**, with the existing adjustment note.
2. Open the order and use **Allocate preorder stock**. The allocation transaction must have enough available inventory for every outstanding preorder line. It preserves stock reserved by other orders, rolls back partial allocations, and is repeat-safe.
3. Enter the carrier, tracking number, optional HTTPS carrier link, and optional estimated delivery date in **Preorders & shipment**, then dispatch the shipment.
4. Mark delivered when complete. Members see their own preorder progress and shipment tracking in `/dashboard` and their order detail page.

Shipping is blocked until preorder stock is allocated and the order is confirmed paid. Existing admin status-update routes enforce the same allocation guard. Every path to paid status now commits normal stock consistently. Payment verification and cancellation serialize on the order lock; a cancelled order cannot become a verified payment through a stale check.

For new lines with recorded stock deductions, cancelling before shipment restores stock once. Unallocated preorders do not release another order's reservations. Historical paid lines without new deduction markers are not assigned guessed stock movements. Existing order/payment status history remains available.

The dashboard is available to authenticated customers for membership information and targeted announcements. Protected order amounts, preorder details and shipment tracking are loaded only with active membership access. Guests, other customers and expired accounts cannot use the dashboard to bypass order authorization. Admins retain their separate dashboard.

## Announcements

**Admin > Announcements** supports create, edit, schedule, publish/unpublish, and delete. Records include title, plain-text description, start time, optional expiry, audience, and creator/updater IDs. Forms display the application timezone. Start is inclusive; expiry is exclusive. Messages may be open-ended.

Audiences: everyone, guests, signed-in customers, all active members, current trial members, or current paid members. Audience selection and dates are checked in the database query on every homepage/dashboard request. Descriptions are escaped and preserve line breaks. A built-in 30-day trial promotion also appears on the homepage and member dashboard independently of admin announcements.

## Local upgrade and deployment handoff

Back up the existing database/uploads before the upgrade. The four `2026_12_21_*` migrations add trial/notice ledgers, nullable product availability/ETA fields, order-line fulfillment snapshots, shipments, and announcements. They do not repopulate or replace the catalog, activate old accounts, or reprice old orders.

```bash
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan optimize:clear
./vendor/bin/sail npm run build
./vendor/bin/sail test
```

Never run `migrate:fresh`, reset the database, or demo seed an existing site. For the approved VPS rollout, follow [DigitalOcean deployment instructions](DEPLOY-DIGITALOCEAN.md), verify SMTP and scheduler operation, and keep persistent private storage. Do not automatically roll back or remove claim/notice/order snapshot tables after customer activity; that would discard business or duplicate-claim history.

## Validation

Final results:

- **233 tests passed with 1,003 assertions on SQLite in memory.**
- **233 tests passed with 1,003 assertions on a separate disposable MySQL 8.4 database.**
- Production Vite build, Blade compilation, route-cache compilation, PHP 8.3 syntax, and whitespace checks passed. The local route cache was cleared after the compilation check.
- The scheduler lists the hourly `memberships:notify-expiring` command and the original notification cleanup job.
- Backed up the local database and applied all four new migrations. Original values in 22 business tables, including 1,972 products and the existing order/payment records, were verified unchanged. Existing accounts received no retroactive trials; no live notifications or announcements were sent/created during verification.
- Local homepage, customer dashboard, admin announcement list, and admin availability form returned HTTP 200. The trial promotion is visible on the homepage.

Production has not been deployed or migrated. Tests cover signed verification, exact expiry, duplicate claims, renewal, notice deduplication, public/private data boundaries, statuses and ETA validation, stockless/mixed preorders, allocation rollback, other orders' reservations, manual paid transitions, cancellation/payment ordering, snapshot preservation, tracking ownership, shipment validation, and announcement permissions/audience/date boundaries.
