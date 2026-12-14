# TradeMatrix foundation API

Administrators access the `tradematrix/v1` namespace through WordPress REST authentication. Cookie-authenticated requests use the WordPress REST nonce. Successful responses are private and carry `no-store`. There are no anonymous rule or membership routes.

## Rules and settings

| Route | Method | Request |
| --- | --- | --- |
| `/rules` | GET | Optional `page`, `per_page` up to 100, `status` and `search`. |
| `/rules/{id}` | GET | Rule ID in the path. |
| `/rules` | POST | `epoch`, `request_id` and `rule`. |
| `/rules/{id}` | PATCH | `epoch`, `request_id`, `expected_version` and `rule`. |
| `/rules/{id}/clone` | POST | `epoch`, `request_id`, `expected_version` and optional `label`. |
| `/rules/{id}/enable`, `/disable` or `/archive` | POST | `epoch`, `request_id` and `expected_version`. |
| `/settings` | GET | Read the epoch, revision, binding, review state and boolean observation_pending. |
| `/settings` | PATCH | `epoch`, `request_id`, `expected_revision` and `settings`. |

Rules require `manage_woocommerce` and the assigned `tmx_manage_rules` capability. Installation grants it to administrators. An administrator may explicitly delegate this scoped capability to a shop manager. Settings require an administrator and `tmx_manage_settings`.

Send a JSON object for mutations. The `rule` contains `label`, `status`, `priority`, `groups`, `target`, `mode`, `allow_zero` and `tiers`. Use `draft`, `active` or `disabled` for a writable status. Archive is terminal. A clone starts in draft. Use `all` or a list of distinct `standard` and `vip` groups. The `target` takes a `type` of `all`, `product` or `category` and an `ids` array. Product IDs may identify simple products, variable products or variations. An all-target rule uses an empty IDs array. A `flat` rule has one tier starting at quantity one, and a `tiered` rule accepts unique thresholds. A tier has integer `min_qty`, `kind` of `percent`, `amount_off` or `fixed_price`, and a canonical decimal string `value`. IDs and revision/version fields use positive decimal strings.

Settings accepts `enabled` as a boolean and `acknowledge_binding` with a three-letter `currency` and supported integer `decimals`. Resolve incompatible active fixed-money rules before acknowledging a changed binding. Acknowledgement keeps the configuration disabled until a separate enable operation. The effective pricing behavior remains native WooCommerce at every setting.

Take the current epoch from a read and generate a UUID for each mutation. A retry of the same intent reuses the same UUID, epoch and payload. A committed receipt returns the original stable resource/version/revision even when the resource has progressed. Conflict responses require a fresh read. A 503 with an uncertain result requires retry with the same request ID or operator inspection, preserving the original operation identity.


The rule list and detail responses include `current_binding` with the live verified currency and decimal precision, or `null` when the WooCommerce value cannot be verified against the primary database. The merchant workspace supplies an `expected_binding` object with exact `currency` and `decimals` on fixed-money creates and edits. An uncommitted operation with a different current binding returns `409 tmx_rule_binding_conflict`. Review the current binding and fixed amounts before issuing a new save. The precondition runs inside the existing locked mutation after any exact receipt match, so an exact committed retry can still return its prior result if the currency or decimal precision later changes. The expectation is part of the request digest. Legacy callers omitting the field retain their existing operation digest and save behavior.


## Monetary binding observation

Currency and price-decimal changes through the normal WordPress option APIs
reserve a durable observation before the native SQL write. The reservation
advances the pricing revision, disables pricing and requires review. A matching
native completion hook confirms the value on the primary database, clears the
reservation and advances the revision again. A change followed by reversal
retains the review requirement. WordPress compares option values before SQL.
For unchanged precision, the observer preserves the existing scalar type when
WooCommerce's integer sanitizer result has exactly the same stored bytes.
Same-value calls and changes rejected by
pre-update filters do not reach the reservation. If TradeMatrix cannot verify
the reservation, its pre-write hook stops the option write.

A pending observation blocks acknowledgement and enabling. Settings and
pricing eligibility compare the effective WooCommerce values with direct
reads of the two persisted options. If a native write fails or its request
stops before completion, drain all prior option writers, including CLI,
scheduled jobs and web requests. Inspect the observation after draining:

    wp --user=<administrator> tradematrix binding-status

Use the observed revision and token to reconcile:

    wp --user=<administrator> tradematrix reconcile-binding --expected-revision=<revision> --expected-token=<token> --writers-stopped

The command preserves the original binding, keeps pricing disabled and
requires a fresh acknowledgement. If reconciliation has an uncertain
outcome, inspect status before retrying. Keep prior writers stopped
throughout recovery. The drain flag is an operator attestation.

Changes made through direct SQL, through code that bypasses the option hooks,
or while TradeMatrix is inactive are outside observation. True reactivation
forces review. Dynamic filters can change the effective binding without an
option write. A detected discrepancy fails closed, while a transient
unsupported change and reversal may leave no durable observation. Keep
unsupported writers out of deployment and recovery windows.

## Managed memberships

`GET /customers/{id}/group` reads membership and an opaque token for an eligible customer. `PATCH /customers/{id}/group` takes `epoch`, `request_id` (UUID v4), `membership_token` and `group` (`none`, `standard` or `vip`). It requires an administrator with `tmx_manage_groups` and native object-level edit/promote permissions. The target must be an eligible customer or subscriber with ordinary capabilities. Assignments retain the customer's unrelated roles and change only the managed membership. The same operation UUID can return a durable result after the subject has changed.

A pending journal reservation survives database session loss. Ordinary requests cannot take over a pending subject. If an operation becomes pending, stop or drain every worker capable of modifying that subject, including the original worker. An authorized administrator can then run the following with WP-CLI using the correct site:

```sh
wp --user=<administrator> tradematrix reconcile-group <customer-id> --writers-stopped
```

The command settles only a matching applied or unchanged role state. Partial or conflicting state remains pending for operator investigation. Keep other role tools and user edits for the subject out of the reconciliation window. The advisory lock serializes TradeMatrix writers and cannot fence an unrelated WordPress role writer.

After restoring a database, keep writers stopped, check restored rule and role data, reconcile pending subjects, and deliberately rotate the restore epoch before admitting requests:

```sh
wp --user=<administrator> tradematrix rotate-epoch --expected-revision=<revision> --writers-stopped
```

Epoch rotation advances the revision and disables configuration pending binding review. A restored site's old epoch is no longer valid for writes after rotation.
