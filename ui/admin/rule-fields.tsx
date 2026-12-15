import { __, h, useRef, useState } from './platform';
import type { ModulesProps } from './platform';
import { NativeLookup } from './lookup';

export type RuleStatus = 'draft' | 'active' | 'disabled' | 'archived';
type EditableStatus = Exclude<RuleStatus, 'archived'>;
type AdjustmentKind = 'percent' | 'amount_off' | 'fixed_price';
type TargetType = 'all' | 'product' | 'category';
type Mode = 'flat' | 'tiered';
type Group = 'standard' | 'vip';
type Binding = ModulesProps['binding'];

export interface RuleBody {
	label: string;
	status: RuleStatus;
	priority: number;
	groups: 'all' | Group[];
	target: {type: TargetType; ids: string[]};
	mode: Mode;
	allow_zero: boolean;
	tiers: {min_qty: number; kind: AdjustmentKind; value: string}[];
}

export interface RuleDetail {
	id: string;
	version: string;
	binding: Binding;
	body: RuleBody;
}

interface TierInput {
	key: number;
	quantity: string;
	kind: AdjustmentKind;
	value: string;
}

export interface RuleDraft {
	label: string;
	status: EditableStatus;
	priority: string;
	standard: boolean;
	vip: boolean;
	target: TargetType;
	targetIds: string;
	mode: Mode;
	allowZero: boolean;
	tiers: TierInput[];
}

type InvalidField = 'label' | 'priority' | 'groups' | 'targets' | 'tiers' | 'binding';

export interface FieldError {
	field: InvalidField;
	message: string;
}

const kinds: AdjustmentKind[] = ['percent', 'amount_off', 'fixed_price'];

export function statusLabel(status: RuleStatus): string {
	const labels: Record<RuleStatus, string> = {
		draft: __('Draft'),
		active: __('Active'),
		disabled: __('Disabled'),
		archived: __('Archived'),
	};
	return labels[status];
}

function kindLabel(kind: AdjustmentKind): string {
	const labels: Record<AdjustmentKind, string> = {
		percent: __('Percentage off'),
		amount_off: __('Fixed amount off'),
		fixed_price: __('Fixed unit price'),
	};
	return labels[kind];
}

function targetLabel(type: TargetType): string {
	const labels: Record<TargetType, string> = {
		all: __('All products'),
		product: __('Products and variations'),
		category: __('Product categories'),
	};
	return labels[type];
}

export function bindingLabel(binding: Binding): string {
	return binding ? binding.currency + ' · ' + binding.decimals + ' ' + __('decimal places') : __('Unavailable');
}

function groupLabel(groups: RuleBody['groups']): string {
	if (groups === 'all' || groups.length === 2) {
		return __('Standard and VIP');
	}
	return groups[0] === 'standard' ? __('Standard') : __('VIP');
}

export function createDraft(body?: RuleBody): RuleDraft {
	return {
		label: body?.label ?? '',
		status: body && body.status !== 'archived' ? body.status : 'draft',
		priority: body ? String(body.priority) : '0',
		standard: body ? body.groups === 'all' || body.groups.includes('standard') : true,
		vip: body ? body.groups === 'all' || body.groups.includes('vip') : true,
		target: body?.target.type ?? 'all',
		targetIds: body?.target.ids.join(', ') ?? '',
		mode: body?.mode ?? 'flat',
		allowZero: body?.allow_zero ?? false,
		tiers: body?.tiers.map((tier, index) => ({
			key: index + 1,
			quantity: String(tier.min_qty),
			kind: tier.kind,
			value: tier.value,
		})) ?? [{key: 1, quantity: '1', kind: 'percent', value: ''}],
	};
}

function canonicalId(value: string): boolean {
	return /^[1-9][0-9]{0,18}$/.test(value) && (value.length < 19 || value <= '9223372036854775807');
}

function canonicalAmount(value: string, kind: AdjustmentKind, scale: number): boolean {
	if (value.trim() !== value || !/^(0|[1-9][0-9]{0,5})(\.[0-9]{1,3})?$/.test(value)) {
		return false;
	}
	const [whole, fraction = ''] = value.split('.');
	if (kind !== 'percent') {
		return fraction.length <= scale;
	}
	return fraction.length <= 2
		&& (whole.length < 3 || (whole === '100' && !/[1-9]/.test(fraction)));
}

export function formatRule(draft: RuleDraft, binding: Binding): {rule: RuleBody} | {error: FieldError} {
	const label = draft.label.trim();
	const priority = Number(draft.priority);
	const groups: Group[] = [];
	const ids = draft.target === 'all' ? [] : draft.targetIds.trim().split(/[\s,]+/).filter(Boolean);
	const tiers = draft.tiers.map((row) => ({
		min_qty: draft.mode === 'flat' ? 1 : Number(row.quantity),
		kind: row.kind,
		value: row.value,
	}));

	if (label === '' || Array.from(label).length > 120 || /\p{C}/u.test(label)) {
		return {error: {field: 'label', message: __('Enter a rule name with up to 120 printable characters.')}};
	}
	if (!/^-?\d+$/.test(draft.priority) || !Number.isInteger(priority) || priority < -32768 || priority > 32767) {
		return {error: {field: 'priority', message: __('Enter a whole-number priority between −32768 and 32767.')}};
	}
	if (draft.standard) {
		groups.push('standard');
	}
	if (draft.vip) {
		groups.push('vip');
	}
	if (groups.length === 0) {
		return {error: {field: 'groups', message: __('Select at least one customer group.')}};
	}
	if ((draft.target !== 'all' && ids.length === 0) || ids.length > 100 || ids.some((id) => !canonicalId(id))
		|| new Set(ids).size !== ids.length) {
		return {error: {field: 'targets', message: __('Enter between 1 and 100 unique object IDs as positive whole numbers.')}};
	}
	if (tiers.length < 1 || tiers.length > 20 || (draft.mode === 'flat' && tiers.length !== 1)) {
		return {error: {field: 'tiers', message: __('Use one tier for flat pricing or up to 20 for quantity pricing.')}};
	}
	if ((draft.mode === 'tiered' && draft.tiers.some((row) => !/^\d+$/.test(row.quantity)))
		|| tiers.some((tier) => !Number.isInteger(tier.min_qty) || tier.min_qty < 1 || tier.min_qty > 10000)
		|| new Set(tiers.map((tier) => tier.min_qty)).size !== tiers.length) {
		return {error: {field: 'tiers', message: __('Use a different whole-number threshold from 1 to 10000 for every tier.')}};
	}
	const scale = binding?.decimals ?? -1;
	if (tiers.some((tier) => tier.kind !== 'percent') && ![0, 2, 3].includes(scale)) {
		return {error: {field: 'binding', message: __('Verify the current store currency and precision before saving fixed money.')}};
	}
	if (tiers.some((tier) => !canonicalAmount(tier.value, tier.kind, scale))) {
		return {error: {field: 'tiers', message: __('Use decimals within the store precision and percentages from 0 to 100 with up to two decimal places.')}};
	}
	return {rule: {
		label,
		status: draft.status,
		priority,
		groups: groups.length === 2 ? 'all' : groups,
		target: {type: draft.target, ids},
		mode: draft.mode,
		allow_zero: draft.allowZero,
		tiers,
	}};
}

export function RuleSnapshot({rule}: {rule: RuleDetail}) {
	const {body} = rule;
	return (
		<div className="tmx-flow">
			<dl className="tmx-definition">
				<dt>{__('Name')}</dt><dd>{body.label}</dd>
				<dt>{__('Rule ID')}</dt><dd>{rule.id}</dd>
				<dt>{__('Version')}</dt><dd>{rule.version}</dd>
				<dt>{__('Status')}</dt><dd>{statusLabel(body.status)}</dd>
				<dt>{__('Priority')}</dt><dd>{body.priority}</dd>
				<dt>{__('Eligibility')}</dt><dd>{groupLabel(body.groups)}</dd>
				<dt>{__('Target')}</dt><dd>{targetLabel(body.target.type)}{body.target.ids.length > 0 && ' · ' + body.target.ids.join(', ')}</dd>
				<dt>{__('Fixed amount binding')}</dt><dd>{rule.binding ? bindingLabel(rule.binding) : __('Percent only')}</dd>
				<dt>{__('Zero price')}</dt><dd>{body.allow_zero ? __('Permitted') : __('Guarded')}</dd>
			</dl>
			<ol>
				{body.tiers.map((tier) => (
					<li key={tier.min_qty}>
						{tier.min_qty}: {kindLabel(tier.kind)} · <span className="tmx-money">{tier.value}{tier.kind === 'percent' ? '%' : ' ' + (rule.binding?.currency ?? '')}</span>
					</li>
				))}
			</ol>
		</div>
	);
}

interface FieldsProps {
	draft: RuleDraft;
	update(next: RuleDraft): void;
	binding: Binding;
	links: ModulesProps['links'];
	lookup: ModulesProps['lookup'];
	disabled: boolean;
	error: FieldError | null;
}

export function RuleFields({draft, update, binding, links, lookup, disabled, error}: FieldsProps) {
	const [variationParent, setVariationParent] = useState('');
	const nextKey = useRef(Math.max(...draft.tiers.map((row) => row.key)) + 1);
	const setTier = (key: number, patch: Partial<TierInput>) => {
		update({...draft, tiers: draft.tiers.map((row) => row.key === key ? {...row, ...patch} : row)});
	};
	const changeMode = (mode: Mode) => {
		update({...draft, mode});
	};
	const addTier = () => {
		const last = draft.tiers[draft.tiers.length - 1];
		const quantity = Number(last.quantity);
		const newQuantity = Number.isInteger(quantity) && quantity < 10000
			? String(Math.max(1, quantity + 1)) : '';
		const key = Math.max(nextKey.current, ...draft.tiers.map((row) => row.key + 1));
		nextKey.current = key + 1;
		update({...draft, tiers: [...draft.tiers, {key, quantity: newQuantity, kind: last.kind, value: ''}]});
	};
	const appendTarget = (id: string) => {
		if (!canonicalId(id)) {
			return;
		}
		const ids = draft.targetIds.trim().split(/[\s,]+/).filter(Boolean);
		if (!ids.includes(id) && ids.length < 100) {
			update({...draft, targetIds: [...ids, id].join(', ')});
		}
	};
	const invalid = (field: InvalidField, helpId?: string) => {
		if (error?.field !== field) {
			return {'aria-describedby': helpId};
		}
		return {
			'aria-invalid': true as const,
			'aria-describedby': helpId ? helpId + ' tmx-rule-validation' : 'tmx-rule-validation',
		};
	};
	const productTarget = draft.target === 'product';
	const lookupAllowed = productTarget ? lookup?.products : lookup?.categories;
	const nativeLink = productTarget ? links.products : links.categories;

	return (
		<div className="tmx-flow">
			<fieldset className="tmx-flow" disabled={disabled}>
				<legend>{__('Rule policy')}</legend>
				<div className="tmx-fields">
					<label>
						{__('Rule name')}
						<input required maxLength={120} value={draft.label} onChange={(event) => update({...draft, label: event.currentTarget.value})} {...invalid('label')} />
					</label>
					<label>
						{__('Priority')}
						<input type="number" required min={-32768} max={32767} step={1} value={draft.priority} onChange={(event) => update({...draft, priority: event.currentTarget.value})} {...invalid('priority')} />
					</label>
				</div>
				<fieldset>
					<legend>{__('Eligible customer groups')}</legend>
					<label><input type="checkbox" checked={draft.standard} onChange={(event) => update({...draft, standard: event.currentTarget.checked})} {...invalid('groups')} /> {__('Standard')}</label>
					<label><input type="checkbox" checked={draft.vip} onChange={(event) => update({...draft, vip: event.currentTarget.checked})} {...invalid('groups')} /> {__('VIP')}</label>
				</fieldset>
			</fieldset>
			<fieldset className="tmx-flow" disabled={disabled}>
				<legend>{__('Targeting')}</legend>
				<label>
					{__('Target type')}
					<select value={draft.target} onChange={(event) => update({...draft, target: event.currentTarget.value as TargetType, targetIds: ''})}>
						<option value="all">{targetLabel('all')}</option>
						<option value="product">{targetLabel('product')}</option>
						<option value="category">{targetLabel('category')}</option>
					</select>
				</label>
				{draft.target !== 'all' && (
					<div className="tmx-flow">
						<label>
							{productTarget ? __('Product and variation IDs') : __('Product category IDs')}
							<textarea rows={2} required value={draft.targetIds} onChange={(event) => update({...draft, targetIds: event.currentTarget.value})} {...invalid('targets', 'tmx-rule-target-help')} />
						</label>
						<p id="tmx-rule-target-help">{productTarget ? __('Separate IDs with commas. Product variations use their own IDs.') : __('Separate category IDs with commas.')}</p>
						{lookupAllowed && <NativeLookup key={draft.target} kind={productTarget ? 'products' : 'categories'} enabled onSelect={appendTarget} />}
						{productTarget && lookupAllowed && (
							<details>
								<summary>{__('Find a variation by parent product')}</summary>
								<label>
									{__('Parent product ID')}
									<input inputMode="numeric" value={variationParent} maxLength={19} onChange={(event) => setVariationParent(event.currentTarget.value)} />
								</label>
								{canonicalId(variationParent) && <NativeLookup kind="variations" enabled parentId={variationParent} onSelect={appendTarget} />}
							</details>
						)}
						{nativeLink && <p><a href={nativeLink} target="_blank" rel="noopener noreferrer">{productTarget ? __('Open WooCommerce products (new tab)') : __('Open WooCommerce categories (new tab)')}</a></p>}
					</div>
				)}
			</fieldset>
			<fieldset className="tmx-flow" disabled={disabled}>
				<legend>{__('Pricing')}</legend>
				<label>
					{__('Pricing mode')}
					<select value={draft.mode} onChange={(event) => changeMode(event.currentTarget.value as Mode)}>
						<option value="flat">{__('Flat pricing')}</option>
						<option value="tiered">{__('Quantity tiers')}</option>
					</select>
				</label>
				<p>{__('Each quantity break applies to the quantity of the exact purchasable item.')}</p>
				{draft.mode === 'flat' && draft.tiers.length > 1 && <p>{__('Remove extra tiers to use flat pricing.')}</p>}
				{draft.tiers.map((row, index) => (
					<fieldset key={row.key} className="tmx-rule-tier">
						<legend>{__('Tier')} {index + 1}</legend>
						<div className="tmx-fields">
							{draft.mode === 'tiered' && (
								<label>
									{__('Minimum quantity')}
									<input type="number" required min={1} max={10000} step={1} value={row.quantity} onChange={(event) => setTier(row.key, {quantity: event.currentTarget.value})} {...invalid('tiers')} />
								</label>
							)}
							<label>
								{__('Adjustment')}
								<select value={row.kind} onChange={(event) => setTier(row.key, {kind: event.currentTarget.value as AdjustmentKind})}>
									{kinds.map((kind) => <option key={kind} value={kind}>{kindLabel(kind)}</option>)}
								</select>
							</label>
							<label>
								{row.kind === 'percent' ? __('Percentage') : __('Amount') + (binding ? ' (' + binding.currency + ')' : '')}
								<input type="text" inputMode="decimal" required value={row.value} maxLength={10} onChange={(event) => setTier(row.key, {value: event.currentTarget.value})} {...invalid('tiers')} />
							</label>
						</div>
						{draft.tiers.length > 1 && (
							<button type="button" className="button" aria-label={__('Remove tier') + ' ' + (index + 1)} onClick={() => update({...draft, tiers: draft.tiers.filter((tier) => tier.key !== row.key)})}>
								{__('Remove tier')}
							</button>
						)}
					</fieldset>
				))}
				{draft.mode === 'tiered' && <button type="button" className="button" disabled={draft.tiers.length >= 20} onClick={addTier}>{__('Add tier')}</button>}
				<label>
					<input type="checkbox" checked={draft.allowZero} onChange={(event) => update({...draft, allowZero: event.currentTarget.checked})} />
					{' '}{__('Allow this rule to produce a zero unit price')}
				</label>
				{draft.allowZero && <p className="tmx-notice">{__('This rule may reduce the unit price to zero for eligible customers.')}</p>}
			</fieldset>
		</div>
	);
}
