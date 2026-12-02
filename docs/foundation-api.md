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
| `/settings` | GET | Read the epoch, revision, binding, and review state. |
| `/settings` | PATCH | `epoch`, `request_id`, `expected_revision` and `settings`. |

Rules require `manage_woocommerce` and the assigned `tmx_manage_rules` capability. Installation grants it to administrators. An administrator may explicitly delegate this scoped capability to a shop manager. Settings require an administrator and `tmx_manage_settings`.

Send a JSON object for mutations. The `rule` contains `label`, `status`, `priority`, `groups`, `target`, `mode`, `allow_zero` and `tiers`. Use `draft`, `active` or `disabled` for a writable status. Archive is terminal. A clone starts in draft. Use `all` or a list of distinct `standard` and `vip` groups. The `target` takes a `type` of `all`, `product` or `category` and an `ids` array. Product IDs may identify simple products, variable products or variations. An all-target rule uses an empty IDs array. A `flat` rule has one tier starting at quantity one, and a `tiered` rule accepts unique thresholds. A tier has integer `min_qty`, `kind` of `percent`, `amount_off` or `fixed_price`, and a canonical decimal string `value`. IDs and revision/version fields use positive decimal strings.

Settings accepts `enabled` as a boolean and `acknowledge_binding` with a three-letter `currency` and supported integer `decimals`. Resolve incompatible active fixed-money rules before acknowledging a changed binding. Acknowledgement keeps the configuration disabled until a separate enable operation. The effective pricing behavior remains native WooCommerce at every setting.

Take the current epoch from a read and generate a UUID for each mutation. A retry of the same intent reuses the same UUID, epoch and payload. A committed receipt returns the original stable resource/version/revision even when the resource has progressed. Conflict responses require a fresh read. A 503 with an uncertain result requires retry with the same request ID or operator inspection, preserving the original operation identity.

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
