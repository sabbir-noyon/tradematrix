# Core pricing and administrative simulation

The pricing domain accepts a frozen context and a validated rule snapshot. It never reads WordPress, WooCommerce, sessions, or the clock. A context identifies the exact purchasable item and, for a variation, its parent and the parent's direct categories. Adapters supply the active native catalog price and the total integer quantity for that exact item.

## Calculation

- Currency scales are 0, 2, or 3. Canonical nonnegative decimal strings convert to signed 64-bit minor units with a maximum of six whole digits. Percentages convert to integer basis points. Percentage results round half up once at the final unit-price scale.
- Rule inputs reject surplus digits. The WooCommerce adapter can remove up to 12 fractional digits of native padding when every digit beyond the store scale is zero. Empty native prices remain unpriced, while zero remains a valid price.
- The evaluator selects the highest eligible tier per active rule, then ranks rules by descending priority, exact variation, product or parent, direct category, all products, and ascending rule ID. A no-op winner, including a blocked zero-price outcome, ends evaluation. Native sale prices are part of the supplied base and cap any rule price.
- All units receive the selected price. Quantity is bounded to 1–10,000 per exact item. The `Quantity` helper checks split-line integer sums for an item already grouped by its identity. Monetary extension and addition use checked integer arithmetic. Future WooCommerce adapters must account for native quantity normalization before accepting cart quantities.
- Wholesale decisions fail closed when the rule snapshot is unavailable or incoherent, membership is unresolved, or currency or precision needs review. An intentionally disabled engine and retail use separate outcomes.

## Administrative simulation

`POST /wp-json/tradematrix/v1/simulate` uses the same evaluator. WordPress authenticates the request. Users with the scoped rule capability and WooCommerce management permission can preview a group. Customer-specific requests additionally require authorized group and native object permissions, an eligible target, and a stable, settled membership.

Send a JSON object with `product_id` as a positive decimal string, optional `variation_id` as a positive decimal string belonging to that parent, integer `qty`, and `mode` equal to `catalog` or `fictional`. Supply exactly one of `group` (`retail`, `standard`, `vip`) or `customer_id`. Use `fictional_base` only in fictional mode. It is required in that mode and must be a canonical decimal string at the current store scale.

The response identifies the mode, customer group or preview, currency, tax basis, exact item, quantity and evaluation time. It includes rule candidates and their eligibility, tiers, precedence, selected rule and version, the current revision and epoch, the base, and the resulting price or a rejection reason. Successful results are private and non-cacheable.

Catalog mode uses a fresh native product instance and reads its active edit-context price. Simulation leaves rule data, roles, catalog prices, carts, and orders untouched. A currency or precision mismatch, pending observation, or required review blocks wholesale evaluation. On an active single-site installation, TradeMatrix reserves an observation before a native WordPress option write and confirms the resulting value on the primary database. A supported change followed by a reversal still requires review. See the [monetary binding and recovery contract](foundation-api.md#monetary-binding-observation) for the operator procedure.

Direct database changes and other writes outside the WordPress option hooks fall outside durable observation. When values disagree, pricing fails closed. A transient change outside the hooks can reverse before a discrepancy is detected.
