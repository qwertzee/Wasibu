# WASIBU System Flow

## Session cart lifecycle

Customer cart state is stored in PHP sessions. `cart.php`, `cart-action.php`, `add-to-cart.php`, and `add-promo-to-cart.php` use `$_SESSION['cart']`, `$_SESSION['variant_cart']`, and `$_SESSION['promo_cart']`. `config/customer.php` provides CSRF token generation/validation and guest-token hashing. `config/navigation.php` renders shared customer navigation and notification counts.

The session cart is not a database reservation. It is validated again at checkout and payment-confirmation stages. Checkout clears all three cart arrays only after the order transaction commits.

## Checkout and order creation

`checkout.php` validates customer/guest data, cart contents, variants, promo components, and stock availability. `order-success.php` creates the order inside a database transaction:

1. Generates the order code using the database timestamp and `Asia/Jakarta`.
2. Inserts `orders`.
3. Inserts `payments`.
4. Inserts regular, variant, and promo snapshot rows in `order_items`.
5. Commits the transaction.
6. Stores the order reference in the session and clears the cart.

If insertion fails, the transaction rolls back. Promo parent rows contain the paid package price; component rows contain the component quantities with zero price, preventing double counting.

## Payment confirmation and stock deduction

`admin/update-order.php` performs payment confirmation at the existing admin confirmation stage. It:

1. Validates the admin CSRF token.
2. Locks the selected `orders` row with `SELECT ... FOR UPDATE`.
3. Locks the payment and order items.
4. Converts item snapshots through `orderStockRequirementsFromItems()` in `config/order-stock.php`.
5. Locks affected `products` rows.
6. Verifies sufficient stock.
7. Inserts an `order_stock_deductions` record for idempotency.
8. Decrements products with `stock >= required`.
9. Inserts `stock_mutations` with before/after values.
10. Updates `payments` and `orders`.
11. Creates notifications/reward entries where applicable.
12. Commits the transaction.

Any exception rolls back all changes. `order_stock_deductions` prevents repeated confirmation from deducting again. The transaction is protected by row locks, and the guarded decrement prevents stock from going negative.

## Transaction, ACID, and concurrency behavior

The application uses InnoDB transactions and `SELECT ... FOR UPDATE` for payment confirmation, order status changes, inventory adjustments, refund recording, and reward reversal. The lock ordering and transactional writes provide atomicity and consistency. Idempotency keys prevent duplicate ledger, notification, refund, and stock deduction records.

The isolated final-stock test used two independent database connections and two orders competing for one unit. One request committed; the other failed safely with insufficient stock and rolled back its payment/order changes. Stock remained zero, with one deduction and one mutation.

## CRM and Rewards

`admin/customers.php` and `admin/customer-detail.php` aggregate customer orders, payment/refund totals, and reward history. `config/rewards.php` contains:

- `action03AwardCompletedOrder()` for one-time earned points.
- `action03PointsBalance()` for current balance.
- `action03MembershipTier()` for Bronze/Silver/Gold.
- `action03ReverseRefundPoints()` for refund reversal.

The reward ledger is `reward_ledger`. Earned entries use `earn-order-{order_id}`. Refund reversals use `refund-reversal-{refund_record_id}` and negative `points_change`. Historical earning uses the original order value and the earning rate recorded by the transaction; the reversal calculation is capped by points originally earned.

## Complaints, refunds, and points reversal

`complaint.php` and `complaint-submit.php` accept customer/guest complaints and private evidence. Uploads are validated using MIME type, extension, image metadata, size, and `is_uploaded_file()`. Files are stored outside the public root using `action03PrivateUploadDirectory()` and `WASIBU_PRIVATE_UPLOAD_DIR`.

`admin/complaint-detail.php` processes approval and refund recording. Refund records are stored in `refund_records`. The handler locks the order/RMA, validates remaining order and approved amounts, inserts the refund, updates payment/order/RMA status, records history, creates notifications, and calls `action03ReverseRefundPoints()` inside the same transaction.

The complaint attachment endpoints authorize the owning customer, guest owner, or admin before resolving a validated private file. `complaint_attachments` contains the storage key and MIME type.

## Financial reporting

`admin/reports.php`, `admin/finance-report.php`, and `admin/print-report.php` calculate revenue from historical paid/refunded payment amounts. Refunds are read separately from `refund_records` and displayed as manual refund totals rather than subtracting them again from the payment revenue. This prevents refund records from being counted twice in the main revenue figures.

## Receipt generation

`config/receipt.php` loads historical order snapshots from `orders` and `order_items`; it does not retrieve current product prices. `receipt.php` and `admin/receipt.php` render a lightweight HTML preview first. Only `download=1` invokes `action03SendReceipt()` and `config/receipt-pdf.php`.

The PDF builder uses the existing logo and recorded snapshots, excludes zero-price promo components, and includes refund details and the remaining net paid amount. Authorization uses customer/guest ownership or admin authentication before preview or download.

## Main tables

- `orders`, `payments`, `order_items`
- `products`, `product_variants`
- `stock_mutations`, `order_stock_deductions`
- `customers`, `customer_wishlist`
- `articles`
- `promo_categories`, `promos`, `promo_products`
- `customer_complaints`, `complaint_rma`, `complaint_attachments`, `complaint_status_history`
- `refund_records`, `reward_ledger`, `reward_settings`, `customer_notifications`
- `reward_catalog`, `reward_claims`

## Beverage cards and inline variants

The menu card component supports both regular products and inline variants. For a product with one variant, it stores that variant as the default card selection. For multiple variants, the card requires an explicit variant choice. The card updates the displayed variant price, stores `variant_id` and quantity in hidden form fields, and submits through `add-to-cart.php`; direct add-to-cart remains available from the card quantity control. Remaining session-cart usage is included in card stock limits, and the server revalidates quantity, variant availability, and stock.

Product detail pages use the same product and variant snapshots for display and cart submission. The detail image is selected from the product image field or the slug fallback. The layout uses the customer navbar, shared footer, and responsive product-detail styles.

## Reward balances and membership

`action03PointsBalance()` sums the complete `reward_ledger` balance. It is the redeemable balance and decreases only for completed reward redemptions and increases/decreases for earned and refund-reversal entries.

`action03QualifyingPoints()` sums only earned and refund-reversal ledger entries and therefore determines tier eligibility. Reward redemptions do not reduce qualifying points or membership tier. Bronze applies below the Silver threshold, Silver applies from the configured Silver threshold to below Gold, and Gold applies from the configured Gold threshold.

## Reward catalog and claim lifecycle

The catalog contains menu rewards and custom merchandise:

- Menu rewards reference a product and optional variant and consume that product's stock.
- Custom rewards have an uploaded image and independent `stock_quantity`; they do not reference menu inventory.
- A reward may require Bronze, Silver, or Gold membership.

Claim lifecycle:

1. The customer checks availability, tier, and redeemable balance.
2. A pending claim receives a unique claim code and random idempotency key.
3. The customer may cancel a pending claim without a points or stock change.
4. The admin validates the claim against the current catalog, tier, balance, and stock.
5. Completion updates the claim, deducts one unit, creates the reward ledger entry, and creates a `stock_mutations` row inside the same transaction.
6. The custom reward stock mutation has a `reward_claim_id`; menu rewards use the product and optional variant fields.

The claim is not a sale, and financial reports continue to aggregate only paid/refunded order totals. Existing refund reversal ledger entries remain idempotent and operate independently from reward redemption entries.

## Reward images and storage

Custom reward uploads are limited to 2 MB and accept valid JPG, PNG, or WebP data with matching MIME and image metadata. Files are stored under `assets/uploads/rewards/` using a random 32-character hexadecimal filename and extension. The public reward renderer accepts only the repository-matching reward path and falls back to the product image, slug image, or gift placeholder when no valid image exists. On hosting, `assets/uploads/` and `assets/uploads/rewards/` must be writable by the PHP account and publicly readable through HTTP, but the `assets/uploads/rewards/` filename format must not be exposed outside the catalog UI.
