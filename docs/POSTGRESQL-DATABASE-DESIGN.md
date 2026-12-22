# MJ's Shawarma PostgreSQL Database Design

Last updated: 2026-12-04

## Status and scope

This document is a proposed database design based on the confirmed requirements
in `docs/REQUIREMENTS-BRAINSTORMING.md` and the migrations currently in the
repository. It is not a migration and does not authorize implementation.

- **Confirmed** means a requirement already approved in the brainstorming
  document.
- **Recommendation** means a proposed implementation choice that still requires
  approval before coding.
- **Unresolved** means the requirement was not specified and must not be filled
  in by assumptions.

All proposed new IDs use `BIGINT`. Application timestamps use `TIMESTAMPTZ`,
stored in UTC. PHP is the only currency. Financial columns use `NUMERIC(12,2)`.
Laravel performs round-half-up calculations consistently and does not rely on
floating-point arithmetic.

## 1. Entity relationship overview

The core ownership chain is:

`users -> customer_profiles -> carts/orders/addresses`

Staff uses a separate chain:

`users -> employees -> employee_location_assignments -> locations/mobile_carts`

The order chain is:

`customers -> orders -> order_items -> products`

`orders -> payments/payment_attempts/refunds`

`orders -> order_status_history/notifications/audit_events`

`orders -> delivery_attempts -> contractor assignments/pickup/failure/verification`

Inventory uses:

`locations/mobile_carts -> inventory_balances -> inventory_transactions`

`ingredients -> product_ingredients -> products`

`orders -> inventory_reservations -> ingredients/locations/mobile_carts`

Promotions are separate configuration records linked to eligible products and
snapshotted on orders:

`promotions -> promotion_products`

`orders -> order_promotions -> promotion snapshots`

Existing location/mobile-cart/deployment entities remain the foundation for
location assignment, location ownership, and mobile-cart eligibility.

## 2. Existing PostgreSQL foundation

### Existing users and sessions

Migration:
`backend/database/migrations/0001_01_01_000000_create_users_table.php`

Existing tables:

- `users`
  - `id BIGINT PRIMARY KEY`
  - `name VARCHAR`
  - `email VARCHAR UNIQUE`
  - `email_verified_at TIMESTAMP NULL`
  - `password VARCHAR`
  - `remember_token`
  - Laravel timestamps
- `password_reset_tokens`
- `sessions`

This table is currently generic authentication data. The design requires
separate `customer_profiles` and `employees` rather than treating every user
as a customer or employee.

The staff-security migration adds a positive `users.session_version` counter.
Authenticated sessions record that version and server-side activity time.
Changing an employee's role or password, or deactivating the account,
increments the version and revokes database-backed sessions and Sanctum tokens.
Middleware enforces a 30-day customer idle timeout and an 8-hour employee idle
timeout. Session cookies are HTTP-only, SameSite=Lax, and Secure in production.

### Existing locations

Migration:
`backend/database/migrations/2026_11_29_172428_create_locations_table.php`

Existing `locations` columns:

- `id BIGINT PRIMARY KEY`
- `location_code VARCHAR(64) UNIQUE`
- `name VARCHAR(150)`
- `location_type TEXT`
- `status TEXT`
- `closed_at TIMESTAMPTZ NULL`
- `created_at TIMESTAMPTZ`
- `updated_at TIMESTAMPTZ`

Confirmed constraints include location code format, active/closed status,
non-blank name, immutable location code/type, active/closed lifecycle,
application-supplied closure timestamp, and terminal closed status.

Location deletions must remain restricted through deployments and historical
records. The existing application role has broad table privileges; no weaker
grant is appropriate.

### Existing mobile carts

Migration:
`backend/database/migrations/2026_11_29_184213_create_mobile_carts_table.php`

Existing `mobile_carts` columns:

- `id BIGINT PRIMARY KEY`
- `asset_code VARCHAR(64) UNIQUE`
- `status TEXT`
- `status_changed_at TIMESTAMPTZ`
- `retired_at TIMESTAMPTZ NULL`
- `created_at TIMESTAMPTZ`
- `updated_at TIMESTAMPTZ`

Existing constraints enforce:

- `in_service`, `maintenance`, or `retired`
- immutable asset code
- status transitions
- server-supplied status timestamps
- no reopening after retirement

### Existing cart deployments

Migration:
`backend/database/migrations/2026_11_29_193027_create_cart_deployments_table.php`

Existing `cart_deployments` columns include:

- `id BIGINT PRIMARY KEY`
- `mobile_cart_id BIGINT NOT NULL`
- `location_id BIGINT NOT NULL`
- `status TEXT`
- `scheduled_start_at TIMESTAMPTZ`
- `scheduled_end_at TIMESTAMPTZ`
- actual lifecycle timestamps
- generated `effective_period tstzrange`

The table has:

- restrict foreign keys from locations and mobile carts
- status and period check constraints
- lifecycle timestamp constraints
- a deferred GiST exclusion constraint preventing effective-period overlap
  for the same mobile cart
- lifecycle, guard, and deployment triggers
- a location index

The deployment lock service in
`backend/app/Services/CartDeploymentLockCoordinator.php` locks locations,
mobile carts, and deployments in deterministic ID order and requires an active
PostgreSQL transaction. It also prevents acquiring that lock set twice in one
transaction and validates deployment parents. This protocol must be preserved.

## 3. Proposed entities

The following tables are a complete proposal. They are recommendations unless
explicitly labeled as confirmed in [requirements](REQUIREMENTS-BRAINSTORMING.md).

### Customer and staff identity

#### `customer_profiles`

| Column | Type | Null | Default | Key/notes |
|---|---|---:|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| user_id | BIGINT | NO | | UNIQUE, FK users |
| full_name | VARCHAR(150) | NO | | |
| mobile_number | VARCHAR(32) | YES | NULL | |
| created_at | TIMESTAMPTZ | NO | now() | |
| updated_at | TIMESTAMPTZ | NO | now() | |

Deletion behavior: customer users and historical orders must not use cascading
deletion. Customer privacy/legal retention rules need an explicit later retention
policy.

#### `employees`

| Column | Type | Null | Default | Key/notes |
|---|---|---:|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| user_id | BIGINT | NO | | UNIQUE, FK users |
| employee_number | VARCHAR(64) | NO | | UNIQUE |
| full_name | VARCHAR(150) | NO | | |
| mobile_number | VARCHAR(32) | YES | NULL | |
| status | TEXT | NO | | Recommendation: active/inactive |
| hired_at | TIMESTAMPTZ | NO | | |
| terminated_at | TIMESTAMPTZ | YES | NULL | |
| terminated_by_employee_id | BIGINT | YES | NULL | FK employees |
| must_change_password | BOOLEAN | NO | false | |
| created_at | TIMESTAMPTZ | NO | now() | |
| updated_at | TIMESTAMPTZ | NO | now() | |

New employee accounts use a Manager-provided temporary password and must change
it before other protected operations. Deactivation is represented by
`terminated_at` and its actor; active location assignments are revoked and the
employee's sessions are invalidated.

#### `roles`

| Column | Type | Null | Default | Key/notes |
|---|---|---:|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| name | VARCHAR(64) | NO | | UNIQUE |
| is_system_role | BOOLEAN | NO | true | |
| created_at | TIMESTAMPTZ | NO | now() | |
| updated_at | TIMESTAMPTZ | NO | now() | |

Confirmed system roles: `manager` and `cashier`. Managers may
create employees and assign only these fixed roles; custom permission grants
are not exposed. Managers may create other Managers.

#### `permissions`

| Column | Type | Null | Default | Key/notes |
|---|---|---:|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| name | VARCHAR(128) | NO | | UNIQUE |
| description | TEXT | YES | NULL | |
| created_at | TIMESTAMPTZ | NO | now() | |

#### `role_permissions`

Composite primary key `(role_id, permission_id)`, with restrict FKs and
unique pair by primary key.

#### `employee_roles`

Composite primary key `(employee_id, role_id)`, with restrict FKs.

#### `employee_location_assignments`

| Column | Type | Null | Default | Key/notes |
|---|---|---:|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| employee_id | BIGINT | NO | | FK employees |
| location_id | BIGINT | NO | | FK locations |
| assigned_at | TIMESTAMPTZ | NO | now() | |
| revoked_at | TIMESTAMPTZ | YES | NULL | |
| assigned_by_employee_id | BIGINT | NO | | FK employees |

Unique `(employee_id, location_id, revoked_at)` is unsafe for NULL history.
Use an active-assignment partial unique index:

`UNIQUE (employee_id, location_id) WHERE revoked_at IS NULL`.

The staff-security migration adds nullable `revoked_by_employee_id` referencing
the employee who revoked the assignment. Only active locations may be assigned.
Managers have cross-location access; Cashier operations are
restricted to active assigned locations.

#### Employee security and audit history

The staff-security migration adds:

- `employee_role_history`: immutable role-change events with nullable previous
  role, new role, acting Manager, and server timestamp.
- `employee_deactivation_history`: immutable deactivation events with the
  acting Manager and server timestamp.
- `employees.must_change_password` and
  `employees.terminated_by_employee_id`.
- A check constraint requiring `users.session_version > 0`.

Cashiers are restricted to the assigned-location preparation
queue and the `confirmed` → `preparing` → `ready` transitions. It cannot
queue and also handle order handoffs.

Managers retain cross-location access as confirmed. Cashiers require an active
assignment to the order's location.

### Addresses and delivery zones

#### `barangays`

| Column | Type | Null | Default | Key/notes |
|---|---|---:|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| name | VARCHAR(150) | NO | | |
| code | VARCHAR(64) | YES | NULL | UNIQUE when not null |
| is_active | BOOLEAN | NO | true | |
| created_at | TIMESTAMPTZ | NO | now() | |
| updated_at | TIMESTAMPTZ | NO | now() | |

Recommended unique `(btrim(lower(name)), code)` or a canonical code. Barangay
selection must be controlled and not free text.

#### `delivery_zones`

| Column | Type | Null | Default | Key/notes |
|---|---|---:|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| name | VARCHAR(150) | NO | | |
| fixed_delivery_fee | NUMERIC(12,2) | NO | | `>= 0` |
| is_active | BOOLEAN | NO | true | |
| created_at | TIMESTAMPTZ | NO | now() | |
| updated_at | TIMESTAMPTZ | NO | now() | |

Managers activate/deactivate zones. A zone may contain multiple barangays.
Only one active zone may cover a barangay. Deactivation preserves the zone and
its mappings; it only removes active checkout coverage.

#### `delivery_zone_barangays`

Composite primary key `(delivery_zone_id, barangay_id)`, plus the assigning
Manager and timestamps.

#### `active_delivery_zone_barangays`

Derived active-coverage map maintained by PostgreSQL triggers:

- `barangay_id BIGINT PRIMARY KEY` ensures one active zone per barangay.
- `delivery_zone_id BIGINT NOT NULL`.
- Composite foreign key `(delivery_zone_id, barangay_id)` references
  `delivery_zone_barangays`.
- Triggers synchronize this map when a zone is activated/deactivated or its
  barangay mappings change. A conflicting activation fails atomically.
- The map is not historical data; the zone and mapping tables remain the
  configuration record. Order delivery fees remain immutable snapshots.

#### `customer_addresses`

| Column | Type | Null | Default | Key/notes |
|---|---|---:|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| customer_profile_id | BIGINT | NO | | FK |
| label | VARCHAR(64) | YES | NULL | |
| full_address | TEXT | NO | | |
| barangay_id | BIGINT | NO | | FK barangays |
| landmark | TEXT | YES | NULL | |
| delivery_instructions | TEXT | YES | NULL | |
| latitude | NUMERIC(9,6) | YES | NULL | Confirmed geocoded pin coordinates |
| longitude | NUMERIC(9,6) | YES | NULL | Confirmed geocoded pin coordinates |
| map_pin_confirmed_at | TIMESTAMPTZ | YES | NULL | |
| is_default | BOOLEAN | NO | false | |
| created_at | TIMESTAMPTZ | NO | now() | |
| updated_at | TIMESTAMPTZ | NO | now() | |

Use a partial unique index for one default address per customer:
`UNIQUE (customer_profile_id) WHERE is_default`.

Address checkout snapshots belong on the order, not by only referencing mutable
addresses.

### Catalog and recipes

#### `products`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| sku | VARCHAR(64) | NO | | UNIQUE |
| name | VARCHAR(150) | NO | | |
| description | TEXT | YES | NULL | |
| base_price | NUMERIC(12,2) | NO | | > 0 |
| is_active | BOOLEAN | NO | true | |
| created_at | TIMESTAMPTZ | NO | now() | |
| updated_at | TIMESTAMPTZ | NO | now() | |

#### `ingredients`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| code | VARCHAR(64) | NO | | UNIQUE |
| name | VARCHAR(150) | NO | | |
| unit | VARCHAR(32) | NO | | Canonical unit recommendation |
| is_active | BOOLEAN | NO | true | |
| created_at | TIMESTAMPTZ | NO | now() | |
| updated_at | TIMESTAMPTZ | NO | now() | |

#### `product_ingredients`

Composite primary key `(product_id, ingredient_id)`, quantity per sale unit,
NUMERIC with a precision not yet approved. Recommended check `quantity_per_unit
> 0`. Unit conversion and recipe precision are unresolved.

### Location-specific inventory

#### `inventory_balances`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| location_id | BIGINT | NO | | FK locations |
| mobile_cart_id | BIGINT | YES | NULL | FK mobile_carts |
| ingredient_id | BIGINT | NO | | FK ingredients |
| on_hand_quantity | NUMERIC | NO | 0 | >= 0 |
| reserved_quantity | NUMERIC | NO | 0 | >= 0 |
| available_quantity | NUMERIC | NO | computed/not stored | Recommendation |
| updated_at | TIMESTAMPTZ | NO | now() | |

Recommended unique `(location_id, mobile_cart_id, ingredient_id)`. NULL mobile
cart design requires separate partial uniqueness because a branch owns inventory
without a cart. Alternative recommendation: separate branch and mobile-cart
inventory ownership tables or a single location-ownership key. This structure
is not confirmed.

`available_quantity` should be derived (`on_hand - reserved`) rather than trusted
from a writable duplicate. Numeric recipe precision remains unresolved.

**Confirmed stock-operation policy:** Only an active Manager may record a
receipt or transfer, or authorize and record a count adjustment. A transfer
cannot consume reserved stock, and an adjustment cannot reduce on-hand quantity
below active reservations. Each movement preserves the actor, reason,
timestamp, and before/after balances in the immutable inventory ledger.

**Implementation recommendation:** Lock inventory-account rows in ascending
account-ID order, then lock affected balance rows in ascending
`(inventory_account_id, ingredient_id)` order. Record both sides of a transfer
with a shared nullable movement reference. This is an implementation approach,
not an additional business rule.

#### `inventory_reservations`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| order_id | BIGINT | NO | | FK orders |
| location_id | BIGINT | NO | | FK locations |
| mobile_cart_id | BIGINT | YES | NULL | |
| ingredient_id | BIGINT | NO | | FK ingredients |
| reserved_quantity | NUMERIC | NO | | > 0 |
| status | TEXT | NO | | active/committed/released |
| reserved_at | TIMESTAMPTZ | NO | now() | |
| committed_at | TIMESTAMPTZ | YES | NULL | |
| released_at | TIMESTAMPTZ | YES | NULL | |

Reservation and deduction are separate. Exact status names and transfer semantics
are recommendations.

#### `inventory_transactions`

Append-only inventory ledger. Include location/cart, ingredient, quantity
change, transaction type, order reference, actor, timestamp, and before/after
quantities. The schema must not allow modifying historical transactions. A
nullable movement reference may link both immutable ledger entries for one
transfer; it does not replace either entry.

### Persistent carts

#### `carts`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| customer_profile_id | BIGINT | NO | | UNIQUE, FK |
| created_at | TIMESTAMPTZ | NO | now() | |
| updated_at | TIMESTAMPTZ | NO | now() | |

#### `cart_items`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| cart_id | BIGINT | NO | | FK carts |
| product_id | BIGINT | NO | | FK products |
| quantity | INTEGER | NO | | > 0 |
| created_at | TIMESTAMPTZ | NO | now() | |
| updated_at | TIMESTAMPTZ | NO | now() | |

Unique `(cart_id, product_id)`, quantity check positive. Never store a trusted
price or reserve inventory in cart tables.

### Orders

#### `orders`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| order_number | VARCHAR(32) | NO | | UNIQUE |
| order_channel | TEXT | NO | online | online/pos |
| customer_profile_id | BIGINT | YES | NULL | FK; null only for anonymous POS |
| assigned_location_id | BIGINT | NO | | FK locations |
| assigned_mobile_cart_id | BIGINT | YES | NULL | FK mobile_carts |
| customer_address_id | BIGINT | YES | NULL | Required for online orders; null for POS |
| status | TEXT | NO | | lifecycle enum/check |
| payment_status | TEXT | NO | | separate payment enum |
| subtotal_snapshot | NUMERIC(12,2) | NO | | |
| product_discount_snapshot | NUMERIC(12,2) | NO | 0 | |
| delivery_fee_snapshot | NUMERIC(12,2) | NO | | |
| free_delivery_discount_snapshot | NUMERIC(12,2) | NO | 0 | |
| final_total_snapshot | NUMERIC(12,2) | NO | | |
| gcash_deadline_at | TIMESTAMPTZ | YES | NULL | |
| submitted_at | TIMESTAMPTZ | NO | now() | |
| completed_at | TIMESTAMPTZ | YES | NULL | |
| cancelled_at | TIMESTAMPTZ | YES | NULL | |
| expired_at | TIMESTAMPTZ | YES | NULL | |
| created_at | TIMESTAMPTZ | NO | now() | |
| updated_at | TIMESTAMPTZ | NO | now() | |

Address, barangay, full address, and delivery instructions should be snapshotted
so historical delivery records do not change when customers edit addresses.

Recommended status check values:

- `pending_payment`
- `confirmed`
- `preparing`
- `ready`
- `out_for_delivery`
- `completed`
- `delivery_failed`
- `cancelled`
- `expired`

These are confirmed status names. Additional transitions require separate
approval; do not encode approved transition edges without confirmed rules.

#### `order_items`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| order_id | BIGINT | NO | | FK |
| product_id | BIGINT | NO | | FK for current relation |
| product_name_snapshot | VARCHAR(150) | NO | | immutable |
| unit_price_snapshot | NUMERIC(12,2) | NO | | immutable |
| quantity | INTEGER | NO | | > 0 |
| line_total_snapshot | NUMERIC(12,2) | NO | | immutable |

Unique `(order_id, product_id)` may be appropriate only if duplicate products
must merge. If not confirmed, do not add this constraint.

#### `order_status_history`

Append-only: order, from status, to status, actor user/employee if applicable,
reason nullable, timestamp UTC.

The exact allowed transitions remain unresolved except normal successful
progression and the explicitly approved cancellation/failure paths:

- GCash may move from `pending_payment` to `confirmed` only after authorized
  Manager or location-authorized Cashier approval.
- A pending GCash order may move to `cancelled` and its attempt becomes
  `cancelled`.
- A failed first delivery attempt moves the order to `delivery_failed` and
  requires Manager authorization for the second attempt.
- The second and final failed delivery attempt is followed by Manager cancellation;
  no third attempt is permitted.

#### `order_assignment_history`

Recommendation: order, previous location/cart, new location/cart, Manager,
server timestamp, reassignment reason, provider name, routing profile,
returned road distance, and assignment method.

Confirmed routing and assignment fields include:

- Initial provider: Just Routing free plan.
- Routing profile: motorcycle.
- External routing is performed before transactions and row locks.
- Valid motorcycle road distances are compared across eligible locations.
- Locations lacking ingredients, inactive locations, and mobile carts without
  an eligible active deployment are excluded.
- Equal valid distances select the lowest inventory-account ID.
- Manager overrides must identify the Manager and preserve the original
  automatic assignment and override reason.
- Provider credentials remain backend-only environment secrets.

## 5. Payments and refunds

#### `payments`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| order_id | BIGINT | NO | | UNIQUE/FK |
| method | TEXT | NO | | cod/gcash; cash is POS-only |
| status | TEXT | NO | | separate payment enum |
| original_amount | NUMERIC(12,2) | NO | > 0 | immutable |
| remaining_refundable_amount | NUMERIC(12,2) | NO | | derived/transaction protected |
| created_at | TIMESTAMPTZ | NO | now() | |
| updated_at | TIMESTAMPTZ | NO | now() | |

COD status: `unpaid` initially. GCash status: `pending_verification`. Actual
approved/paid/rejected/cancelled names have not all been specified; use only
confirmed states until named rules are approved.

#### `payment_attempts`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| payment_id | BIGINT | NO | | FK |
| order_id | BIGINT | NO | | FK |
| method | TEXT | NO | | cod/gcash; cash is POS-only |
| status | TEXT | NO | | |
| submitted_amount | NUMERIC(12,2) | NO | | |
| gcash_reference | VARCHAR(128) | YES | NULL | global unique |
| evidence_path/metadata | TEXT | YES | NULL | private metadata only |
| submitted_by_customer_profile_id | BIGINT | YES | NULL | |
| submitted_at | TIMESTAMPTZ | NO | now() | |
| reviewed_by_employee_id | BIGINT | YES | NULL | |
| reviewed_location_id | BIGINT | YES | NULL | |
| reviewed_at | TIMESTAMPTZ | YES | NULL | |
| rejection_reason | TEXT | YES | NULL | |

Add a unique index on normalized `gcash_reference` where not null. This is
mandatory across all attempts and status values, including rejected/cancelled.
Never overwrite or delete an attempt. Only server logic changes status.

Screenshot storage is private metadata. The initial design does not specify a
storage provider or public URL policy.

### Cashier POS order extension (confirmed)

POS orders use `orders.order_channel = 'pos'`; existing online orders retain
`online`. POS walk-ins may have no `customer_profile_id` and never have a
delivery address, delivery fee, delivery attempt, or applied promotion. Database
checks should require an address for online orders and prohibit delivery fees
for POS orders.

The `payments.method` and `payment_attempts.method` values include `cash` only
for POS orders. A cash POS payment starts as `paid`, records the submitting
employee, and has no GCash reference or evidence. Manual GCash POS orders begin
as `pending_verification`; each attempt is retained. A rejected attempt may be
followed by another attempt before the order's snapshotted payment deadline.
An authorized Cashier or Manager may cancel an unapproved POS GCash order;
cancellation preserves the attempts and transactionally releases reservations.

POS follows counter pickup/takeout. A Cashier completes a paid POS order from
`ready`; it does not enter delivery states. A Manager may void a paid cash POS
order and the actual cash returned is recorded as immutable history.

#### `pos_cash_returns`

| Column | Type | Null | Default | Key/notes |
|---|---|---:|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| order_id | BIGINT | NO | | FK orders |
| payment_id | BIGINT | NO | | FK payments |
| amount | NUMERIC(12,2) | NO | | > 0 |
| reason | TEXT | NO | | Non-blank |
| returned_by_employee_id | BIGINT | NO | | Manager FK |
| returned_at | TIMESTAMPTZ | NO | | Server-generated |
| created_at | TIMESTAMPTZ | NO | now() | |

A database trigger validates that the return is for a cancelled POS cash order,
that the returning employee is an active Manager, and that cumulative returns
do not exceed the original payment. Return records cannot be updated or deleted.

#### `refunds`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| payment_id | BIGINT | NO | | FK |
| order_id | BIGINT | NO | | FK |
| status | TEXT | NO | | approved lifecycle |
| amount | NUMERIC(12,2) | NO | | > 0 |
| reason | TEXT | NO | | |
| requested_by_employee_id | BIGINT | NO | | FK |
| requested_at | TIMESTAMPTZ | NO | now() | |
| reviewed_by_employee_id | BIGINT | YES | NULL | |
| reviewed_at | TIMESTAMPTZ | YES | NULL | |
| processing_started_at | TIMESTAMPTZ | YES | NULL | |
| refunded_at | TIMESTAMPTZ | YES | NULL | |
| actual_gcash_refund_reference | VARCHAR(128) | YES | NULL | |
| completion_evidence_metadata | TEXT | YES | NULL | |
| completed_by_employee_id | BIGINT | YES | NULL | |
| failed_at | TIMESTAMPTZ | YES | NULL | |

Confirmed refund statuses:
`requested`, `approved`, `rejected`, `processing`, `refunded`, `failed`.

The confirmed transition structure is:

`requested -> approved -> processing -> refunded`

or:

`requested -> rejected`

and:

`processing -> failed`

Only `approved` enables processing. The schema must preserve the fact that
`approved`, `rejected`, `processing`, `refunded`, and `failed` are lifecycle
changes recorded with actors and timestamps where required. A refund in
`refunded` must retain the actual GCash refund reference, evidence, completing
staff member, and server timestamp. Failed-refund retry/reprocessing transitions
remain deferred and must not be inferred.

A trigger or transaction must prevent `amount <= 0`, completed refund totals
from exceeding the original payment, and direct financial balance mutations
outside Laravel.

#### `refund_events`

Append-only history: refund, from status, to status, employee, reason, timestamp,
and immutable event metadata.

### Delivery

#### `delivery_attempts`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| order_id | BIGINT | NO | | FK |
| attempt_number | SMALLINT | NO | | 1 or 2 |
| outcome | TEXT | YES | NULL | |
| failure_reason | TEXT | YES | NULL | |
| recorded_by_employee_id | BIGINT | YES | NULL | |
| recorded_at | TIMESTAMPTZ | YES | NULL | |
| contractor_assignment_id | BIGINT | NO | | FK |
| created_at | TIMESTAMPTZ | NO | now() | |

Unique `(order_id, attempt_number)` and check `attempt_number BETWEEN 1 AND 2`.
Mandatory failure reason is required on unsuccessful attempts.

#### `delivery_contractor_assignments`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| order_id | BIGINT | NO | | FK |
| delivery_attempt_id | BIGINT | NO | | UNIQUE/FK |
| contractor_full_name | VARCHAR(150) | NO | | |
| contractor_mobile_number | VARCHAR(32) | NO | | |
| vehicle_type | VARCHAR(64) | YES | NULL | |
| vehicle_plate_number | VARCHAR(32) | YES | NULL | |
| assigning_employee_id | BIGINT | NO | | FK |
| assigned_at | TIMESTAMPTZ | NO | now() | |
| pickup_recorded_by_employee_id | BIGINT | YES | NULL | |
| pickup_recorded_at | TIMESTAMPTZ | YES | NULL | |

Contractors are not system users. The table preserves identity for each attempt
and must not be overwritten on redelivery.
The Manager-authorized second attempt may reuse the original contractor or assign
a different contractor. The first and second contractor assignments are separate
records. If the second attempt fails, no third attempt is permitted and the
Manager must cancel the order. After the Manager authorizes and assigns the
second attempt, the order returns to `ready`; pickup moves it to
`out_for_delivery`.

#### `delivery_failures`

Append-only or one record per failed `delivery_attempt`. It must contain mandatory
reason, reporting employee, server timestamp, and notification reference.

#### `delivery_verifications`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| order_id | BIGINT | NO | | FK |
| method | TEXT | NO | | customer or exception |
| contact_method | VARCHAR(64) | YES | NULL | required for customer confirmation |
| verified_by_employee_id | BIGINT | NO | | FK |
| verification_at | TIMESTAMPTZ | NO | now() | |
| is_manager_exception | BOOLEAN | NO | false | |
| exception_approved_by_employee_id | BIGINT | YES | NULL | |
| exception_approved_at | TIMESTAMPTZ | YES | NULL | |
| proof_provided_marked_by_employee_id | BIGINT | YES | NULL | |
| proof_provided_marked_at | TIMESTAMPTZ | YES | NULL | |

The exact contact method and evidence fields remain not specified. This table
stores only required audit information and no contractor account/evidence upload.

## 6. Promotions and configuration

### `promotions`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| code | VARCHAR(64) | NO | | Unique, stored trimmed and uppercase |
| type | TEXT | NO | | product/free_delivery |
| name | VARCHAR(150) | NO | | |
| discount_value | NUMERIC(12,2) | NO | 0 | Percentage, fixed amount, or zero for free delivery |
| discount_type | TEXT | NO | | percentage/fixed_amount/free_delivery |
| maximum_discount | NUMERIC(12,2) | YES | NULL | Required for percentage promotions |
| minimum_eligible_subtotal | NUMERIC(12,2) | NO | 0 | |
| total_usage_limit | INTEGER | YES | NULL | NULL means unlimited |
| per_customer_usage_limit | INTEGER | YES | NULL | NULL means unlimited |
| customer_scope | TEXT | NO | all | all/selected |
| starts_at | TIMESTAMPTZ | NO | | |
| ends_at | TIMESTAMPTZ | YES | NULL | |
| is_active | BOOLEAN | NO | true | |
| online_only | BOOLEAN | NO | true | |
| created_at | TIMESTAMPTZ | NO | now() | |

### `promotion_products`

Composite primary key `(promotion_id, product_id)` for Manager-selected product
eligibility.

### `promotion_customers`

Composite primary key `(promotion_id, customer_profile_id)` for selected
customer eligibility. When `customer_scope` is `all`, no selected-customer rows
are required.

### `order_promotions`

Immutable snapshot of promotion ID, code/name, type, discount type/value,
eligible subtotal, calculated discount, and eligible product IDs. Orders retain
separate product-discount, delivery-fee, and free-delivery snapshots.

### `promotion_usages`

Record one successful order redemption per promotion, including the customer and
server timestamp. The promotion row is locked before checking total and
per-customer usage limits, serializing concurrent redemptions. Insert the usage
record in the order-creation transaction: failed checkout rolls it back, while a
usage from a successfully created and later cancelled order remains consumed.
Usage and applied-promotion snapshots are append-only.

### Configuration tables

Recommended:

- `app_settings` for GCash deadline and minimum order enablement/value.
- `payment_instructions` for public GCash details, not private credentials.

Minimum order amount is nullable when disabled. The exact setting-key structure
is an implementation detail.

## 7. Notifications and audit

#### `notifications`

| Column | Type | Null | Default | Key/notes |
|---|---|---|---|---|
| id | BIGINT | NO | identity | PRIMARY KEY |
| customer_profile_id | BIGINT | NO | | FK |
| order_id | BIGINT | YES | NULL | FK |
| type | VARCHAR(64) | NO | | |
| title | VARCHAR(150) | NO | | |
| body | TEXT | NO | | |
| read_at | TIMESTAMPTZ | YES | NULL | |
| created_at | TIMESTAMPTZ | NO | now() | |

No delete action: no application delete endpoint. Read state is mutable.
Indexes: `(customer_profile_id, read_at, created_at)` and `(order_id)`.

#### `audit_events`

Append-only audit record:

- BIGINT primary key
- actor employee/customer user nullable appropriately
- employee location snapshot nullable
- event type
- entity type/id
- before/after structured JSONB
- reason/metadata
- `occurred_at TIMESTAMPTZ NOT NULL`

Required for GCash review, COD collection, refund, reassignment, failure,
cancellation, delivery handoff, and completion verification. The table must not
be updated or deleted by normal application roles.

## 8. Foreign keys and deletion behavior

Use:

- `RESTRICT` for users/profiles, orders, products, locations, carts, inventory,
  payments, contractors, and historical snapshot relationships.
- `CASCADE` only for low-risk private child records, such as join rows or
  customer-address data where permanent order snapshots remain separate.
- `SET NULL` only for optional audit references and only if the audit record
  can remain independently readable. Defaults should favor RESTRICT.

Never cascade-delete an order, order item, payment attempt, refund, notification,
audit event, contractor attempt record, or historical inventory transaction.

## 9. Unique constraints and indexes

Mandatory:

- unique normalized GCash reference across every `payment_attempt`
- unique active cart by customer
- unique cart item `(cart_id, product_id)`
- unique order number
- unique employee/location active assignment partial index
- unique default address partial index
- unique inventory owner/ingredient key
- unique `(order_id, attempt_number)`
- unique active delivery-zone coverage by barangay
- unique product SKU/ingredient code/location code/cart asset code
- unique `(delivery_zone_id, barangay_id)` zone mapping

Recommended indexes:

- `orders(customer_profile_id, submitted_at DESC)`
- `orders(assigned_location_id, status)`
- `orders(assigned_mobile_cart_id, status)`
- `order_status_history(order_id, occurred_at)`
- `payment_attempts(order_id, status)`
- `refunds(payment_id, status)`
- `inventory_balances(location_id, ingredient_id)`
- `inventory_balances(mobile_cart_id, ingredient_id)`
- `inventory_reservations(order_id, status)`
- `notifications(customer_profile_id, read_at, created_at)`
- `audit_events(entity_type, entity_id, occurred_at)`

## 10. Status and check constraints

PostgreSQL should enforce structural constraints even if Laravel is authoritative:

- positive quantities and positive refund amounts
- two-decimal monetary values
- non-negative inventory
- GCash reference normalization/uniqueness
- refund `amount <=` original payment minus completed refunds
- attempt number 1 or 2
- mandatory failure reason for failed attempts
- delivery completion requires payment and verification before `completed`
- COD cannot use a refund workflow
- GCash rejected/cancelled attempts cannot be approved

Status transition triggers must encode only confirmed edges. Normal successful
status sequences are confirmed:

- COD: `confirmed -> preparing -> ready -> out_for_delivery -> completed`
- GCash: `pending_payment -> confirmed -> preparing -> ready -> out_for_delivery -> completed`

Cancellation, expiration, and failed-delivery transitions are confirmed as
separate paths. Failed-refund retry/reprocessing transitions remain deferred
and must not be invented.

## 11. Required triggers

Recommendation: use triggers only for hard invariants and lifecycle constraints;
keep business orchestration in Laravel transactions.

Required delivery-zone invariant: synchronize
`active_delivery_zone_barangays` on zone activation/deactivation and mapping
changes. Its primary key and composite foreign key enforce one active zone per
barangay while preserving inactive zone mappings.

Recommended trigger families:

- prevent updating/deleting immutable order price snapshots
- prevent updating/deleting historical payment attempts or refund events
- prevent GCash attempt status changes from `cancelled` to approved
- prevent deleting notification history
- prevent invalid refund cumulative totals
- validate inventory balance consistency
- prevent failed delivery attempt without reason
- enforce order/employee location authorization when staff performs protected
  changes, with business authorization still duplicated in Laravel
- enforce delivery attempt number one/two and immutable original attempt history
- preserve existing location/mobile-cart/deployment lifecycle triggers

Database triggers must not replace Laravel authorization.

## 12. Transaction boundaries

### Checkout transaction

Inside one PostgreSQL transaction:

1. Lock the authenticated customer's cart and order creation records.
2. Revalidate product activity and trusted prices.
3. Recalculate promotions and delivery fee.
4. Evaluate barangay coverage and address.
5. Evaluate minimum order if enabled.
6. Determine eligible locations; verify active deployment and sufficient inventory.
7. Lock inventory balances in deterministic ingredient/location order.
8. Lock location/mobile-cart/deployment records using the existing protocol.
9. Reserve ingredients.
10. Create order, items, snapshots, reservations, and initial payment state.
11. Commit only after every step succeeds.

If any validation fails, roll back and leave no partial order or reservation.

### GCash review transaction

Lock the order and payment attempt, verify location authorization, verify the
submitted amount, and approve/reject atomically. Approval changes order status
from `pending_payment` to `confirmed`; rejection releases inventory. Preserve
the attempt.

### Cancellation transaction

For customer pending-GCash cancellation, lock ownership/order/attempt first,
validate `pending_payment`, mark order cancelled and attempt cancelled,
transactionally release reservations, and preserve audit history.

### Refund transaction

Lock the payment and existing completed refund rows, calculate remaining
refundable balance, validate positive partial/full amount, create or update
refund state, and prevent cumulative completed refunds above the original.

### Delivery transaction

Lock order/assigned location and staff authorization context. Record first or
second attempt, contractor assignment, pickup details, failure reason, notification,
and status changes atomically. A second failure requires Manager cancellation
decision and no third attempt.

### Completion transaction

Lock order and staff authorization:

- normal path requires staff customer-contact verification and required audit fields
- unreachable-customer Manager exception may authorize completion only with
  accepted evidence
- payment requirements must still pass before `completed`

## 13. Locking order and concurrency

Use deterministic locking order:

1. Customer/profile or order
2. Locations
3. Mobile carts
4. Cart deployments
5. Inventory balances
6. Payment/attempt/refund records
7. Product/ingredient records only if required

Preserve the existing deployment lock service's one-acquisition-per-transaction
rule and complete lock-plan validation.

GCash references use a database unique constraint and normalized input to prevent
duplicate concurrent submissions. Inventory balances use row locks and cannot
depend only on reading `available_quantity`.

## 14. Migration implementation plan

Phase 1 — authentication and location ownership:

1. Add Sanctum/session account foundation without changing existing user records.
2. Add customer profiles, employees, roles, permissions, and employee-location assignments.
3. Add policies/authorization tests. Database design only; no implementation here.

Phase 2 — addresses and delivery zones:

1. Add barangays and delivery zones.
2. Add zone/barangay mapping and controlled address records.
3. Add zone immutability snapshots to orders.

Phase 3 — catalog and inventory:

1. Add products and ingredients.
2. Add product recipes.
3. Add location/cart inventory balances and immutable ledger.
4. Add reservation tables and transaction tests.

Phase 4 — persistent carts:

1. Add carts and cart items.
2. Add indexes and positive quantity constraints.

Phase 5 — orders:

1. Add orders, item snapshots, status history, and immutable financial snapshots.
2. Add order assignment history.
3. Add status constraints without inventing unapproved transition edges.

Phase 6 — payments and refunds:

1. Add payments and payment attempts.
2. Add normalized unique GCash reference constraint.
3. Add refunds/refund events and cumulative balance protection.

Phase 7 — delivery and completion:

1. Add delivery attempts and contractor assignment records.
2. Add failure, handoff, proof-mark, and customer verification audit records.
3. Enforce two-attempt limit and second-failure cancellation prerequisites.

Phase 8 — promotions and settings:

1. Add promotion configuration and product mappings.
2. Add order-promotion snapshots and minimum/GCash settings.

Phase 9 — notifications and audit:

1. Add notifications/read status.
2. Add append-only audit events.
3. Add PostgreSQL tests for restrictions and retention behavior.

Phase 10 — integration verification:

- migration rollback/replay
- PostgreSQL concurrency tests
- GCash duplicate reference tests
- checkout all-or-nothing reservation tests
- refund cumulative balance tests
- staff location authorization tests
- order status and immutable snapshot tests

## 15. Genuine blockers and deferred decisions

### Genuine initial-schema blockers

None are currently identified. The confirmed redelivery limit and refund lifecycle
provide sufficient core state and history fields for the initial schema.

### Deferred implementation decisions

1. **Just Routing plan limits and resilience policy**
   - The REST request contract is recorded in the confirmed routing requirements
     and was checked against the provider's current official Distance Matrix,
     Geocode, and Authentication references.
   - Do not hard-code a numeric plan quota, caching policy, or retry behavior
     without a separate approved decision. Actual API key values remain backend
     environment secrets and are never stored in the database design.

2. **Failed-refund retry/reprocessing**
   - Deferred. The schema preserves `failed` records and audit history, but no
     automatic retry or reprocessing transition is invented.

3. **Additional staff workflows**
   - Manager-only onboarding, fixed role assignment, temporary-password change,
     session expiry/revocation, immutable role/deactivation history, and the
     Cashier preparation scope is confirmed for the initial release.
     Other staff workflows remain deferred until separately specified.

## 16. Manager reporting implementation

Manager reports use server-side PostgreSQL aggregates over persisted operational
records. The date range is inclusive in Asia/Manila and converted to UTC by the
Laravel controller. Active Managers have approved cross-location access; the
report endpoints reject other roles and do not return customer contact details.

The operational metric definitions are:

| Report | Date basis and inclusion |
|---|---|
| Orders | `orders.submitted_at`; all current statuses, grouped by status and channel, including cancelled/expired |
| Gross completed paid order value | `orders.completed_at`; completed orders whose payment status is paid, partially refunded, or refunded; sum immutable `final_total_snapshot` |
| Net completed paid order value | Same completed-order cohort; subtract all actually completed refunds for those orders, regardless of refund date |
| Refunds issued | `refunds.refunded_at`; only refunds in `refunded` status |
| Product performance | Completed paid order cohort; sum immutable item quantities and `line_total_snapshot`, before order-level promotions and refunds |
| Promotion performance | `promotion_usages.used_at`; historical discount snapshots; canceled/expired orders remain counted as successful-checkout uses |
| Branch/mobile-cart performance | Completed paid order cohort by assigned branch/cart; sum final order snapshots without subtracting refunds |
| Payment status | `orders.submitted_at`; current payment status and original payment amount, not cash flow |
| Refund requests | `refunds.requested_at`; grouped by current status; actual issued amounts use refund completion date separately |
| Inventory movement | `inventory_transactions.occurred_at`; report both ledger `quantity_change` and on-hand before/after delta, separating reservation-only changes |
| Delivery performance | `delivery_attempts.recorded_at`; concluded outcomes only; success rate is successful divided by successful plus failed attempts |

These are operational metrics, not an accounting revenue or cash-flow policy.
Net completed paid order value is a completion-date cohort measure and includes
refunds completed at any later time. Accounting revenue and cash flow remain
unresolved because there is no immutable universal payment-collected timestamp;
payment `updated_at` can change during refund operations.

The dashboard limits grouped tables to 10 rows. CSV exports stream the full
result; PDF exports include at most 100 rows. Report date indexes cover order
submission/completion, promotion usage, inventory occurrence, delivery outcome,
and refund request/completion dates. These indexes are maintained by migration
`2026_12_06_000000_add_manager_reporting_indexes`.

