# WASIBU Black-box Test Matrix

Status labels:

- **PASS (current)**: executed in this finalization action with evidence.
- **PASS (prior)**: previously reported by the user or earlier corrective testing; not rerun here.
- **PENDING**: not executed or requires production/user interaction.

| Test ID | Feature | Scenario | Expected Result | Actual Result | Status |
|---|---|---|---|---|---|
| BB-01 | Customer login | Valid customer credentials | Login succeeds and session ID is regenerated | Prior user-confirmed flow | PASS (prior) |
| BB-02 | Customer login | Invalid credentials or missing CSRF | Login rejected without authentication | Existing CSRF and password verification logic reviewed | PENDING |
| BB-03 | Registration | Valid unique account | Password is hashed and account is created | Prior user-confirmed flow | PASS (prior) |
| BB-04 | Guest checkout | Valid cart and checkout data | Order is created atomically and cart is cleared | Prior user-confirmed flow | PASS (prior) |
| BB-05 | Menu | Search and category filters | Matching products only; no layout regression | Prior user-confirmed flow | PASS (prior) |
| BB-06 | Product variants | Select variant and add to cart | Correct variant price/stock/item is stored | Prior user-confirmed flow | PASS (prior) |
| BB-07 | Quick Add | Add regular item | Cart quantity and badge update | Prior user-confirmed flow | PASS (prior) |
| BB-08 | Wishlist | Add/remove authenticated item | Wishlist updates for the logged-in customer | Prior user-confirmed flow | PASS (prior) |
| BB-09 | Regular/promo order | Mixed regular and promo items | Promo parent is shown once; component quantities are deducted correctly | Mixed order confirmed with 1 regular + 1 promo component quantity 2 | PASS (current) |
| BB-10 | QRIS payment | Confirm waiting QRIS order | Payment becomes paid once and stock is deducted once | Isolated endpoint test passed | PASS (current) |
| BB-11 | Cash payment | Confirm unpaid cash order | Payment becomes paid and stock is deducted once | Prior user-confirmed flow | PASS (prior) |
| BB-12 | Order status | Valid admin status transition | Status updates and notification/reward logic runs as applicable | Valid CSRF status transition passed in isolated fixture | PASS (current) |
| BB-13 | Inventory | Restock, adjust, and minimum stock | Stock mutation and before/after values are recorded | Prior user-confirmed flow | PASS (prior) |
| BB-14 | Articles | Create/edit/publish and thumbnail upload | Article data and public thumbnail are stored safely | Prior user-confirmed flow | PASS (prior) |
| BB-15 | CRM | Customer order and reward history | Correct customer, order, balance, and tier data are shown | Prior user-confirmed flow | PASS (prior) |
| BB-16 | Rewards | Completed order earning | Points are awarded once with idempotency | Prior corrective test | PASS (prior) |
| BB-17 | Complaint upload | JPEG/PNG/WebP evidence | Valid image uploads and previews with correct MIME type | JPEG, PNG, and WebP runtime tests passed | PASS (current) |
| BB-18 | Complaint authorization | Customer owner, admin, and unrelated customer | Owner/admin succeed; unrelated customer is rejected | Runtime tests passed | PASS (current) |
| BB-19 | Complaint missing file | Deleted/private file reference | Clear 404 error without filesystem path | Runtime test passed | PASS (current) |
| BB-20 | Refund limit | Concurrent 50,000 refunds on 80,000 order | Only one is accepted; total never exceeds approved amount | One refund accepted; competing refund rejected | PASS (current) |
| BB-21 | Refund rewards | Partial, cumulative, full, repeated, no-earned | Exact eligible points are reversed once | Prior corrective isolated tests | PASS (prior) |
| BB-22 | Notifications | Bell, badge, page, read/unread | Bell appears before cart; badge hides at zero; read state persists | Prior corrective runtime tests | PASS (prior) |
| BB-23 | Receipt preview | Customer/admin preview | HTML preview loads without PDF generation | Prior corrective runtime tests | PASS (prior) |
| BB-24 | Receipt download | Explicit PDF action | Valid PDF uses historical totals and refund data | Prior corrective runtime test | PASS (prior) |
| BB-25 | Receipt print | Print action | Browser print dialog opens and actions/navigation are excluded | Print command rendered; physical dialog not automated | PENDING |
| BB-26 | Financial reports | Paid/refunded transactions | Revenue remains historical; refunds appear separately without double count | Existing report queries reviewed; runtime report not rerun | PENDING |
| BB-27 | Responsive navigation | Desktop/mobile navbar and drawer | No overflow or duplicate controls; existing layout remains intact | Prior user-confirmed flow | PASS (prior) |
| BB-28 | Admin CSRF | Valid, missing, and invalid admin order mutation tokens | Valid succeeds; missing/invalid reject before mutation | Isolated endpoint tests passed | PASS (current) |
| BB-29 | Unauthorized access | Cross-account receipt/attachment/notification access | Access denied server-side | Attachment tests passed; receipt/notification paths require browser session test | PENDING |
| BB-30 | ACID concurrency | Two orders compete for one stock unit | One succeeds; the other fails safely; stock never negative | One success, one insufficient-stock rollback, stock 0 | PASS (current) |
| BB-31 | Repeated payment | Confirm already-paid order twice | Second request performs no second deduction | Isolated endpoint test passed | PASS (current) |
| BB-32 | Insufficient stock | Confirm order beyond available stock | Transaction rolls back payment/order/deductions/mutations | Concurrent loser remained waiting with no mutations | PASS (current) |
| BB-33 | Production hosting | HTTPS, session cookie, PHP/database/permissions | Secure cookies, writable paths, and generic errors work | Hosting configuration not available | PENDING |
| BB-34 | Beverage cards | Desktop and 390 px mobile menu/card rendering | Cards show aligned price, quantity controls, direct add-to-cart, and stock state | Desktop screenshot and mobile viewport rendered successfully; card controls and stock states were visible in the accessibility snapshot | PASS (current) |
| BB-35 | Inline variants | Product card variant selector, price, quantity, and direct add | Variant selection updates hidden variant and price; quantity stays stock-bounded | Implementation and rendered menu snapshots reviewed; live variant interaction was not submitted | PENDING |
| BB-36 | Product detail | Desktop/mobile image and product layout | Detail image, name, description, price, quantity, and navbar/footer remain intact | Product detail page `product.php?id=1` rendered successfully; desktop/mobile interaction not fully screenshot-tested | PENDING |
| BB-37 | Reward and membership cards | Bronze/Silver/Gold card, qualifying versus redeemable points, reward fallback image | Tier card is correct; redeemable and qualifying balances are distinguished; missing custom image shows fallback | Source and rendering logic reviewed; authenticated customer account was not available for an executed screenshot | PENDING |
| BB-38 | Reward lifecycle | Request, pending code, cancellation, admin completion/cancellation | Request creates pending claim only; completion deducts points and stock once; cancellation changes neither | Transaction and idempotency implementation reviewed; no main-database test transaction was created | PENDING |
| BB-39 | Custom merchandise | Image upload, inventory stock, claim completion, stock mutation | Valid JPG/PNG/WebP is stored; custom stock deducts once and creates `stock_mutations` for the claim | Implementation reviewed; no upload or stock mutation was executed | PENDING |
| BB-40 | Refund compatibility | Existing refund reversal with reward redemption ledger | Redemption and refund reversal are separate idempotent ledger entries; redemption does not reverse earned points again | Existing refund logic reviewed; no new refund transaction was executed | PENDING |
| BB-41 | Financial reports | Reward claims and custom merchandise redemption | Reward redemptions do not create sales revenue or payment transactions | Report queries reviewed and no reward/payment/join condition was found in paid revenue aggregation | PASS (current) |

## Final stylesheet verification

SHA-256 hashes recorded during final verification:

- `assets/css/style.css`: `1BFAB57B83C121E1BB8406E6F74C5B575D98613F39B1A8D6AC9E00C6F0709EE3`
- `assets/css/action-03.css`: `4D086216E96AFB966C4F89CE5B6FC24860C5D72EEA21EB5CD7B5FF4204E5861A`
- `assets/css/action-04.css`: `3BCD976F7C1A15DEDE45D113D514A21F08DD30A22058FAC569A319037F24A7A2`

The final rendered menu and product detail pages were checked with Playwright at desktop size and with a 390 px mobile viewport. This verification did not submit a reward claim, payment, refund, stock adjustment, or inventory mutation.
