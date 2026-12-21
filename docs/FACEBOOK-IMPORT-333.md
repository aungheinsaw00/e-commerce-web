# 333 Facebook candidate import

This document describes the original JSON-only batch. The newer ZIP with actual photo files is covered in [Facebook catalogue and private photo import](FACEBOOK-CATALOGUE-PHOTOS.md). That workflow enriches existing inactive drafts, stages photos privately for admin matching, and keeps the JSON-only command available.

This batch comes from the supplied `333_Facebook_Product_Import.zip`. Its data file contains **14 product candidates** with descriptions, internal FB333 identifiers, proposed categories/brands, fitment review notes, and Facebook source references. It is an initial batch, not a complete Facebook Page export.

The supplied package contains **no original product photo files, confirmed THB prices, confirmed stock quantities, OEM numbers, phone number, address, or other business contact details**. Source photo URLs identify posts for manual review; they are not image downloads. The separately supplied Triple Three logo is used for site branding.

## Supplied business branding and contact

The supplied logo is preserved unchanged as `public/images/333-logo.png`; the previous logo asset is retained. Storefront, admin, sign-in and registration layouts use the supplied blue-and-white logo.

The owner separately confirmed the public phone number **+959 962753187**. The footer displays it as a clickable phone link together with the official Facebook Page link. `STORE_PHONE` can override the display number in the environment. No address, hours or email were inferred.

## Preview and import locally

Run commands in the WSL project directory using Sail so generated files belong to the normal application user:

```bash
cd /home/heinsaw000/e-commerce-web
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan products:import-333-facebook
```

The import previews candidates by default. To register the reviewed batch in the development database:

```bash
./vendor/bin/sail artisan products:import-333-facebook --apply
```

The importer creates inactive product drafts and zero-stock inventory. The database's required `base_price` field uses zero as an **unconfirmed placeholder**, not a selling price. Imported source metadata is kept for admin review. Existing records are not overwritten, and repeats skip candidates already represented by an existing name, slug, or SKU, including archived products. Do not use `migrate:fresh`, demo seeders, or reset an existing database for this import.

No Facebook source URL is used as an image URL in the storefront. Upload original product photos through the existing private product-media flow. The source JSON is a reference dataset; embedded code or README instructions in an uploaded archive are reviewed as source material rather than executed automatically.

## Review in admin

1. Open **Admin > Products & Inventory > Facebook drafts to review**, or visit `/admin/products?import_source=facebook_333&status=draft`.
2. Open a candidate. Its Facebook post/photo reference links and fitment notes are available in the admin-only **Facebook import review** section. Several source posts contain groups of parts, so match each product to its actual photo before uploading.
3. Check the product name, description, genuine brand, vehicle/engine/gearbox applicability, and OEM reference. FB333 identifiers are internal references and do not claim to be OEM numbers.
4. Enter the confirmed selling price in **THB**. An active member's price is converted to MMK using the existing global exchange rate. Confirm the price review checkbox.
5. Open **Manage inventory**, adjust the correct variant quantity with a note, then confirm the inventory review checkbox. Initial zero stock does not mean the source post was verified as out of stock.
6. Upload the correct original product photo via **Product Media**. Photos are stored on the private disk; guest and expired-member image access remains blocked.
7. Activation requires a positive THB price, both review confirmations, and a valid original photo stored privately (an upload in the same save also qualifies). When those requirements and the product information review are complete, enable **Display in store** and save. An unfinished review can be saved while leaving the product inactive. Do not publish the placeholder price or assume stock from an old Facebook post. To withdraw a saved price or inventory confirmation, leave the product inactive, clear the relevant confirmation, and save; an active product cannot be saved with a required confirmation cleared.

No existing product, stock, member, payment, or order record is replaced. The import does not activate membership, update historical order prices, or deploy to production. Follow the existing approval process and DigitalOcean guide before any production rollout.

## Data retained by this import

The `import_metadata` JSON column preserves the original post/photo references, source brand hint, fitment notes, proposed source values, original OEM field, import timestamp and review confirmations. It is excluded from public model serialization and catalog query selections. Source photo links are admin review references only; they are never used as product image URLs. The importer uses only the data JSON from the archive and does not install or execute its supplied PHP command.

Use `--file=/absolute/path/candidates.json` to preview another local JSON batch with the same schema. Validation completes for the entire batch before any products are written. Names, slugs and SKUs already present in the catalog (including archived records) are skipped. An unknown or inactive category is reported and skipped; new category or brand facts are not invented. All new inventory starts at zero with no reservations. Re-running the same batch is safe and does not reset later admin edits.

Production deployment still requires the owner's approval. The local database import does not publish drafts or change historical order amounts.

## Verification completed

- Full regression suite: **183 tests and 669 assertions passed on SQLite and on a separate disposable MySQL 8.4 database**, using Sail's normal user.
- Production asset build, Blade compilation, and changed-file formatting checks passed.
- Applied the metadata migration and imported **14 inactive drafts** into the local development database after a backup. Compared all original rows in 19 business tables; original product, inventory, member, payment and order values were unchanged.
- Repeating the preview after import reports zero new candidates and 14 skips.
- Verified HTTP 200 for the local homepage and authenticated admin draft list, including the supplied logo, clickable phone link and review labels.

No product images were downloaded from Facebook, no product was automatically activated, and no production deployment was performed. The logo was copied without modification; its previous asset remains available.
