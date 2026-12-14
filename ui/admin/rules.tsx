import { __, Fragment, h, operationId, request, toRequestError, useEffect, useRef, useState } from './platform';
import type { ModulesProps, RequestError } from './platform';
import { bindingLabel, createDraft, formatRule, RuleFields, RuleSnapshot, statusLabel } from './rule-fields';
import type { FieldError, RuleDetail, RuleDraft, RuleStatus } from './rule-fields';

interface RuleSummary {
	id: string;
	label: string;
	status: RuleStatus;
	priority: number;
	version: string;
}

interface RuleListResponse {
	epoch: string;
	revision: string;
	current_binding: ModulesProps['binding'];
	total: string;
	rules: RuleSummary[];
}

interface RuleResponse {
	epoch: string;
	revision: string;
	current_binding: ModulesProps['binding'];
	rule: RuleDetail;
}

interface MutationResponse {
	id: string;
	version: string;
	revision: string;
	replayed: boolean;
}

interface Editor {
	epoch: string;
	original: RuleDetail | null;
	binding: ModulesProps['binding'];
	amountBinding: ModulesProps['binding'];
	confirmedBinding: boolean;
	draft: RuleDraft;
	dirty: boolean;
}

type RuleAction = 'clone' | 'enable' | 'disable' | 'archive';
type Confirmation = {action: RuleAction; current: RuleResponse} | {action: 'discard'};
interface Operation {
	path: string;
	method: 'POST' | 'PATCH';
	data: {epoch: string; request_id: string; expected_version?: string; [key: string]: unknown};
	kind: RuleAction | 'save';
}

interface Query {
	search: string;
	status: '' | RuleStatus;
	page: number;
}

interface Review {
	epoch: string;
	binding: ModulesProps['binding'];
	rule: RuleDetail | null;
}

const pageSize = 20;
const pageLimit = 10000;
const statuses: RuleStatus[] = ['draft', 'active', 'disabled', 'archived'];

function sameBinding(left: ModulesProps['binding'], right: ModulesProps['binding']): boolean {
	return left?.currency === right?.currency && left?.decimals === right?.decimals;
}

function listPath(query: Query): string {
	const params = new URLSearchParams({page: String(query.page), per_page: String(pageSize)});
	if (query.search !== '') {
		params.set('search', query.search);
	}
	if (query.status !== '') {
		params.set('status', query.status);
	}
	return '/rules?' + params.toString();
}

function detailPath(id: string): string {
	return '/rules/' + encodeURIComponent(id);
}

function actionLabel(action: RuleAction): string {
	const labels: Record<RuleAction, string> = {
		clone: __('Clone'),
		enable: __('Enable'),
		disable: __('Disable'),
		archive: __('Archive'),
	};
	return labels[action];
}

function actionMessage(action: Operation['kind']): string {
	const labels: Record<Operation['kind'], string> = {
		clone: __('Draft copy created.'),
		enable: __('Rule enabled.'),
		disable: __('Rule disabled.'),
		archive: __('Rule archived.'),
		save: __('Rule saved.'),
	};
	return labels[action];
}

function Precedence() {
	return (
		<aside className="tmx-panel tmx-inspector" aria-labelledby="tmx-precedence">
			<h3 id="tmx-precedence">{__('Rule precedence')}</h3>
			<ol>
				<li>{__('Higher priority wins among eligible rules.')}</li>
				<li>{__('At equal priority, the more specific variation, product, category, or storewide target wins in that order.')}</li>
				<li>{__('If those match, the lower rule ID wins.')}</li>
			</ol>
			<p>{__('Only one eligible rule applies to an item. Adjustments do not stack.')}</p>
		</aside>
	);
}

export function Rules({links, lookup, active = true}: ModulesProps) {
	const [search, setSearch] = useState('');
	const [filter, setFilter] = useState<'' | RuleStatus>('');
	const [query, setQuery] = useState<Query>({search: '', status: '', page: 1});
	const [list, setList] = useState<RuleListResponse | null>(null);
	const [listBusy, setListBusy] = useState(true);
	const [listError, setListError] = useState<RequestError | null>(null);
	const [selected, setSelected] = useState<string | null>(null);
	const [detail, setDetail] = useState<RuleResponse | null>(null);
	const [detailBusy, setDetailBusy] = useState(false);
	const [detailError, setDetailError] = useState<RequestError | null>(null);
	const [editor, setEditor] = useState<Editor | null>(null);
	const [confirmation, setConfirmation] = useState<Confirmation | null>(null);
	const [cloneName, setCloneName] = useState('');
	const [busy, setBusy] = useState(false);
	const [notice, setNotice] = useState('');
	const [error, setError] = useState<RequestError | null>(null);
	const [validation, setValidation] = useState<FieldError | null>(null);
	const [retained, setRetained] = useState<Operation | null>(null);
	const [conflict, setConflict] = useState(false);
	const [review, setReview] = useState<Review | null>(null);
	const [reviewBusy, setReviewBusy] = useState(false);
	const [refresh, setRefresh] = useState(0);
	const dialogRef = useRef<HTMLDialogElement>(null);
	const errorRef = useRef<HTMLParagraphElement>(null);
	const headingRef = useRef<HTMLHeadingElement>(null);
	const sending = useRef(false);
	const reviewRequest = useRef<AbortController | null>(null);

	useEffect(() => {
		const controller = new AbortController();
		setListBusy(true);
		setListError(null);
		request<RuleListResponse>(listPath(query), {signal: controller.signal})
			.then((response) => {
				if (!controller.signal.aborted) {
					setList(response);
				}
			})
			.catch((failure: unknown) => {
				if (!controller.signal.aborted) {
					setList(null);
					setListError(toRequestError(failure));
				}
			})
			.finally(() => {
				if (!controller.signal.aborted) {
					setListBusy(false);
				}
			});
		return () => controller.abort();
	}, [query, refresh]);

	useEffect(() => {
		setDetail(null);
		setDetailError(null);
		if (!selected) {
			setDetailBusy(false);
			return;
		}
		const controller = new AbortController();
		setDetailBusy(true);
		request<RuleResponse>(detailPath(selected), {signal: controller.signal})
			.then((response) => {
				if (!controller.signal.aborted) {
					setDetail(response);
				}
			})
			.catch((failure: unknown) => {
				if (!controller.signal.aborted) {
					setDetailError(toRequestError(failure));
				}
			})
			.finally(() => {
				if (!controller.signal.aborted) {
					setDetailBusy(false);
				}
			});
		return () => controller.abort();
	}, [selected, refresh]);

	useEffect(() => {
		if (confirmation && dialogRef.current && !dialogRef.current.open) {
			dialogRef.current.showModal();
		}
	}, [confirmation]);

	useEffect(() => {
		if (!active && dialogRef.current?.open) {
			dialogRef.current.close();
			setConfirmation(null);
		}
	}, [active]);

	useEffect(() => {
		if (validation || error) {
			errorRef.current?.focus();
		}
	}, [validation, error]);

	useEffect(() => {
		headingRef.current?.focus();
	}, [Boolean(editor)]);

	useEffect(() => () => reviewRequest.current?.abort(), []);

	const clearFeedback = () => {
		setNotice('');
		setError(null);
		setValidation(null);
		setConflict(false);
		reviewRequest.current?.abort();
		setReview(null);
		setReviewBusy(false);
	};

	const startEdit = (record: RuleResponse | null) => {
		const epoch = record?.epoch ?? list?.epoch;
		if (!epoch || retained || busy) {
			return;
		}
		clearFeedback();
		const reviewed = (record ?? list)?.current_binding ?? null;
		setEditor({
			epoch, original: record?.rule ?? null, binding: reviewed, amountBinding: record?.rule.binding ?? reviewed,
			confirmedBinding: false, draft: createDraft(record?.rule.body), dirty: false,
		});
	};

	const leaveEditor = () => {
		clearFeedback();
		setEditor(null);
	};

	const closeConfirmation = () => {
		dialogRef.current?.close();
		setConfirmation(null);
	};

	const run = async (operation: Operation, retry: boolean) => {
		if (sending.current) {
			return;
		}
		sending.current = true;
		setBusy(true);
		clearFeedback();
		try {
			const result = await request<MutationResponse>(operation.path, {method: operation.method, data: operation.data});
			setRetained(null);
			setEditor(null);
			setSelected(result.id);
			setNotice(actionMessage(operation.kind));
			setRefresh((value) => value + 1);
		} catch (failure: unknown) {
			const problem = toRequestError(failure);
			setError(problem);
			if (problem.uncertain || (retry && problem.code !== 'tmx_rule_binding_conflict')) {
				setRetained(operation);
			} else if (problem.status === 409) {
				setRetained(null);
				setConflict(true);
				if (operation.kind !== 'save') {
					setRefresh((value) => value + 1);
				}
			}
		} finally {
			sending.current = false;
			setBusy(false);
		}
	};

	const save = () => {
		if (!editor || busy || retained || conflict) {
			return;
		}
		if (needsBindingReview && !editor.confirmedBinding) {
			setValidation({field: 'binding', message: __('Review the fixed amounts in the current currency before saving.')});
			return;
		}
		const formatted = formatRule(editor.draft, editor.binding);
		if ('error' in formatted) {
			setValidation(formatted.error);
			return;
		}
		try {
			const original = editor.original;
			const data = {
				epoch: editor.epoch,
				request_id: operationId(),
				rule: formatted.rule,
				...(editor.binding && formatted.rule.tiers.some(tier => tier.kind !== 'percent') ? {expected_binding: editor.binding} : {}),
				...(original ? {expected_version: original.version} : {}),
			};
			void run({
				path: original ? detailPath(original.id) : '/rules',
				method: original ? 'PATCH' : 'POST',
				data,
				kind: 'save',
			}, false);
		} catch (failure: unknown) {
			setError(toRequestError(failure));
		}
	};

	const applyConfirmation = () => {
		if (!confirmation) {
			return;
		}
		closeConfirmation();
		if (confirmation.action === 'discard') {
			leaveEditor();
			return;
		}
		const {action, current} = confirmation;
		try {
			void run({
				path: detailPath(current.rule.id) + '/' + action,
				method: 'POST',
				data: {
					epoch: current.epoch,
					request_id: operationId(),
					expected_version: current.rule.version,
					...(action === 'clone' ? {label: cloneName.trim()} : {}),
				},
				kind: action,
			}, false);
		} catch (failure: unknown) {
			setError(toRequestError(failure));
		}
	};

	const reloadForReview = async () => {
		if (!editor || reviewBusy || retained) {
			return;
		}
		reviewRequest.current?.abort();
		const controller = new AbortController();
		reviewRequest.current = controller;
		setReviewBusy(true);
		try {
			if (editor.original) {
				const response = await request<RuleResponse>(detailPath(editor.original.id), {signal: controller.signal});
				if (!controller.signal.aborted) {
					setReview({epoch: response.epoch, binding: response.current_binding, rule: response.rule});
				}
			} else {
				const response = await request<RuleListResponse>('/rules?per_page=1', {signal: controller.signal});
				if (!controller.signal.aborted) {
					setReview({epoch: response.epoch, binding: response.current_binding, rule: null});
				}
			}
		} catch (failure: unknown) {
			if (!controller.signal.aborted) {
				setError(toRequestError(failure));
			}
		} finally {
			if (!controller.signal.aborted) {
				setReviewBusy(false);
			}
		}
	};

	const continueWithCurrentVersion = () => {
		if (!editor || !review || review.rule?.body.status === 'archived') {
			return;
		}
		const status = review.rule?.body.status ?? editor.draft.status;
		setEditor({
			...editor, epoch: review.epoch, original: review.rule, binding: review.binding,
			confirmedBinding: editor.confirmedBinding && sameBinding(editor.binding, review.binding),
			draft: {...editor.draft, status},
		});
		clearFeedback();
		const updated = review.epoch !== editor.epoch || review.rule?.version !== editor.original?.version
			|| !sameBinding(review.binding, editor.binding);
		setNotice(updated ? __('Current version adopted. Your edits are still unsaved.') : __('The saved version matches your editor. Resolve the reported issue before saving again.'));
	};

	const openAction = (action: RuleAction, current: RuleResponse) => {
		if (busy || retained) {
			return;
		}
		if (action === 'clone') {
			setCloneName(current.rule.body.label);
		}
		setConfirmation({action, current});
	};

	const current = detail?.rule.id === selected ? detail : null;
	const hasMore = Boolean(list && /^\d+$/.test(list.total) && query.page < pageLimit
		&& BigInt(query.page * pageSize) < BigInt(list.total));
	const locked = busy || Boolean(retained);
	const needsBindingReview = editor?.draft.tiers.some(tier => tier.kind !== 'percent') && !sameBinding(editor.binding, editor.amountBinding);
	const actions: RuleAction[] = current?.rule.body.status === 'archived' ? ['clone']
		: current?.rule.body.status === 'active' ? ['clone', 'disable', 'archive'] : ['clone', 'enable', 'archive'];

	const heading = (
		<div className="tmx-page-heading">
			<div>
				<h2 id="tmx-rules-heading" ref={headingRef} tabIndex={-1}>
					{editor ? (editor.original ? __('Edit pricing rule') : __('New pricing rule')) : __('Rule register')}
				</h2>
				<p>{editor ? __('Set eligibility and the price adjustment for each quantity break.') : __('Manage who qualifies, where a rule applies and which price wins.')}</p>
			</div>
			{!editor && <button type="button" className="button tmx-primary" disabled={locked || listBusy || !list} onClick={() => startEdit(null)}>{__('New rule')}</button>}
		</div>
	);

	return (
		<section className="tmx-flow" aria-labelledby="tmx-rules-heading">
			{notice && <p className="tmx-success" role="status">{notice}</p>}
			{(validation || error) && (
				<p id="tmx-rule-validation" className="tmx-notice tmx-error" ref={errorRef} role="alert" tabIndex={-1}>
					{validation?.message ?? error?.message}
				</p>
			)}
			{retained && (
				<div className="tmx-panel tmx-flow" role="status">
					<p>{__('TradeMatrix could not confirm this operation. Retry the same request or reconcile it before submitting another operation.')}</p>
					<p>{__('Request ID')}: <code>{retained.data.request_id}</code></p>
					<button type="button" className="button" disabled={busy} onClick={() => void run(retained, true)}>{__('Retry same request')}</button>
				</div>
			)}
			{editor ? (
				<div className="tmx-layout">
					<form className="tmx-panel tmx-flow" noValidate onSubmit={(event) => { event.preventDefault(); save(); }}>
						{heading}
						{conflict && (
							<section className="tmx-notice tmx-flow" aria-label={__('Save conflict')}>
								<p>{__('Your edits have been retained. Review the current record before trying to save again.')}</p>
								<button type="button" className="button" disabled={reviewBusy} onClick={() => void reloadForReview()}>{reviewBusy ? __('Loading current version…') : __('Review current version')}</button>
								{review && <p>{__('Current store binding')} · {bindingLabel(review.binding)}</p>}
								{review?.rule && <RuleSnapshot rule={review.rule} />}
								{review && review.rule?.body.status !== 'archived' && (
									<button type="button" className="button" onClick={continueWithCurrentVersion}>{__('Keep my edits and use current version')}</button>
								)}
								{review?.rule?.body.status === 'archived' && <p>{__('The current rule is archived and cannot accept edits.')}</p>}
							</section>
						)}
						<RuleFields
							draft={editor.draft}
							update={(draft) => {
								setEditor({...editor, draft, dirty: true});
								setValidation(null);
							}}
							binding={editor.binding}
							links={links}
							lookup={lookup}
							disabled={locked || review?.rule?.body.status === 'archived'}
							error={validation}
						/>
						{needsBindingReview && editor.binding && <div className="tmx-notice tmx-flow">
							<p>{__('The store binding changed after these values were prepared. Compare and review the fixed amounts before saving.')}</p>
							<p>{bindingLabel(editor.amountBinding)} → {bindingLabel(editor.binding)}</p>
							<label><input type="checkbox" checked={editor.confirmedBinding} disabled={locked}
								onChange={event => setEditor({...editor, confirmedBinding: event.target.checked})} />
								{__('I reviewed the fixed amounts for the current binding.')}</label>
						</div>}
						<div className="tmx-actions">
							<button type="submit"  className="button tmx-primary" disabled={locked || conflict}>{busy ? __('Saving…') : __('Save rule')}</button>
							<button type="button" className="button" disabled={locked} onClick={() => editor.dirty ? setConfirmation({action: 'discard'}) : leaveEditor()}>{__('Back to rules')}</button>
						</div>
					</form>
					<div className="tmx-flow">
						<aside className="tmx-panel tmx-inspector" aria-labelledby="tmx-rule-context">
							<h3 id="tmx-rule-context">{__('Review context')}</h3>
							<dl className="tmx-definition">
								<dt>{__('Status')}</dt><dd>{statusLabel(editor.draft.status)}</dd>
								<dt>{__('Store currency and precision')}</dt><dd>{bindingLabel(editor.binding)}</dd>
								{editor.original?.binding && (
									<Fragment><dt>{__('Saved rule binding')}</dt><dd>{bindingLabel(editor.original.binding)}</dd></Fragment>
								)}
							</dl>
						</aside>
						<Precedence />
					</div>
				</div>
			) : (
				<div className="tmx-layout">
					<div className="tmx-panel tmx-flow tmx-register" aria-busy={listBusy}>
						{heading}
						<form className="tmx-rule-filters" onSubmit={(event) => {
							event.preventDefault();
							setQuery({search: search.trim(), status: filter, page: 1});
						}}>
							<label>{__('Search by rule name')}<input type="search" value={search} maxLength={80} onChange={(event) => setSearch(event.currentTarget.value)} /></label>
							<label>{__('Status')}<select value={filter} onChange={(event) => setFilter(event.currentTarget.value as Query['status'])}>
								<option value="">{__('All statuses')}</option>
								{statuses.map((status) => <option value={status} key={status}>{statusLabel(status)}</option>)}
							</select></label>
							<div className="tmx-actions">
								<button type="submit" className="button">{__('Apply filters')}</button>
								{(query.search || query.status || search || filter) && <button type="button" className="button" onClick={() => { setSearch(''); setFilter(''); setQuery({search: '', status: '', page: 1}); }}>{__('Clear')}</button>}
							</div>
						</form>
						{listBusy && <p role="status">{__('Loading pricing rules…')}</p>}
						{listError && <div><p role="alert">{listError.message}</p><button type="button" className="button" onClick={() => setRefresh((value) => value + 1)}>{__('Retry rule list')}</button></div>}
						{!listBusy && list && (
							<Fragment>
								{list.rules.length > 0 ? (
									<div className="tmx-flow tmx-rule-table">
										<p id="tmx-rule-scroll-hint" className="tmx-rule-scroll-hint">{__('If columns are out of view, scroll horizontally.')}</p>
										<div className="tmx-table-region" role="region" tabIndex={0} aria-describedby="tmx-rule-scroll-hint" aria-label={__('Pricing rules register')}>
											<table>
												<caption className="screen-reader-text">{__('Pricing rules')}</caption>
												<thead><tr><th scope="col">{__('Rule')}</th><th scope="col">{__('Status')}</th><th scope="col">{__('Priority')}</th><th scope="col">{__('Action')}</th></tr></thead>
												<tbody>
													{list.rules.map((rule) => (
														<tr key={rule.id}>
															<th scope="row">{rule.label}<small>#{rule.id}</small></th>
															<td><span className="tmx-badge" data-status={rule.status}>{statusLabel(rule.status)}</span></td>
															<td className="tmx-money">{rule.priority}</td>
															<td><button type="button" className="button" aria-pressed={selected === rule.id} aria-label={__('Inspect rule') + ' ' + rule.label} disabled={locked} onClick={() => { clearFeedback(); setSelected(rule.id); }}>{__('Inspect')}</button></td>
														</tr>
													))}
												</tbody>
											</table>
										</div>
									</div>
								) : <p>{list.total === '0' ? __('No rules match the current filters.') : __('No rules are on this page.')}</p>}
								<div className="tmx-actions" aria-label={__('Rule pagination')}>
									<button type="button" className="button" disabled={query.page <= 1} onClick={() => setQuery({...query, page: query.page - 1})}>{__('Previous')}</button>
									<span>{__('Page')} {query.page} · {list.total === '1' ? __('1 matching rule') : list.total + ' ' + __('matching rules')}</span>
									<button type="button" className="button" disabled={!hasMore} onClick={() => setQuery({...query, page: query.page + 1})}>{__('Next')}</button>
								</div>
							</Fragment>
						)}
					</div>
					<div className="tmx-flow">
						{selected && <section className="tmx-panel tmx-inspector tmx-flow" aria-label={__('Selected pricing rule')}>
							<h3>{__('Selected rule')}</h3>
							{detailBusy && <p role="status">{__('Loading rule details…')}</p>}
							{detailError && <div><p role="alert">{detailError.message}</p><button type="button" className="button" onClick={() => setRefresh((value) => value + 1)}>{__('Retry rule details')}</button></div>}
							{current && (
								<Fragment>
									<RuleSnapshot rule={current.rule} />
									<div className="tmx-actions">
										{current.rule.body.status !== 'archived' && <button type="button" className="button tmx-primary" disabled={locked} onClick={() => startEdit(current)}>{__('Edit rule')}</button>}
										{actions.map((action) => <button key={action} type="button" className="button" disabled={locked} onClick={() => openAction(action, current)}>{actionLabel(action)}</button>)}
									</div>
								</Fragment>
							)}
						</section>}
						<Precedence />
					</div>
				</div>
			)}
			<dialog ref={dialogRef} aria-labelledby="tmx-rule-confirm-title" onClose={() => setConfirmation(null)}>
				{confirmation && <form className="tmx-flow" onSubmit={(event) => { event.preventDefault(); applyConfirmation(); }}>
					<h3 id="tmx-rule-confirm-title">{confirmation.action === 'discard' ? __('Discard unsaved edits?') : actionLabel(confirmation.action)}</h3>
					{confirmation.action !== 'discard' && <p>{confirmation.current.rule.body.label} · #{confirmation.current.rule.id}</p>}
					{confirmation.action === 'archive' && <p>{__('An archived rule cannot be edited or enabled again. You can clone it as a new draft.')}</p>}
					{confirmation.action === 'clone' && <label>{__('Name for the draft copy')}<input value={cloneName} required maxLength={120} onChange={(event) => setCloneName(event.currentTarget.value)} /></label>}
					<div className="tmx-actions">
						<button type="button" className="button" onClick={closeConfirmation} autoFocus>{__('Cancel')}</button>
						<button type="submit" className="button tmx-primary" disabled={confirmation.action === 'clone' && !cloneName.trim()}>{confirmation.action === 'discard' ? __('Discard edits') : __('Confirm')}</button>
					</div>
				</form>}
			</dialog>
		</section>
	);
}
