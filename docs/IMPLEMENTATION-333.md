# 333 implementation summary

The December 21 extension adds verified-customer trials, availability/ETA, preorders, shipment tracking and announcements. See [the current feature and upgrade guide](TRIALS-PREORDERS-ANNOUNCEMENTS.md); the original membership implementation below describes the December 18 baseline.

Development branch: `feature/333-membership-pricing`. No production deployment, application-database migration, or production image conversion has been performed. Existing working-tree data and application secrets were left intact.

## Delivered behavior

| Interface | Behavior |
| --- | --- |
| Guest / unpaid / expired | Browse product names and descriptions; product photos, prices, discounts, and shopping actions are withheld. Price-range probing is ignored. |
| Active member | Authorized product photos, converted MMK prices, cart, transfer checkout, payment-proof submission, and personal order history. |
| Admin | Existing catalog/category/order/payment/refund/user functionality retained; membership payment review and suspension/reactivation, stock adjustments, global exchange rate, and working analytics page added. |

The blue-and-white storefront, navigation, auth layouts, and admin interfaces use the 333 Car Spare Parts & Accessories branding. Mobile navigation includes the membership workflow.

## Membership

- The server fixes the fee at **5,000 MMK** and the term at **six calendar months**. Posted fee/expiry values cannot activate an account.
- A signed-in customer submits a bank/mobile transfer reference and receipt using existing active payment methods. Receipts are stored privately and only admins can download them.
- Submission remains pending until an active admin manually approves or rejects it. Review records include reviewer, timestamp, notes, and the granted period.
- Approval locks the member and payment records and is idempotent. Renewals start at the existing future expiry; otherwise they start when approved. Calendar-month arithmetic avoids overflow at month ends.
- `User::hasActiveMembership()` checks account activity and expiry at request time. `active_member` middleware protects cart, checkout, order history/detail/payment, and refund requests. Renewal and profile pages remain reachable when expired. Admin suspension immediately removes protected catalog/shopping access.
- Checkout independently rechecks membership and cart ownership inside a transaction, so calling the service cannot bypass the HTTP middleware.
- Existing users receive a null expiry and are not silently granted a paid membership. Account deletion with order or membership-payment history returns a validation error so financial records are retained.

## THB pricing and historical orders

- Existing `products.base_price` and `product_variants.price_override` columns retain their numeric values and now represent THB. No currency conversion or guessed rewrite is applied to stored legacy catalog numbers. **Audit actual THB values on staging before approval.**
- A migration creates the single global `THB_MMK` rate at **160.0000**. Only active admins can update it; positive rates with up to four decimal places are accepted.
- The existing Laravel decimal-math dependency performs conversion with half-up rounding to two decimal places. Fixed catalog discounts are THB and use the same conversion rate; percentage discounts retain their percentage.
- Each new order uses MMK, stores `exchange_rate_snapshot`, and stores each variant's `unit_price_thb_snapshot` alongside converted unit/final prices and totals. Checkout locks the current rate. Even pending orders retain their quoted prices; payment confirmation never recalculates them.
- Legacy orders retain their original stored currency, names/SKUs, amounts, payments, and null new snapshot fields. History labels use the stored currency. MMK financial reports exclude other currencies, and history totals are grouped by currency.
- Monetary database columns are widened for MMK amounts on MySQL. SQLite avoids unnecessary decimal table rebuilds that could cascade-delete child rows. Rollback retains widened money precision. Legacy rollback index ordering was corrected; original migration `up()` behavior is unchanged.

## Backend image and price protection

- Public catalog queries omit raw product price/image fields and variant price overrides for unauthorized users. Model serialization also hides those fields. Product-list caching is removed so protected data is not shared between guest/member requests; public category caching remains.
- Product images are uploaded to the private disk, regardless of legacy public-disk configuration. `/product-media/{product}/{index?}` requires a session and a product policy check for active membership or an active admin, then validates the stored path and MIME type. Archived product images remain accessible to admins only.
- Sensitive responses use private/no-store headers. Generic temporary-URL serving for the local private root is disabled.
- `products:privatize-images --source-disk=public [--dry-run]` safely migrates referenced and orphaned files under `products/` to private storage. It checks SHA-256 before removing the public original, preserves conflicting originals, reports missing/nonstandard paths, and can resume without database rewrites.
- Apache/custom PHP-router rules and the supplied Nginx config block legacy public product URLs. External public buckets, custom prefixes, and CDN copies must also be blocked/purged during the approved rollout. Previously downloaded images cannot be recalled.
- Receipt hashes are checked across both membership and order payments to reject reused proof files.

## Inventory and preserved workflows

`/admin/inventory` lists per-variant stock/reservations and records signed stock adjustments through the existing inventory service. The adjustment transaction locks the stock row and prevents reductions below reserved quantity. Existing order stock reservation/deduction, payment verification, refunds, coupons, notifications, authentication, and profile workflows remain covered by regression tests.

## Code map

| Area | Main implementation |
| --- | --- |
| Database | `2026_12_18_000001_add_memberships.php`, `2026_12_18_000002_add_exchange_rates_and_order_price_snapshots.php` |
| Membership | `MembershipService`, member/admin `MembershipController`, `MembershipPayment`, `User`, `EnsureActiveMembership` |
| Catalog protection | `CatalogQuery`, `ProductController`, `HomeController`, `ProductImageController`, `ProductPolicy`, `PrivateStoreResponse` |
| Pricing / orders | `ExchangeRate`, `PricingService`, admin `ExchangeRateController`, `CartService`, `OrderService`, `Order` / `OrderItem` snapshots |
| Inventory | Admin `InventoryController` and existing `InventoryService` / movement records |
| Routes | `routes/web.php`, `routes/membership.php`, `routes/pricing.php` |
| Interfaces | Existing Blade storefront/cart/order/auth/admin views plus membership, exchange-rate, inventory, and analytics pages |
| New tests | `MembershipTest`, `MembershipPricingTest`, `CatalogSecurityTest`, `PrivateProductImagesTest`, `AdminInventoryTest`, `MemberShoppingFlowTest`, `PricingMigrationPreservationTest` |

## Validation

Final verification:

- **165 tests passed, 526 assertions on SQLite in memory.**
- **165 tests passed, 526 assertions on a separate disposable MySQL 8.4 database.**
- Production Vite build passed.
- Blade compilation and production route-cache compilation passed; the local route cache was cleared afterward.
- Composer platform requirements and formatting/diff checks passed.

Tests use isolated databases; the existing application database is never used. `phpunit.xml` now selects SQLite in memory by default. Run the default suite with `./vendor/bin/sail test` and build assets with `./vendor/bin/sail npm run build`. Testing MySQL requires an explicitly configured disposable database; never point the test suite at application or production data.

The integration test walks through real HTTP routes from unpaid membership submission through admin approval, catalog/cart, checkout instructions, order creation, order receipt upload, admin confirmation, inventory deduction, history, and a rate change without historical repricing. Other tests cover expired/disabled access, guest HTML/data redaction, protected image URLs, invalid rates, duplicate/idempotent membership reviews, cart ownership, snapshot preservation, legacy migration data, private-image migration failures, and existing commerce functionality.

## Deployment handoff

Read [DigitalOcean deployment instructions](DEPLOY-DIGITALOCEAN.md) before rollout. The repository includes `.env.digitalocean.example`, `deploy/digitalocean/nginx.conf`, and `deploy/digitalocean/supervisor.conf`.

1. Restore a verified database/upload backup into staging and audit legacy THB catalog amounts.
2. Rehearse `php artisan migrate`, private-image conversion, HTTPS, Redis workers/scheduler, and the guest/member/admin smoke checks.
3. Review this branch and obtain the owner's production approval.
4. Follow the guide's maintenance, backup, migration, private-image protection, release switch, cache, queue, and verification sequence.

Do not run `migrate:fresh`, demo seeders, or `composer run setup` on an existing database. Keep the existing `APP_KEY` and persistent private storage. Database rollback is not an automatic release rollback; preserve snapshot/payment/membership records and reconcile intervening orders before any backup restoration.
