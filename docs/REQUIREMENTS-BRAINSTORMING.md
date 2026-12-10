# MJ's Shawarma Requirements Brainstorming

Last updated: 2026-12-04

## Purpose and status

This document is the continuing reference for confirmed business requirements,
non-binding recommendations, and unanswered questions for MJ's Shawarma.

- **Confirmed decisions** are requirements explicitly approved by the user.
- **Proposed recommendations** are suggestions only. They are not requirements
  unless the user confirms them.
- **Unresolved questions** remain unanswered. Do not choose defaults for them.

This document records requirements; it does not authorize implementation.

## Confirmed decisions

### Customer orders

- Customers cannot change products or quantities after submitting an order.
- Customers may cancel only under the established cancellation rules.
- Customers must authenticate with email and password. Guest checkout is not
  allowed.
- A customer may cancel their own GCash order while the order status is
  `pending_payment` and before GCash payment approval.
- Laravel validates customer ownership and the order's current status before
  accepting cancellation.
- Pending-payment cancellation changes the order status to `cancelled`.
- Cancellation transactionally releases all reserved ingredients.
- Pending GCash cancellation preserves the submitted attempt, reference number,
  screenshot/evidence, and audit history.
- Cancellation does not automatically trigger a refund.
- If GCash was already approved and paid, any refund follows the existing
  Manager-approved GCash refund workflow.
- Each authenticated customer's cart is saved in PostgreSQL.
- A customer's cart is preserved after leaving the website, closing the
  browser, and logging out.
- Each customer's cart is private to that customer.
- Customers can change cart contents before submitting an order.
- Cart contents do not reserve ingredients.
- Ingredients are reserved only after successful order submission.
- Laravel revalidates current prices, stock, and checkout rules during order
  submission.
- Customers can access their previous order history permanently, subject to
  applicable legal retention and privacy requirements.
- Customers can reorder a previous order.
- Reordering creates a new cart/order and revalidates current prices, products,
  stock, promotions, delivery eligibility, and checkout rules.
- Historical prices and discounts are never automatically reused.

### Authentication and accounts

- Customers register and log in using email and password.
- Only an active Manager may create staff accounts, including other Managers,
  and assign the fixed system roles: Manager and Cashier.
- There is no public staff registration or Manager-managed custom permission
  granting. System permission bundles are fixed.
- A Manager provides a temporary password through a secure channel. Each new
  employee must change it before using any other protected operation.
- Authentication uses Laravel Sanctum with secure session-based authentication.
- Laravel enforces role-based and assigned-location authorization server-side
  for every protected operation.
- Customer sessions expire after 30 days of inactivity; employee sessions
  expire after 8 hours of inactivity. Password changes, role changes, and
  employee deactivation invalidate the employee's active sessions.
- Session cookies are HTTP-only and SameSite=Lax, and are Secure in production.
  Managers cannot extend another user's session. Authentication tokens are not
  stored in browser localStorage.
- Customer profiles are stored separately from staff employee information.
- Guest checkout is prohibited; customers must authenticate before placing
  online orders.

### Inventory reservation

- Ingredients are reserved immediately when an online order is submitted.
- Adding products to a shopping cart does not reserve ingredients.
- Browsing and abandoned carts do not block inventory.
- Laravel revalidates ingredient availability when the customer submits checkout.
- Ingredient reservation occurs transactionally as part of successful order creation.
- If sufficient inventory is unavailable, checkout fails without creating an order
  or leaving partial reservations.
- Reservation is transactional.
- Reservation and actual inventory deduction are separate operations.
- Cancelled and expired orders release their reservations.
- GCash rejection releases the reservation.
- GCash resubmission revalidates stock availability.
- Reserved ingredients are committed when kitchen preparation begins.
- Only an active Manager may record stock receipts, transfers, or count
  adjustments.
- Transfers may use only available, unreserved quantities.
- A count adjustment must be authorized and recorded by an active Manager and
  may not reduce on-hand inventory below active order reservations.
- Receipts and transfers require a reason and preserve before/after quantities,
  the recording Manager, and server timestamp in the append-only inventory
  ledger.

### Payment

- The initial release supports Cash on Delivery (COD) and manual GCash.
- The initial release does not use an integrated GCash payment gateway.
- Order status and payment status are separate.
- COD orders are automatically confirmed after successful server-side
  validation. Order confirmation does not mean payment has been collected.
- COD payment starts as `unpaid`.
- A Cashier or Manager confirms COD cash collection at delivery completion.
- Laravel records who confirmed collection and when.
- COD has no refund workflow.
- Manual GCash requires a reference number and a payment screenshot.
- The checkout displays the business GCash payment details or QR code.
- Manual GCash payment starts as `pending_verification`.
- Authorized Cashiers may approve or reject GCash payments only for orders
  assigned to their authorized branch or mobile-cart operating location.
- Cashiers cannot approve or reject GCash payments belonging to another
  location.
- Managers may approve or reject GCash payments across all authorized branches
  and mobile-cart locations.
- Laravel must enforce GCash approval permissions server-side.
- Every GCash approval or rejection must record the reviewing staff member,
  assigned location, timestamp, decision, and audit history.
- GCash approval changes the order from `pending_payment` to `confirmed`.
- GCash rejection preserves the payment attempt and evidence and follows the
  existing resubmission rules.
- A screenshot upload or frontend confirmation is not proof that payment
  succeeded; Laravel records an authorized Cashier's or Manager's approval or
  rejection.
- The verified amount must match the server-calculated order total.
- Kitchen preparation cannot begin until GCash payment is approved.
- Rejected GCash attempts and their evidence are preserved.
- Payment history, including attempts and outcomes, is preserved.
- GCash reference numbers are globally unique, including rejected attempts.
- When a customer cancels an order with a GCash payment attempt in
  `pending_verification` or `rejected`, that payment attempt is marked
  `cancelled`.
- A cancelled GCash payment attempt preserves its original reference number,
  submitted evidence, and complete payment-attempt history.
- Cancelled payment attempts are never deleted or overwritten.
- A GCash reference number remains globally unique and permanently cannot be
  reused after cancellation.
- A cancelled GCash payment attempt cannot later be approved.
- GCash refunds require manual Manager approval.
- Managers may approve full or partial GCash refunds depending on the reason.
- Each refund amount must be greater than zero.
- A refund cannot exceed the remaining refundable balance of the original
  approved GCash payment.
- The remaining refundable balance is the original payment amount minus all
  previously completed refunds.
- Cumulative refunds cannot exceed the original payment amount.
- COD refunds remain unsupported.
- Order cancellation does not automatically mean a refund.
- Do not expose private GCash credentials in frontend source code.

### Manual GCash refund lifecycle

The approved refund statuses are:

- `requested` — Refund request recorded.
- `approved` — Manager approves the refund.
- `rejected` — Manager rejects the refund.
- `processing` — Approved refund is being sent.
- `refunded` — Actual GCash refund has been sent and completion is recorded.
- `failed` — Refund processing failed.

For a refund in `refunded` status, Laravel must record:

- The actual GCash refund reference number.
- Proof/evidence of the completed refund.
- The staff member who records actual completion.
- A Laravel-generated server timestamp.

Full and partial GCash refunds remain supported. Refund amounts must be positive
and cannot exceed the remaining refundable balance. Only completed refunds reduce
the remaining refundable balance. COD refunds remain unsupported. Refund history
and audit records are preserved.

The refund lifecycle does not approve automatic retries or additional status
transitions. Failed-refund retry or reprocessing behavior remains unresolved.

### GCash expiration

- A Manager configures the GCash payment deadline.
- Laravel enforces payment expiration server-side.
- Expired orders release reserved ingredients.
- Payment attempts and evidence are preserved after expiration.
- Customers receive an in-app notification when their GCash order expires.
- Expired orders cannot proceed to kitchen preparation.

### Currency and monetary precision

- Philippine Peso (PHP / ₱) is the exclusive currency throughout the initial
  release.
- PHP applies to product prices, delivery fees, promotions, discounts, order
  totals, COD and GCash payments, refunds, analytics, reports, and PDF receipts.
- No multi-currency support is included in the initial release.
- All PHP financial amounts use two decimal places (centavos).
- Persisted monetary amounts use PostgreSQL `NUMERIC(12,2)`.
- Laravel uses round-half-up rounding to exactly two decimal places for
  authoritative monetary calculations.
- Apply round-half-up consistently to product discounts, delivery fees, and
  final order totals.
- Financial calculations must use a consistent Laravel financial calculation
  approach and must not depend on inconsistent floating-point arithmetic.
- Required rounding tests include halfway values: `10.125` to `10.13` and
  `25.995` to `26.00`.
- Monetary precision applies consistently to product prices, delivery fees,
  discounts, promotions, order totals, payments, refunds, and financial reports.

### Notifications

- The initial release supports in-app notifications only; it does not send
  email or SMS notifications.
- Customers are notified of every major order-status change.
- A failed delivery that transitions an order to `delivery_failed` immediately
  creates a customer in-app notification explaining the unsuccessful delivery
  and Manager review for possible redelivery or cancellation.
- Customers can mark individual notifications or all notifications as read.
- Customers cannot delete notifications.
- Notification history is preserved.
- Laravel creates and manages notifications.

### Promotions

- At most one product promotion and one free-delivery promotion may be applied
  to an online order.
- Promotions are unavailable for cashier POS orders.
- A product promotion applies only to products explicitly selected by the
  Manager; products not selected are excluded.
- Laravel validates eligible products against the configured promotion and
  calculates discounts using trusted server-side product prices.
- Customers cannot manipulate promotion eligibility or discount amounts.
- Promotion calculation order is:
  1. Calculate the eligible food subtotal using trusted server-side product
     prices.
  2. Apply the eligible product discount promotion.
  3. Calculate the applicable delivery fee.
  4. Apply the eligible free-delivery promotion to the delivery fee.
  5. Calculate the final order total.
- Product discounts do not reduce delivery fees.
- Free-delivery promotions do not change the food subtotal.
- Laravel validates promotion eligibility and performs all calculations
  server-side.
- Preserve separate snapshots for product discounts, delivery fees, and
  free-delivery discounts.
- Promotion codes are trimmed and normalized to uppercase for lookup and
  uniqueness; code matching is case-insensitive.
- Promotion usage is recorded only in the transaction that successfully creates
  the order. A failed checkout consumes no usage.
- A usage consumed by a successful checkout remains consumed if that order is
  later cancelled.

### Order tracking

- Customers see an order-status timeline with timestamps.
- The initial release has no live delivery map or contractor GPS tracking.

### Staffing

- Cashier is the fixed operational staff role. Active Managers create accounts
  for Managers and Cashiers; public staff registration is not allowed. Managers
  may create other Manager accounts.
- Managers may assign only the fixed system roles and cannot grant arbitrary
  permissions. Manager accounts retain cross-location operational access.
- Staff employee information is stored separately from customer profiles.
- A Manager assigns staff to active locations and may revoke those assignments.
  Location assignments scope Cashier order access; Managers
  retain authorized cross-location access.
- Cashiers handle preparation and handoff responsibilities. Cashiers may view
  only the preparation queue for assigned locations and update:
  - `confirmed` to `preparing`
  - `preparing` to `ready`
- New employee passwords are temporary and must be changed at first sign-in.
- Deactivating an employee revokes active location assignments and invalidates
  their sessions. Role changes also invalidate active sessions. Role changes
  and deactivation are retained in immutable audit history.

### Cashier POS orders

- Anonymous walk-in orders are allowed; associating a POS order with an existing
  customer profile is optional.
- POS orders support counter pickup/takeout only; they do not use delivery
  addresses, delivery zones, contractors, or delivery fees.
- POS accepts cash and manual GCash only.
- POS orders do not use online promotions.
- Laravel calculates POS prices and totals and validates product availability
  and ingredient inventory before reserving stock.
- A Cashier records cash as paid when creating the order. The order follows the
  preparation states and the Cashier records counter handoff by completing it
  from `ready`.
- Manual POS GCash remains pending until an authorized Cashier or Manager
  approves the submitted payment attempt. An assigned Cashier or Manager may
  cancel an unapproved POS GCash order before its payment deadline.
- A rejected POS GCash order may receive another preserved payment attempt
  before the payment deadline. Each attempt keeps its reference and evidence.
- A Manager may void a paid cash POS order and must record the actual amount
  of cash returned. The order, payment, and return history must be audited.

### Order-status lifecycle

The approved order statuses are:

- `pending_payment` — Waiting for GCash payment approval.
- `confirmed` — Order accepted.
- `preparing` — Kitchen is preparing the order.
- `ready` — Ready for contractor pickup.
- `out_for_delivery` — Contractor has collected the order.
- `completed` — Successfully delivered and payment requirements satisfied.
- `delivery_failed` — Delivery unsuccessful.
- `cancelled` — Order cancelled.
- `expired` — GCash payment deadline passed.

The approved `confirmed` to `preparing` and `preparing` to `ready` preparation
status updates are assigned to Cashiers within their authorized locations.
Managers have authorized cross-location operational access.

Order status and payment status remain separate. GCash orders awaiting
verification use `pending_payment`. COD orders automatically enter `confirmed`
after successful server-side validation.

The approved normal successful progression is:

- **COD:** `confirmed` -> `preparing` -> `ready` -> `out_for_delivery` -> `completed`
- **GCash:** `pending_payment` -> `confirmed` -> `preparing` -> `ready` -> `out_for_delivery` -> `completed`

COD starts at `confirmed` after successful server-side validation. GCash starts
at `pending_payment` and moves to `confirmed` only after authorized Cashier or
Manager payment approval under the branch and location rules. After
confirmation, both payment methods follow the same normal fulfillment
progression.

Cancellation, expiration, and delivery failure are separate paths. This
sequence defines the normal successful progression only. Exception transitions
and their actor permissions are defined only by the explicit rules elsewhere in
this document; no additional transition is implied.

After the contractor reports successful delivery, an authorized Cashier or
Manager must confirm with the customer that the order was received. The order
may transition to `completed` only after successful receipt is confirmed.
The customer is not required to log in or confirm receipt through the
application. Completion verification preserves the existing location-based
staff authorization and payment requirements.

The verification audit record must include:

- The verification timestamp, generated by Laravel.
- The contact method used to reach the customer.
- The staff member who performed the verification.

These fields are required audit records, not optional fields. A customer OTP
or in-app confirmation is not required.

If the customer cannot be reached, the order must not automatically become
`delivery_failed` or `completed`. A Manager may review available proof of
delivery and authorize completion only when satisfied that delivery succeeded.
The normal requirement for customer confirmation remains whenever the customer
is reachable.

When the customer cannot be reached, acceptable proof of delivery is:

1. Contractor-provided delivery evidence, such as a delivery photo or recipient
   signature.
2. Contractor confirmation of successful delivery, followed by the Manager's
   direct review and approval.

The Manager decides whether the available proof is sufficient. External
contractors have no system accounts and provide proof to staff outside the
application. The Cashier may only mark that proof of delivery was provided;
the Cashier does not upload, store, or approve delivery evidence.

The Cashier who marked proof as provided and the Laravel server-generated
timestamp are required audit records. If the customer cannot be reached, only
the Manager may review the situation and authorize completion. The approving
Manager and Laravel server-generated approval timestamp are also required audit
records. The initial release does not implement contractor accounts, photo
uploads, evidence storage, or evidence-management features.

### Receipts

- Receipts are digital PDFs only; thermal-printer receipts are not supported.
- A PDF receipt is available only when the order is `completed` and payment is
  `paid`.
- Historical prices, discounts, delivery fees, and payment details are
  preserved.

### Delivery and permissions

- Delivery personnel are external contractors, not employees.
- External contractors do not need system accounts or employee roles.
- Contractors provide proof of delivery to staff outside the application.
- The Cashier may mark only that proof of delivery was provided. The marking
  records the Cashier and a Laravel server-generated timestamp.
- The Cashier does not upload, store, or approve delivery evidence.
- The initial release does not implement contractor accounts, photo uploads,
  evidence storage, or evidence-management features.
- For a ready order, a Cashier or Manager manually selects or records the
  external delivery contractor.
- The initial release does not perform automatic contractor assignment.
- The assigned contractor identity and relevant pickup details are recorded.
- Only authorized staff for the order's assigned location may manage the
  contractor assignment and pickup handoff.
- The staff member who assigns the contractor and the assignment timestamp are
  recorded.
- When the Manager authorizes the permitted additional delivery attempt, the
  Manager may assign the original contractor or a different contractor.
- Each delivery attempt preserves its own contractor assignment, contractor
  full name, mobile number, assigning staff member, pickup/release staff
  member, and server-recorded pickup timestamp.
- Each delivery attempt preserves its outcome and, when unsuccessful, its
  mandatory failure reason.
- A redelivery must not overwrite or delete the original contractor assignment,
  pickup/handoff record, or failure history.
- A Cashier or Manager records contractor pickup handoff and confirms
  successful delivery.
- Before `completed`, an authorized Cashier or Manager confirms with the
  customer that the order was received, subject to the location and payment
  rules.
- If the customer cannot be reached, a Manager may approve completion from
  sufficient proof of delivery.
- Contractor pickup information is recorded when the contractor receives the
  order.
- Required contractor pickup information:
  - External contractor's full name.
  - External contractor's mobile number.
- Optional contractor pickup information:
  - Vehicle type.
  - Vehicle plate number.
- Laravel automatically records the staff member who released the order, the
  actual server-generated pickup date and time, and the related order
  reference.
- The frontend must not supply or override the authoritative staff identity or
  pickup timestamp.
- A Cashier also physically prepares orders and updates the preparation
  statuses within their authorized location.
- Managers retain authorized cross-location operational access.
- GCash approval follows the branch and location permissions documented above.
- A Manager controls GCash refunds and order reassignment.
- Permissions are enforced by the Laravel backend.
- Preserve an audit history of payment and other important actions, including
  the acting person and time for payment approval, rejection, and COD
  collection confirmation.

### Delivery zones and addresses

- Managers configure delivery zones by selecting specific barangays.
- Each configured zone has a fixed delivery fee.
- Managers may activate or deactivate delivery zones.
- A barangay may be covered by at most one active delivery zone. Laravel must
  reject activation or coverage changes that would overlap another active
  zone; PostgreSQL must enforce the invariant under concurrent changes.
- Laravel validates the customer's selected barangay against active delivery
  coverage.
- Laravel calculates the applicable delivery fee server-side.
- The delivery fee is stored as an immutable order snapshot; later zone fee
  changes do not affect existing orders.
- Deactivating a zone removes its active checkout coverage but preserves the
  zone, its barangay mappings, saved addresses, and existing order snapshots.
- Customers select their barangay from a controlled system list, not unrestricted
  free text.
- Customers may save a delivery address using typed address details and a
  controlled barangay selection; a map pin is optional.
- A full delivery address is required.
- A landmark is optional.
- Delivery instructions are optional.
- Customers may save multiple delivery addresses and select one at checkout.

### Minimum order and location assignment

- A Manager may enable or disable the minimum online order amount requirement.
- A Manager configures the required minimum amount in PHP.
- Laravel enforces minimum-order validation during checkout.
- Evaluate the minimum against the eligible food subtotal after applicable
  product discounts.
- Delivery fees are excluded from the minimum-order calculation.
- Frontend values are not trusted for minimum-order validation.
- Laravel revalidates authoritative inventory, product prices, delivery
  eligibility, promotions, and checkout rules before order creation.
- Laravel automatically selects the nearest eligible active branch or mobile
  cart using the shortest road/driving distance to the customer's delivery
  location.
- The initial routing provider is Just Routing using the free plan.
- The routing profile is motorcycle.
- When a saved address has coordinates, Laravel uses routing distance for
  location ranking. Without a map pin, Laravel uses delivery coverage and
  inventory eligibility instead.
- Laravel compares valid motorcycle road distances among eligible active
  branches and mobile carts.
- Inactive locations and mobile carts without an eligible active deployment
  are excluded.
- If multiple eligible locations have exactly equal valid road distances,
  select the location with the lowest inventory-account ID.
- A Manager may manually select another eligible location.
- Routing must be provided by a replaceable Laravel service/provider interface.
- Routing API credentials are backend environment secrets only.
- External routing requests occur before database transactions or row locks.
- After routing, checkout revalidates location eligibility and inventory inside
  the transaction using deterministic locking.
- If routing provider is unavailable, times out, or reaches quota exhaustion,
  do not substitute straight-line distance or estimated fallback speed.
- In that situation, an authorized Manager may manually select an eligible
  location. If no Manager is available, temporarily prevent checkout.
- Straight-line geographic distance and estimated fallback speed are not used
  for automatic assignment.
- Before comparing road distances, Laravel verifies sufficient available
  ingredients for the entire order at each candidate location.
- Locations with insufficient authoritative inventory are excluded.
- Manager reassignment must validate destination eligibility and sufficient
  inventory.
- Preserve original assignment, reassignment destination, Manager identity,
  server-generated timestamp, and reassignment reason in audit history.
- Mobile carts must remain `in_service` with an eligible active deployment.
- The current Just Routing REST integration uses
  `https://api.justrouting.tech` and backend-only Bearer authentication.
- The motorcycle distance matrix uses
  `GET /table/v1/{profile}/{coordinates}` with longitude,latitude coordinates,
  the customer at source index 0, and eligible locations as destinations.
  Requests ask for `duration,distance`; assignment compares returned distances
  in metres. A `null` distance is unreachable and excluded. Do not send
  `fallback_speed`.
- Optional customer geocoding uses
  `GET /geocode/v1/search` with the `text`, `limit`, and `format=json`
  parameters. The backend reads `results[].lon`, `results[].lat`,
  `results[].formatted`, and `results[].place_id`; the customer must still
  confirm the map pin before the address is saved when coordinates are used.
- These REST request and response details were checked against the current
  official [Distance Matrix](https://docs.justrouting.tech/api-reference/distance-matrix),
  [Geocode](https://docs.justrouting.tech/api-reference/geocode), and
  [Authentication](https://docs.justrouting.tech/authentication) references.
  Keep actual API key values in backend environment secrets only. Do not infer
  a fixed quota, caching policy, or retry behavior from this integration.

### Failed delivery

- An external contractor attempts delivery.
- If delivery is unsuccessful, a Cashier records the delivery failure.
- A failure reason is mandatory.
- Laravel changes the order status to `delivery_failed`.
- Laravel records the reporting staff member and a server-generated timestamp.
- Laravel immediately creates an in-app notification for the customer whenever
  a delivery attempt fails and the order transitions to `delivery_failed`.
- The notification explains that delivery was unsuccessful and informs the
  customer that the Manager will review the situation and decide whether to
  arrange redelivery or cancel the order.
- A Manager reviews the failed delivery and decides whether to arrange
  redelivery or cancel the order.
- A Cashier cannot independently authorize redelivery or cancel an order after
  a failed delivery.
- An order may have a maximum of two total delivery attempts.
- The initial delivery attempt is followed by at most one additional attempt.
- Only a Manager may authorize the additional attempt after the first failure.
- After authorizing and assigning the second attempt, the order returns to
  `ready`; pickup of that attempt moves it to `out_for_delivery`.
- If the second attempt also fails, no further redelivery is permitted.
- After the second unsuccessful delivery attempt, the Manager must cancel the
  order.
- No third delivery attempt is allowed.
- Customer-arranged pickup is not an alternative.
- The Manager must complete the cancellation decision; the Cashier cannot
  independently cancel the order after delivery failure.
- Cancellation does not automatically refund an approved GCash payment. Any
  refund must be handled separately through the existing Manager-approved GCash
  refund workflow.
- Preserve both delivery attempts, contractor assignments, pickup/handoff
  records, failure reasons, and audit history.
- Preserve the existing customer in-app notification rules for delivery failure
  and cancellation.
- COD remains `unpaid` if no cash was collected.
- Approved GCash remains `paid`.
- Cancellation does not automatically trigger a refund.
- Any GCash refund follows the existing Manager-approved refund workflow.

### Architecture and technical constraints

- Laravel is the authority for business logic.
- PostgreSQL is the persistent database.
- The React frontend uses JavaScript and JSX, not TypeScript.
- Production business workflows do not use `localStorage` or simulated data.
- Preserve the existing backend and database implementation.
- Use server-side validation and transactional inventory operations.
- Preserve audit history for important business actions.
- Store timestamps in UTC. Display and accept business times in Asia/Manila.
- Preserve the existing mobile-cart deployment architecture and locking
  protocol.

### Phase 14 reporting implementation definitions

These are operational measurement definitions used by the Manager reports. They
are not an approved accounting policy or a definition of recognized revenue.
Manager reports are available to active Managers, whose approved access is
cross-location.

- Report date filters are inclusive Asia/Manila calendar dates converted to UTC
  boundaries by the backend.
- Orders are counted by `submitted_at`, grouped by current status and channel.
  This includes cancelled and expired orders.
- Gross completed paid order value uses completed orders with paid,
  partially-refunded, or refunded payments, grouped by `completed_at`, and sums
  the immutable final order total snapshots.
- Net completed paid order value subtracts all refunds actually completed for
  those orders from that gross cohort, regardless of when the refunds were
  issued. It is an operational cohort measure, not accounting revenue.
- Refunds issued are separately counted by `refunded_at` and include only
  refunds in `refunded` status.
- Product performance uses item quantity and immutable item line totals from
  completed paid orders, grouped by completion date. Item totals are before
  order-level promotions and refunds.
- Promotion performance is grouped by successful-checkout usage time and uses
  historical promotion snapshots. A later cancellation or expiration does not
  remove the usage or its recorded discount from this report.
- Location performance attributes completed paid order snapshots to the
  assigned branch/mobile cart and does not subtract refunds.
- Payment summaries use the current payment status and original payment amount
  for orders submitted in range; they are not cash-flow reports.
- Refund-request summaries use request date and current request status; actual
  refunds sent are reported separately by refund completion date.
- Inventory reports use ledger occurrence time and distinguish recorded
  quantity changes from on-hand balance deltas. Reservation-only changes do not
  count as on-hand movement.
- Delivery outcomes use server-recorded outcome time. Success rate is successful
  attempts divided by concluded successful and failed attempts; in-progress
  attempts are excluded.
- Dashboard tables show the top 10 rows for their respective groupings; exports
  return the full CSV result and up to 100 PDF rows.
- Reports do not include customer contact details.

Accounting revenue and cash-flow definitions remain unresolved. The current
schema does not provide an immutable, universal payment-collected timestamp,
and payment `updated_at` can change during later refund operations.

## Proposed recommendations

These are engineering suggestions, not approved business decisions. Confirm
them before treating them as requirements or implementing them.

- Preserve an order's server-calculated price, discount, delivery-fee, and
  total snapshots for its history and receipt. Reorders must calculate current
  values independently.
- Represent each GCash submission as a preserved attempt, and record approval
  or rejection as an auditable event rather than overwriting prior evidence.
- Enforce global GCash reference uniqueness in PostgreSQL as well as in
  Laravel validation.
- Keep payment screenshots in private storage and serve them only to the
  customer who owns the order and authorized staff.
- Store only intentionally public GCash payment instructions in data returned
  to the customer. Do not bundle private GCash credentials in frontend code.
- Enforce staff permissions and receipt eligibility in Laravel endpoints, not
  only in frontend navigation or visibility.
- Keep inventory reservation/commit operations transactional and distinct
  from the existing mobile-cart deployment locking protocol.
- Consider implementing the confirmed audit-history requirements with
  append-only event records. Persist timestamps in UTC and convert at the
  application boundary for Asia/Manila display and input.
- Enforce receipt eligibility in the Laravel endpoint, not only by hiding a
  frontend link.

## Unresolved questions

These questions are unanswered. Do not infer decisions from the recommendations
or from existing placeholder screens.

1. Which additional customer, Cashier, or Manager workflows remain in scope
   beyond the confirmed workflows recorded in this document?

## Continuation: how brainstorming proceeds

1. Resume with the remaining unresolved workflow question.
2. Ask one question at a time. Explain the available options in simple
   language, give a professional recommendation and its reason, then wait for
   the user's answer.
3. When the user confirms a decision, update this document: add it under
   **Confirmed decisions**, remove or mark the corresponding unresolved
   question as answered, and preserve the decision's meaning.
4. Never silently change a confirmed decision. If the user revises one, record
   the explicit revision rather than replacing it without explanation.
5. Keep requirements brainstorming separate from implementation. Approval of
   a business decision does not authorize coding; wait for a separate,
   explicit implementation request.
6. Do not invent answers to unresolved questions or treat proposed
   recommendations as confirmed decisions.

