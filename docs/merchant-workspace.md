# TradeMatrix merchant workspace

Open **TradeMatrix** in WordPress administration. The workspace uses the store's current WordPress session and capabilities. It loads its React bindings, REST client and translations from WordPress.

- **Pricing rules** supports the existing search, status and pagination filters. Select a rule to see its native target IDs, eligibility, priority and tiers. Create, edit, clone, enable, disable and archive rules through the authorized REST interface. A rule's enabled status is separate from the store's pricing configuration.
- **Customer groups** lets an eligible administrator read and change one eligible WordPress customer or subscriber's managed membership. Retail means no managed wholesale group.
- **Pricing simulator** runs the PHP pricing evaluator with an authorized group or customer context and a native catalog or fictional base amount. It does not write store data.
- **Settings** lets eligible administrators review binding and engine status, acknowledge the verified current WooCommerce monetary binding or disable existing pricing configuration. This workspace supplies no control for activating the store's pricing engine.

Native lookups are available only to actors with the relevant WordPress or WooCommerce access. They show small result sets with only identifiers and minimal labels. Users with an eligible TradeMatrix capability can still enter canonical object IDs. The TradeMatrix service checks each operation and object independently.

Fixed tiers use exact decimal strings. On a stale rule, review the current version and explicitly keep or discard the draft. When currency or precision changed while a fixed amount was open, review the old and new binding and confirm the amounts before the next save. An uncertain save retains its operation identity for retry in the tab. If the page has already closed, reconcile through the persisted record before trying a new operation.

## First review

1. In **Settings**, confirm the displayed store currency and precision. Leave the store's engine disabled while configuring or reviewing its rules.
2. In **Pricing rules**, create a draft against a synthetic product or variation. Enter the target IDs returned by the catalog lookup. A tier's minimum is a quantity threshold for all eligible units of that specific purchasable item.
3. In **Customer groups**, find an eligible synthetic customer. Assign a group only when operating a permitted test site. Read the result before attempting another change. A pending assignment requires reconciliation before it can be retried.
4. In **Pricing simulator**, choose the catalog or fictional amount, enter the item and quantity, and inspect the server's result. The decision shows the current store and eligibility state, including disabled pricing. This operation neither saves the rule nor creates an order.

## Build and checks

Use Node.js 22 and npm. From the plugin's Git checkout, run:

```sh
npm ci
npm run check:types
npm test
npm run build
```

The build emits `build/admin.js` and `build/admin.css`. Include both in plugin packages. PHP checks and dependencies are unchanged. No Node runtime is needed for the installed plugin. Rebuild the two assets when updating the TypeScript or CSS sources.
