# WooCommerce cart integration

TradeMatrix can calculate isolated, local cart previews through the native
Classic cart and Store API. Preview registration requires WordPress's
`local` environment, a numeric loopback home URL and
`TRADEMATRIX_LOCAL_CART_PREVIEW === true`. Leave the constant unset outside
an isolated test store. The pricing engine still requires ordinary
authenticated settings enablement and valid monetary binding.

## Pricing authority

The shared catalog adapter constructs a new product object through the native
WooCommerce data store, independent of the product factory instance cache.
It reads active edit-context prices and the directly assigned categories of
the product or variation parent. WooCommerce's native sale process remains
responsible for the stored active price. The cart adapter never saves product
objects or writes catalog price or sale metadata.

A shopper's WordPress identity must match the WooCommerce session. The
verified primary checks current capabilities and the membership journal.
Only eligible Standard and VIP customers can receive wholesale decisions.
An eligible account with both managed roles uses VIP. A cart bearer token
cannot grant authenticated wholesale pricing. Unresolved authority holds
the cart and restores native amounts where they can be verified.

The service aggregates integer quantities for each exact purchasable ID. It
evaluates one validated rule snapshot at one time, checks native and effective
extensions and totals, and rechecks shopper identity, subject revision,
pricing revision, epoch and monetary binding before application. Adjustments
apply to isolated line objects only after every line is prepared. When
wholesale no longer applies, previously affected lines use fresh native
amounts. WooCommerce still calculates tax, coupons, shipping, fees and
payable totals.

Classic form input and matching Store API requests are inspected before
native quantity normalization. Unsupported raw input prevents a resulting
cart from gaining wholesale authority, even when normalization produces an
integer. The supported writers are native Classic add and cart update forms
and the observed Store API cart operations. Third-party calls that supply
only an already-normalized quantity cannot attest to the original input.
They must stay outside reviewed checkout until their write boundary has
been verified. Retained markers are
bounded version flags in native session state and cart lines. This includes
the native guest-session clone, which copies cart contents but omits custom
session keys. No rule, shopper, quote or mutable pricing object is stored in
those markers.

## Checkout boundary

An affected preview cannot place or pay for an order through Classic checkout
or the standard Store API Checkout callback. The guard runs before creation
or draft/retry line copying and defends the subsequent native validation
boundary. A previously affected cart retains the restriction after a rule,
membership or settings change. Store API preview responses use private,
no-store cache controls, and native cart session totals are invalidated for
affected carts so a new request recalculates current prices.

Turning off price previews while TradeMatrix remains active preserves the
checkout hold on a cart that carries the previously affected marker. An
inactive plugin cannot enforce its checkout hooks. Before temporarily
deactivating TradeMatrix on a store with affected sessions, place both
checkout channels into maintenance and drain active checkout requests.
Reconcile any outstanding order attempts and verify restored native totals
before reopening checkout.

The preview leaves unaffected native retail checkout and placed-order data
with WooCommerce. Native checkout draft rejection remains in force on
existing-order pay paths. Presented quote verification, payment retries,
third-party checkout extensions, historical audit, public display pricing
and compatibility claims require separate native checkout verification.
