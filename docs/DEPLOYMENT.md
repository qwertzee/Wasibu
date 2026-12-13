# WASIBU Deployment Checklist

## Runtime requirements

- PHP 8.2 or newer (validated locally with PHP 8.3.37).
- PHP extensions: `PDO_Mysql`, `mbstring`, `fileinfo`, `iconv`, `openssl`, `zlib`, `ctype`, `filter`, and `json`.
- Optional: `gd` for faster logo conversion in receipt PDF generation. The application has a PNG fallback when GD is unavailable.
- MariaDB 10.4+ or MySQL 8.0+ using InnoDB and `utf8mb4`.
- Apache/Nginx with PHP-FPM or an equivalent PHP handler.
- Writable PHP session directory and writable deployment directories for article thumbnails and private complaint evidence.

## Configuration

The application keeps safe localhost defaults in `config/database.php`. Production should set:

- `WASIBU_DB_HOST`
- `WASIBU_DB_NAME`
- `WASIBU_DB_USER`
- `WASIBU_DB_PASS`
- `WASIBU_DB_CHARSET` (default `utf8mb4`)
- `WASIBU_PRIVATE_UPLOAD_DIR`

Do not commit environment files or credentials. Configure production secrets through the hosting control panel or server environment. `config/database.php` logs database errors server-side and returns a generic response to users.

The private upload directory is outside the public web root. When `WASIBU_PRIVATE_UPLOAD_DIR` is unset, complaint evidence is stored under `wasibu-private/complaints` beside the project root. Set the directory to a non-public path and grant the PHP account write/search permission without granting anonymous web access.

Configure production sessions with `HttpOnly`, `SameSite=Lax`, and `Secure` on HTTPS. The current code does not set these attributes itself; hosting configuration is therefore required. Keep localhost cookies insecure only for local HTTP testing.

## Files and directories

Deploy the complete application, including:

- PHP files and `config/`
- `assets/vendor/`, `assets/css/`, `assets/js/`, and `assets/images/`
- `components/`
- `admin/`
- `docs/`
- Writable `assets/uploads/articles/`
- Writable `assets/uploads/rewards/`
- Writable private complaint directory outside the public root

Do not deploy local database dumps, `.env` files, logs, test scripts, or test databases. The repository ignores `.env`, `.env.local`, `*.sql` backups, logs, and `test-db.php`; migration files are explicit exceptions.

## Database backup

Before any migration or deployment:

1. Create a timestamped logical backup with `mysqldump --single-transaction --routines --triggers`.
2. Store the backup outside the web root with restricted permissions.
3. Record the database version, application revision, and migration status.
4. Test restoring the backup into a disposable database before changing production.

Never overwrite production with localhost test data or commit a dump containing customer data or credentials.

## Migration order

Apply migrations manually and only once:

1. Baseline schema: `wasibu2_db.sql` for a new database.
2. Action 01 customer/account support: `customer-account-migration.sql`.
3. Promo schema: `wasibu2_promos_migration.sql`, then `customer_promo_migration.sql`.
4. Wishlist: `customer-wishlist-migration.sql`.
5. Action 02: `action-02-migration.sql`.
6. Action 03: `action-03-migration.sql`.
7. Action 04 menu reward redemption: `action-04-reward-redemption-migration.sql`.
8. Action 04 custom merchandise follow-up: `action-04-reward-custom-migration.sql`.

Existing installations should not rerun the baseline dump. To identify applied migrations:

- Confirm `customers` and `orders.customer_id`/`guest_token_hash` exist.
- Confirm `articles`, `stock_mutations`, and `order_stock_deductions` exist.
- Confirm `promo_categories`, `promos`, `promo_products`, and the promo columns on `promo_products`/`order_items` exist.
- Confirm `customer_wishlist` exists.
- Confirm Action 03 tables: `reward_settings`, `customer_complaints`, `complaint_rma`, `complaint_attachments`, `complaint_status_history`, `refund_records`, `reward_ledger`, and `customer_notifications`.
- Confirm Action 04 tables and columns: `reward_catalog`, `reward_claims`, `reward_ledger.reward_claim_id`, reward catalog/custom reward columns, and reward claim stock fields.
- Confirm custom inventory columns: `reward_catalog.reward_type/image_path/stock_quantity`, `reward_claims.reward_type/stock_quantity`, and `stock_mutations.reward_claim_id/product_id` custom support.

Apply `action-04-reward-custom-migration.sql` only after `action-04-reward-redemption-migration.sql`. Do not use the migrations for a database already modified in a way that conflicts with the constraints or columns.

Repository migration-note: the current `.gitignore` excludes most `*.sql` files and explicitly preserves only `action-03-migration.sql` and `action-04-reward-custom-migration.sql` (plus another existing migration exception). `action-04-reward-redemption-migration.sql` is currently ignored even though it is required for deployment. The hosting package must include this migration by an explicit approved Git tracking/ignore update before deployment; the final verification did not alter `.gitignore`.

`customer-account-migration.sql` is not safely repeatable because it uses unconditional `ALTER TABLE`; review the target schema before applying it. The other additive migrations use `CREATE TABLE IF NOT EXISTS`, but existing schema differences should still be checked.

## Post-deployment smoke tests

1. Verify homepage, menu, search/filter, product variants, and cart.
2. Register/login as a customer and complete guest and registered checkout.
3. Confirm QRIS and cash payment paths and verify stock deductions once.
4. Verify order status updates, notifications, and Rewards balances.
5. Verify complaint upload and owner/admin attachment access.
6. Verify receipt preview, PDF download, print output, and refund totals.
7. Verify articles, inventory, CRM, and financial reports.
8. Verify desktop/mobile navigation and unauthorized endpoint rejection.
9. Verify database and private upload directories are not reachable by HTTP.
10. Verify production errors are generic and details appear only in server logs.

## Rollback and recovery

- Stop deployments and take a fresh backup before recovery.
- Restore the prior application files and database backup together; do not restore only one side.
- Revert only the deployed application revision; do not use destructive Git reset commands.
- Re-run smoke tests before reopening the site.
- Do not overwrite production with localhost fixtures or test databases.

## Manual credential rotation

Rotate all production admin/customer credentials and database credentials before launch. The repository contains a historical SQL dump with password hashes; do not reuse any local password or hash in production. The local `root`/blank database default is for localhost only and must not be used on hosting. Existing admin passwords require manual rotation through a secure administrative process.

## Pending external integrations

- WhatsApp remains manual; no automatic message delivery is configured.
- Email delivery is not configured.
- QRIS is represented by the existing payment workflow; no external payment gateway credentials or webhook verification are configured.
