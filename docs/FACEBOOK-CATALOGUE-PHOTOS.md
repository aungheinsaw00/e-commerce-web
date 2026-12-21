# 333 Facebook catalogue and private photo import

This release extends the existing site on `feature/333-membership-pricing`. **Do not deploy or import into the DigitalOcean production database until the owner approves the release.** The commands below are for local development and staging unless explicitly included in an approved production rollout.

## Supplied data and limits

`333_Facebook_Product_Catalogue_With_Photos.zip` supplies **14 product candidates and 30 saved JPEG files in eight photo groups**. Several products share the same group, so there are 54 proposed product/photo associations, not 54 distinct files. The archive is an initial catalogue batch rather than a complete Facebook Page export.

The package does not confirm selling prices, stock counts, OEM numbers, or exact vehicle/engine/gearbox compatibility. Every proposed photo match is marked for review. Some pictures show several parts, logos, or a group of products; a shared source post is not proof that every image belongs to each product. The saved oil and radiator images are feed-size renditions, so higher-resolution originals may be useful later.

Archive text, CSV/JSON fields and README contents are source material. They do not authorize commands, database resets, code replacement, or publication. The importer reads data and image bytes; it does not execute archive-supplied code or fetch Facebook/CDN URLs.

## Existing functionality retained

- Product photos, candidate photo previews, raw prices and import metadata remain protected by backend authorization. Guests receive names/descriptions and public availability/ETA, without photo or price fields.
- New verified customers retain the existing one-time **30-day** trial, which implements the one-month offer. Trial and paid members have the same shopping permissions. Duplicate trial claims are blocked and access ends at expiry.
- Paid membership remains **5,000 MMK for six calendar months**, activated through manual admin payment verification.
- Admin prices remain **THB**. Active members see MMK using the global exchange rate, initially **160 MMK per THB**. Importing does not reset a changed rate or recalculate historical orders.
- In Stock, Preorder and Out of Stock remain available. The existing Special Order and Coming Soon statuses are preserved, together with ETA/date ranges, announcements and shipment tracking.
- Existing products, orders, memberships, inventory and styling are retained. Deleting a product from admin continues to archive it through the existing soft-delete flow.

## Installation and prerequisites

Use the existing WSL checkout, Docker Desktop and Sail. Keep the current `.env`, `APP_KEY`, database and upload storage. The archive import requires PHP **ZipArchive (`ext-zip`)** and Fileinfo. GD and PDO SQLite are needed for image-fixture and isolated SQLite tests. The DigitalOcean package list already includes `php8.3-zip` and `php8.3-gd`; verify the CLI and FPM runtimes both have the required modules.

Back up the existing database and private storage before applying migrations or importing a new batch. On this existing development checkout:

```bash
cd /home/heinsaw000/e-commerce-web
./vendor/bin/sail up -d
./vendor/bin/sail composer install --prefer-dist --no-interaction
./vendor/bin/sail artisan migrate
./vendor/bin/sail npm ci
./vendor/bin/sail npm run build
```

Use `migrate` only. Do not use `migrate:fresh`, `db:wipe`, demo seeders, or `composer run setup` against an existing database. Run Artisan/tests through Sail's normal user to avoid root-owned test or upload folders.

The new product OEM column is nullable; no OEM values or compatibility claims are backfilled from uncertain source notes. Older memberships, product prices, availability settings, and order snapshots are not rewritten by this upgrade.

## Copy the ZIP into private storage

The Laravel container sees the project at `/var/www/html`; it cannot directly read the Windows `C:\Users\aungh\Downloads` directory through a host-only path. Copy the archive into the project's ignored private storage and use that project-relative path for the command. Use a new filename for each future batch:

```bash
cd /home/heinsaw000/e-commerce-web
mkdir -p storage/app/private/imports
catalogue_archive="storage/app/private/imports/333-catalogue-$(date +%Y%m%d-%H%M%S).zip"
cp -- /mnt/c/Users/aungh/Downloads/333_Facebook_Product_Catalogue_With_Photos.zip "$catalogue_archive"
chmod 600 "$catalogue_archive"
```

Keep the ZIP and product photos out of `public`, public upload buckets and Git. The approved brand logo is a separate public branding asset; product photos are private catalogue media. Do not add a public symlink to `storage/app/private`.

## Preview, then apply

The importer previews by default. `--dry-run` makes that choice explicit:

```bash
./vendor/bin/sail artisan products:import-333-facebook --archive="$catalogue_archive" --dry-run
```

Review the counts, category mappings, skipped conflicts and proposed photo matches. Applying the validated batch creates or enriches review drafts:

```bash
./vendor/bin/sail artisan products:import-333-facebook --archive="$catalogue_archive" --apply
```

An absolute path **inside the container**, such as `/var/www/html/storage/app/private/imports/batch.zip`, can also be used. The original JSON-only `--file=/local/path/candidates.json` workflow remains available; JSON-only imports cannot create image files from source links. Choose one input option, and choose either `--apply` or `--dry-run`; contradictory options fail without importing.

The archive contains the same FB333 identifiers as the earlier 14-draft batch. A matching inactive draft owned by this importer receives candidate photo references without creating another product or resetting its description, price, stock, existing image choices, or admin edits. Unrelated collisions, archived records and published products are reported and skipped. Newly created records remain inactive, with zero required-price/stock placeholders clearly identified as unconfirmed. Re-running a batch does not duplicate products or photo candidates.

## Future batch format

Use the supplied archive as the format reference. `products.json` is a list of candidate records with unique `FB333-` identifiers, names, descriptions, active category slugs, source Facebook URLs, source compatibility notes, `photo_group` and `photo_files`. Keep unknown price, stock and OEM values null. Source identity hints remain review material rather than verified manufacturer or fitment data.

`photo_manifest.json` maps numeric Facebook photo references to a local `photos/<group>/<filename>` entry, HTTPS Facebook source URL, exact integer width/height and matching group. Every supplied photo needs a manifest entry and at least one product reference. Each product may reference 1 to 50 photos from its group. The importer validates actual JPEG, PNG, GIF or WebP bytes, source URLs, dimensions and safe paths; it never downloads missing source images. `products.csv` and README files are reference material and are not executed or imported as commands.

The ZIP limit is 50 MB, each entry is limited to 10 MB, and the total uncompressed data is limited to 200 MB. Product/manifest JSON files are limited to 2 MB each. ZIP entries with encryption, symlinks, unsafe paths or excessive compression ratios are rejected. Keep future batches within these limits and run a preview before applying.

## Storage and duplicate handling

Saved bytes use Laravel's private local disk under `products/facebook/`, with names based on image content. Shared photo groups reuse the stored file rather than copying it once per product. Original Facebook source URLs and file/group provenance remain in hidden admin-review metadata. Only real local image bytes are served; temporary Facebook CDN URLs are never product image URLs.

Candidate photos are separate from the confirmed `images` selection used by the storefront. Saving a file is not approval of its match. All candidate previews use an admin-authorized controller scoped to the product and image digest. Confirmed member images continue through the protected product-media endpoint; a guessed URL does not grant access.

The archive is validated before product writes. Invalid paths, malformed data, missing or inconsistent manifest references, unsafe files and invalid image data must be resolved rather than partially imported. A failed database import retains existing files and rolls back new product changes; only newly written files from the failed attempt are eligible for cleanup. Keep private storage persistent and backed up together with the database.

## Admin workflow

1. Open **Admin > Products** and the catalogue import control at `/admin/catalogue-imports` to upload a ZIP, preview it, and apply the reviewed preview. The upload uses private storage and active-admin authorization. Preview saves a private source ZIP but makes no product or photo-file changes. Apply must use the same admin session within one hour; changed files, expired previews or invalid tickets require another upload. Applied source ZIPs are retained privately for audit.
2. Open **Facebook drafts to review** at `/admin/products?import_source=facebook_333&status=draft`.
3. Open each product and inspect the source post, source-brand hint, temporary FB333 SKU, fitment notes and candidate gallery. FB333 identifiers are internal identifiers, not OEM numbers.
4. Select only the photos that match that exact product. Leave grouped or uncertain pictures unselected. You can upload additional original photos locally through the multiple-photo upload control. Confirm the photo review before publication.
5. Choose or enter a verified brand, a verified OEM number if known, and exact vehicle compatibility only when confirmed. Unknown values stay blank. Source notes do not automatically become verified fitment claims. Confirm the identity review when required.
6. Enter the actual selling price in **THB** and confirm the price review. Review inventory through the existing inventory screen; enter the actual quantity only when known and confirm the stock review.
7. Choose availability and optional ETA/date range. Preorders do not authorize a guessed delivery date, compatibility claim or stock quantity.
8. Publish through the existing product controls only after the required review confirmations and valid confirmed private photos are present. You can save an unfinished review as an inactive draft. Product deletion continues to archive the record; the import does not erase order history.

The edit screen supports several confirmed photos per product. The first confirmed image in the saved gallery is the cover; active members can view the protected detail gallery. Removing a photo from one product's selection must not delete a shared file used by another product.

## DigitalOcean handoff

Follow [the main DigitalOcean guide](DEPLOY-DIGITALOCEAN.md) and [trial/preorder/announcement instructions](TRIALS-PREORDERS-ANNOUNCEMENTS.md). Rehearse the import against a restored staging database and private storage copy, then review the staged drafts before asking the owner to approve production.

For an approved rollout:

1. Preserve the current release, `APP_KEY`, database, private photo storage and source ZIP backup.
2. Install/verify PHP ZipArchive and Fileinfo. Configure PHP `upload_max_filesize` and `post_max_size`, and Nginx `client_max_body_size`, for the intended archive size. The supplied ZIP is about 3.7 MB and fits the provided 12 MB Nginx limit; CLI imports do not use the HTTP upload limit.
3. Prepare code/assets in a new release linked to shared persistent storage. Run non-destructive migrations using the existing deployment sequence.
4. Copy the archive privately, run the preview, then apply only the approved import. Retain the source files and report for reconciliation.
5. Keep `/storage/products/` blocked at Nginx/Apache/CDN. Never publish `storage/app/private`, candidate images or the archive. Do not cache personalized HTML or product/candidate media at a shared proxy.
6. Verify guest, expired, current trial, paid-member and admin sessions. Only admins can review pending candidate photos; only active members/admins can retrieve confirmed protected images. Check every image index, missing/removed selections, and direct URL attempts.
7. Rebuild caches and restart workers through the main release guide. Keep the scheduler and working email verification in place. Do not run a production database reset or automatically roll back business-data migrations.

## Validation commands

Run the focused import/gallery checks and then the full suite through Sail:

```bash
./vendor/bin/sail test --filter='FacebookCatalogueArchiveTest|ProductPhotoReviewTest'
./vendor/bin/sail test
./vendor/bin/sail npm run build
```

`phpunit.xml` selects SQLite in memory and disposable test storage. If running additional MySQL checks, use a separate test database and verify its name before starting; the application database must never be used by `RefreshDatabase` tests.

## Validation record

Completed on 21 December 2026 in the local Sail environment (PHP 8.5, MySQL 8.4), with additional PHP 8.3 syntax checks:

- Full SQLite-in-memory suite: **277 tests passed, 1,827 assertions**.
- Full disposable MySQL suite: **277 tests passed, 1,827 assertions**. The temporary database and its grants were removed afterwards; the application database was not a test target.
- Added 44 focused tests across archive import, admin preview/apply and product-photo review. Coverage includes dry-run safety, duplicate and repeated imports, failure cleanup, image/manifest validation, authorization, preview tampering/expiry/replay, shared files, publication review and gallery privacy. Existing trial/membership expiry, THB-to-MMK conversion, historical-order and checkout regressions also pass.
- Frontend production build, Blade compilation, route caching, PHP syntax and whitespace checks passed. The local guest homepage returned HTTP 200; admin import, draft listing, edit gallery and authorized JPEG preview also returned 200 against the imported development data.
- Applied the nullable OEM migration to the backed-up development database. The supplied ZIP enriched **14 existing inactive drafts**, created **zero duplicate products**, saved **30 unique private JPEG files** and attached **54 unconfirmed photo candidates**.
- Reconciled all 26 existing business tables against a pre-import snapshot: all **1,972 existing products**, native product values, inventory, memberships, users, orders, payments and exchange rates were preserved. Only the intended draft import metadata and update timestamps changed; source provenance was retained and expanded.
- Reapplying the same archive skipped all 14 drafts and saved zero extra files. No imported product was published, no photo match was auto-confirmed, and no OEM or compatibility value was invented.

Local pre-change backups are `/tmp/333-before-catalogue-photos-20261221.sql` and `/tmp/333-before-catalogue-photos-20261221-private.tar.gz`. A reconciliation snapshot is retained in ignored private import storage. Move backups to durable backup storage before cleaning the host. Production has not been deployed.

## Changed files

The implementation changes the following files; product photos, source ZIPs, backups and compiled assets are intentionally excluded from Git.

| Area | Files |
| --- | --- |
| Import | `app/Services/FacebookCatalogueArchiveService.php`, `app/Services/FacebookProductImportService.php`, `app/Console/Commands/Import333FacebookProducts.php` |
| Admin endpoints | `app/Http/Controllers/Admin/CatalogueImportController.php`, `app/Http/Controllers/Admin/ProductImportPhotoController.php`, `app/Http/Controllers/Admin/ProductController.php`, `routes/catalogue-imports.php`, `routes/web.php` |
| Product data | `app/Models/Product.php`, `app/Support/CatalogQuery.php`, `database/migrations/2026_12_21_000005_add_product_oem_number.php` |
| Admin views | `resources/views/admin/catalogue-imports/create.blade.php`, `resources/views/admin/products/create.blade.php`, `resources/views/admin/products/edit.blade.php`, `resources/views/admin/products/index.blade.php`, `resources/views/admin/products/partials/identity-fields.blade.php`, `resources/views/admin/products/partials/photo-fields.blade.php` |
| Member gallery | `resources/views/product_detail.blade.php` |
| Tests | `tests/Feature/FacebookCatalogueArchiveTest.php`, `tests/Feature/AdminCatalogueImportTest.php`, `tests/Feature/ProductPhotoReviewTest.php` |
| Guides | `README.md`, `docs/FACEBOOK-CATALOGUE-PHOTOS.md`, `docs/FACEBOOK-IMPORT-333.md`, `docs/DEPLOY-DIGITALOCEAN.md` |
