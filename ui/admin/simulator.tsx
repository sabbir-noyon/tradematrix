import { __, Fragment, h, request, toRequestError, useRef, useState } from './platform';
import type { ModulesProps, RequestError } from './platform';
import { NativeLookup } from './lookup';

type Group = 'retail' | 'standard' | 'vip';
type Mode = 'catalog' | 'fictional';

interface Tier {
    min_qty: number;
    kind: 'percent' | 'amount_off' | 'fixed_price';
    value: string;
}

interface Candidate {
    rule_id: string;
    rule_version: string;
    label: string;
    priority: number;
    specificity: 'variation' | 'product' | 'category' | 'all' | null;
    selected_tier: Tier | null;
    eligible: boolean;
    reason: string;
}

interface Decision {
    mode: Mode;
    group: Group;
    group_source: 'preview' | 'customer';
    product_id: string;
    variation_id: string | null;
    qty: number;
    currency: string;
    decimals: number;
    prices_include_tax: boolean;
    outcome: 'applied' | 'unchanged' | 'rejected';
    reason: string;
    base_unit_price: string | null;
    effective_unit_price: string | null;
    candidates: Candidate[];
    winner: Candidate | null;
    revision: string | null;
}

function groupLabel(group: Group): string {
    if (group === 'standard') return __('Wholesale Standard', 'tradematrix');
    if (group === 'vip') return __('Wholesale VIP', 'tradematrix');
    return __('Retail', 'tradematrix');
}

function reasonLabel(reason: string): string {
    switch (reason) {
        case 'rule_applied': return __('The highest-precedence rule changed the unit price.', 'tradematrix');
        case 'no_matching_rule': return __('No rule matched the inputs.', 'tradematrix');
        case 'retail': return __('Retail uses the native price.', 'tradematrix');
        case 'engine_disabled': return __('Wholesale pricing is disabled.', 'tradematrix');
        case 'native_zero': return __('The native unit price is zero.', 'tradematrix');
        case 'unpriced': return __('WooCommerce has no unit price for this item.', 'tradematrix');
        case 'no_reduction': return __('The winning rule produced no reduction.', 'tradematrix');
        case 'rounded_to_base': return __('The rounded unit price equals the base price.', 'tradematrix');
        case 'capped_at_base': return __('The winning rule cannot raise the base price.', 'tradematrix');
        case 'zero_not_allowed': return __('The winning rule would produce a zero price without consent.', 'tradematrix');
        case 'binding_review_required': return __('Currency or precision requires review.', 'tradematrix');
        case 'membership_unresolved': return __('The selected membership is unresolved.', 'tradematrix');
        case 'storage_unavailable':
        case 'snapshot_incoherent': return __('The current rule snapshot is unavailable.', 'tradematrix');
        case 'invalid_base_price':
        case 'unsupported_precision': return __('Price or currency precision is unsupported.', 'tradematrix');
        case 'invalid_quantity': return __('Quantity is outside the supported range.', 'tradematrix');
        case 'unsupported_product': return __('This product type is unsupported.', 'tradematrix');
        default: return __('The server returned a pricing decision.', 'tradematrix');
    }
}

function candidateReason(candidate: Candidate): string {
    switch (candidate.reason) {
        case 'selected': return __('Selected', 'tradematrix');
        case 'lower_precedence': return __('Lower precedence', 'tradematrix');
        case 'inactive_rule': return __('Inactive', 'tradematrix');
        case 'group_mismatch': return __('Group mismatch', 'tradematrix');
        case 'target_mismatch': return __('Target mismatch', 'tradematrix');
        case 'threshold_not_met': return __('Below minimum quantity', 'tradematrix');
        default: return candidate.eligible ? __('Eligible', 'tradematrix') : __('Ineligible', 'tradematrix');
    }
}

function specificityLabel(level: Candidate['specificity']): string {
    switch (level) {
        case 'variation': return __('Exact variation', 'tradematrix');
        case 'product': return __('Product or parent', 'tradematrix');
        case 'category': return __('Direct category', 'tradematrix');
        case 'all': return __('All products', 'tradematrix');
        default: return '—';
    }
}

function adjustmentLabel(tier: Tier, currency: string): string {
    switch (tier.kind) {
        case 'percent': return `${__('Percentage off', 'tradematrix')} · ${tier.value}%`;
        case 'amount_off': return `${__('Fixed amount off', 'tradematrix')} · ${currency} ${tier.value}`;
        case 'fixed_price': return `${__('Fixed unit price', 'tradematrix')} · ${currency} ${tier.value}`;
    }
}

function DecisionPanel({ decision }: { decision: Decision }) {
    const tier = decision.winner?.selected_tier;
    const currency = decision.currency;
    const outcome = decision.outcome === 'applied'
        ? __('Adjustment applied', 'tradematrix')
        : decision.outcome === 'rejected' ? __('Blocked', 'tradematrix') : __('No price change', 'tradematrix');
    const money = (value: string | null) => value === null ? __('Unavailable', 'tradematrix') : `${currency} ${value}`;

    return (
        <>
            <section className="tmx-panel tmx-inspector tmx-flow" aria-labelledby="tmx-sim-decision">
                <h2 id="tmx-sim-decision">{__('Pricing decision', 'tradematrix')}</h2>
                <strong>{outcome}</strong>
                <p>{reasonLabel(decision.reason)}</p>
                <dl>
                    <dt>{decision.mode === 'catalog' ? __('Native base per unit', 'tradematrix') : __('Fictional base per unit', 'tradematrix')}</dt>
                    <dd>{money(decision.base_unit_price)}</dd>
                    <dt>{__('Simulated price per unit', 'tradematrix')}</dt>
                    <dd><strong>{money(decision.effective_unit_price)}</strong></dd>
                    <dt>{__('Customer group', 'tradematrix')}</dt><dd>{groupLabel(decision.group)}</dd>
                    <dt>{__('Eligibility source', 'tradematrix')}</dt>
                    <dd>{decision.group_source === 'customer' ? __('Customer membership', 'tradematrix') : __('Selected group', 'tradematrix')}</dd>
                    <dt>{__('Quantity', 'tradematrix')}</dt><dd>{decision.qty}</dd>
                    <dt>{__('Winning rule', 'tradematrix')}</dt>
                    <dd>{decision.winner?.label ?? __('None', 'tradematrix')}</dd>
                    {tier && (
                        <>
                            <dt>{__('Tier minimum quantity', 'tradematrix')}</dt><dd>{tier.min_qty}</dd>
                            <dt>{__('Adjustment', 'tradematrix')}</dt><dd>{adjustmentLabel(tier, currency)}</dd>
                        </>
                    )}
                    {decision.revision && <><dt>{__('Pricing revision', 'tradematrix')}</dt><dd>{decision.revision}</dd></>}
                    <dt>{__('Store price entry basis', 'tradematrix')}</dt>
                    <dd>{decision.prices_include_tax ? __('Including tax', 'tradematrix') : __('Excluding tax', 'tradematrix')}</dd>
                </dl>
            </section>
            <section className="tmx-panel tmx-flow tmx-sim-candidates" aria-labelledby="tmx-sim-candidates">
                <h2 id="tmx-sim-candidates">{__('Rule candidates', 'tradematrix')}</h2>
                {decision.candidates.length ? (
                    <div className="tmx-table-region" role="region" aria-labelledby="tmx-sim-candidates" tabIndex={0}>
                        <table>
                            <thead>
                                <tr>
                                    <th scope="col">{__('Rule', 'tradematrix')}</th>
                                    <th scope="col">{__('Priority', 'tradematrix')}</th>
                                    <th scope="col">{__('Target specificity', 'tradematrix')}</th>
                                    <th scope="col">{__('Quantity tier', 'tradematrix')}</th>
                                    <th scope="col">{__('Decision', 'tradematrix')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {decision.candidates.map((candidate) => (
                                    <tr key={candidate.rule_id}>
                                        <th scope="row">{candidate.label}</th>
                                        <td>{candidate.priority}</td>
                                        <td>{specificityLabel(candidate.specificity)}</td>
                                        <td>{candidate.selected_tier?.min_qty ?? '—'}</td>
                                        <td>{candidateReason(candidate)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : <p>{__('The server returned no rule candidates for this outcome.', 'tradematrix')}</p>}
            </section>
        </>
    );
}

export function Simulator({ access, binding, links, lookup }: ModulesProps) {
    const [product, setProduct] = useState('');
    const [variation, setVariation] = useState('');
    const [quantity, setQuantity] = useState('1');
    const [mode, setMode] = useState<Mode>('catalog');
    const [base, setBase] = useState('');
    const [audience, setAudience] = useState<'group' | 'customer'>('group');
    const [group, setGroup] = useState<Group>('standard');
    const [customer, setCustomer] = useState('');
    const [decision, setDecision] = useState<Decision | null>(null);
    const [error, setError] = useState<RequestError | null>(null);
    const [busy, setBusy] = useState(false);
    const running = useRef(false);

    const reset = () => {
        setDecision(null);
        setError(null);
    };

    const selectProduct = (id: string) => {
        setProduct(id);
        setVariation('');
        reset();
    };

    const simulate = async () => {
        if (running.current || !access.rules || (audience === 'customer' && !access.groups)) return;
        const id = /^[1-9][0-9]{0,18}$/;
        const qty = Number(quantity);
        if (!id.test(product) || (variation && !id.test(variation))
            || (audience === 'customer' && !id.test(customer)) || !Number.isInteger(qty) || qty < 1 || qty > 10000) return;
        const data = {
            product_id: product,
            ...(variation ? { variation_id: variation } : {}),
            qty,
            mode,
            ...(audience === 'group' ? { group } : { customer_id: customer }),
            ...(mode === 'fictional' ? { fictional_base: base } : {}),
        };
        running.current = true;
        setBusy(true);
        reset();
        try {
            setDecision(await request<Decision>('/simulate', { method: 'POST', data }));
        } catch (failure) {
            setError(toRequestError(failure));
        } finally {
            running.current = false;
            setBusy(false);
        }
    };

    if (!access.rules) return null;

    return (
        <div className="tmx-layout">
            <section className="tmx-panel tmx-flow" aria-labelledby="tmx-sim-inputs">
                <h2 id="tmx-sim-inputs">{__('Calculation inputs', 'tradematrix')}</h2>
                <p>{__('This read-only tool uses the same pricing calculator as TradeMatrix.', 'tradematrix')}</p>
                {links.products && <p><a href={links.products}>{__('Open WooCommerce Products', 'tradematrix')}</a></p>}
                <form className="tmx-flow" onSubmit={(event) => { event.preventDefault(); void simulate(); }}>
                    <fieldset className="tmx-fields" disabled={busy}>
                        <legend>{__('Product and price source', 'tradematrix')}</legend>
                        <div className="tmx-flow">
                            <label htmlFor="tmx-sim-product">{__('Product ID', 'tradematrix')}
                                <input id="tmx-sim-product" inputMode="numeric" pattern="[1-9][0-9]{0,18}"
                                    required maxLength={19} value={product} onChange={(event) => selectProduct(event.currentTarget.value)} />
                            </label>
                            <NativeLookup kind="products" enabled={!busy && lookup?.products === true} onSelect={selectProduct} />
                        </div>
                        <div className="tmx-flow">
                            <label htmlFor="tmx-sim-variation">{__('Variation ID (optional)', 'tradematrix')}
                                <input id="tmx-sim-variation" inputMode="numeric" pattern="[1-9][0-9]{0,18}"
                                    maxLength={19} value={variation} onChange={(event) => { setVariation(event.currentTarget.value); reset(); }} />
                            </label>
                            <NativeLookup key={product} kind="variations" parentId={product}
                                enabled={!busy && lookup?.products === true && /^[1-9][0-9]{0,18}$/.test(product)}
                                onSelect={(id) => { setVariation(id); reset(); }} />
                        </div>
                        <label htmlFor="tmx-sim-qty">{__('Quantity', 'tradematrix')}
                            <input id="tmx-sim-qty" type="number" min={1} max={10000} step={1} required value={quantity}
                                onChange={(event) => { setQuantity(event.currentTarget.value); reset(); }} />
                        </label>
                        <label htmlFor="tmx-sim-mode">{__('Price source', 'tradematrix')}
                            <select id="tmx-sim-mode" value={mode} onChange={(event) => { setMode(event.currentTarget.value as Mode); reset(); }}>
                                <option value="catalog">{__('Current WooCommerce catalog price', 'tradematrix')}</option>
                                <option value="fictional">{__('Fictional price', 'tradematrix')}</option>
                            </select>
                        </label>
                        {mode === 'fictional' && (
                            <label htmlFor="tmx-sim-base">{__('Fictional base price', 'tradematrix')} {binding && `(${binding.currency})`}
                                <input id="tmx-sim-base" inputMode="decimal" required pattern="(?:0|[1-9][0-9]{0,5})(?:[.][0-9]{1,3})?"
                                    maxLength={10} aria-describedby="tmx-sim-decimal" value={base}
                                    onChange={(event) => { setBase(event.currentTarget.value); reset(); }} />
                                <small id="tmx-sim-decimal">{__('Enter an ungrouped decimal using a period. The store’s configured precision applies.', 'tradematrix')}</small>
                            </label>
                        )}
                    </fieldset>
                    <fieldset className="tmx-fields" disabled={busy}>
                        <legend>{__('Customer context', 'tradematrix')}</legend>
                        {access.groups && (
                            <label htmlFor="tmx-sim-audience">{__('Eligibility source', 'tradematrix')}
                                <select id="tmx-sim-audience" value={audience}
                                    onChange={(event) => { setAudience(event.currentTarget.value as 'group' | 'customer'); reset(); }}>
                                    <option value="group">{__('Choose a group', 'tradematrix')}</option>
                                    <option value="customer">{__('Read a customer’s membership', 'tradematrix')}</option>
                                </select>
                            </label>
                        )}
                        {audience === 'customer' ? (
                            <div className="tmx-flow">
                                <label htmlFor="tmx-sim-customer">{__('Customer user ID', 'tradematrix')}
                                    <input id="tmx-sim-customer" inputMode="numeric" pattern="[1-9][0-9]{0,18}"
                                        required maxLength={19} value={customer} onChange={(event) => { setCustomer(event.currentTarget.value); reset(); }} />
                                </label>
                                <NativeLookup kind="users" enabled={!busy && lookup?.users === true}
                                    onSelect={(id) => { setCustomer(id); reset(); }} />
                            </div>
                        ) : (
                            <label htmlFor="tmx-sim-group">{__('Pricing group', 'tradematrix')}
                                <select id="tmx-sim-group" value={group} onChange={(event) => { setGroup(event.currentTarget.value as Group); reset(); }}>
                                    <option value="retail">{groupLabel('retail')}</option>
                                    <option value="standard">{groupLabel('standard')}</option>
                                    <option value="vip">{groupLabel('vip')}</option>
                                </select>
                            </label>
                        )}
                    </fieldset>
                    <div className="tmx-actions">
                        <button type="submit" className="tmx-primary" disabled={busy}>{__('Run simulation', 'tradematrix')}</button>
                    </div>
                </form>
                <div role="status">{busy ? __('Calculating pricing…', 'tradematrix') : decision ? __('Result ready.', 'tradematrix') : ''}</div>
                {error && <p className="tmx-notice" role="alert">{error.message}</p>}
            </section>
            {decision
                ? <DecisionPanel decision={decision} />
                : <aside className="tmx-panel tmx-inspector tmx-flow">
                    <h2>{__('Decision trace', 'tradematrix')}</h2>
                    <p>{__('Run a simulation to see the base price, applicable rule and unit price returned by the calculator.', 'tradematrix')}</p>
                    <p>{__('Results are for merchant review and do not authorize checkout.', 'tradematrix')}</p>
                </aside>}
        </div>
    );
}
