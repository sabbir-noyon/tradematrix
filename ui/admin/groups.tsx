import { __, h, operationId, request, toRequestError, useEffect, useRef, useState } from './platform';
import type { ModulesProps, RequestError } from './platform';
import { NativeLookup } from './lookup';

type Group = 'none' | 'standard' | 'vip';

interface Membership {
    epoch: string;
    id: string;
    group: Group;
    revision: string;
    pending: boolean;
    token: string | null;
}

interface AssignmentReceipt {
    outcome: 'applied' | 'failed';
    replayed: boolean;
    current: Membership;
}

interface Assignment {
    path: string;
    data: { epoch: string; request_id: string; membership_token: string; group: Group };
}

function label(group: Group): string {
    switch (group) {
        case 'standard': return __('Wholesale Standard', 'tradematrix');
        case 'vip': return __('Wholesale VIP', 'tradematrix');
        default: return __('Retail', 'tradematrix');
    }
}

export function Groups({ links, access, lookup, active }: ModulesProps) {
    const [customer, setCustomer] = useState('');
    const [membership, setMembership] = useState<Membership | null>(null);
    const [group, setGroup] = useState<Group>('none');
    const [error, setError] = useState<RequestError | null>(null);
    const [notice, setNotice] = useState('');
    const [busy, setBusy] = useState(false);
    const [retry, setRetry] = useState<Assignment | null>(null);
    const unresolved = useRef<Assignment | null>(null);
    const busyRef = useRef(false);
    const confirmRef = useRef<HTMLDialogElement | null>(null);
    const currentHeading = useRef<HTMLHeadingElement | null>(null);
    const customerField = useRef<HTMLInputElement | null>(null);
    const focusMembership = useRef(false);

    useEffect(() => {
        if (active === false && confirmRef.current?.open) confirmRef.current.close();
    }, [active]);

    useEffect(() => {
        if (busy || !focusMembership.current || (!membership && !error)) return;
        focusMembership.current = false;
        if (active === false) return;
        if (membership) currentHeading.current?.focus();
        else customerField.current?.focus();
    }, [active, busy, error, membership]);

    const load = async (id: string, fromSearch = false) => {
        if (!/^[1-9][0-9]{0,18}$/.test(id) || busyRef.current) return;
        busyRef.current = true;
        focusMembership.current = fromSearch;
        setBusy(true);
        setMembership(null);
        setNotice('');
        setError(null);
        try {
            const current = await request<Membership>(`/customers/${id}/group`);
            setMembership(current);
            setGroup(current.group);
            setNotice(__('Membership loaded.', 'tradematrix'));
        } catch (failure) {
            setError(toRequestError(failure));
        } finally {
            busyRef.current = false;
            setBusy(false);
        }
    };

    const assign = async (intent: Assignment) => {
        if (busyRef.current) return;
        busyRef.current = true;
        setBusy(true);
        setNotice('');
        setError(null);
        unresolved.current = intent;
        try {
            const receipt = await request<AssignmentReceipt>(intent.path, { method: 'PATCH', data: intent.data });
            unresolved.current = null;
            setRetry(null);
            setMembership(receipt.current);
            setCustomer(receipt.current.id);
            setGroup(receipt.current.group);
            setNotice(receipt.outcome === 'failed'
                ? __('The prior assignment ended without a change. Review the current membership.', 'tradematrix')
                : receipt.replayed
                    ? __('The prior assignment was applied. The current group is shown below.', 'tradematrix')
                    : __('Membership updated.', 'tradematrix'));
        } catch (failure) {
            const problem = toRequestError(failure);
            const stale = problem.code === 'tradematrix_membership_conflict';
            unresolved.current = problem.uncertain || (retry !== null && !stale) ? intent : null;
            setRetry(unresolved.current);
            if (problem.status === 409 || unresolved.current) setMembership(null);
            setError(problem);
        } finally {
            busyRef.current = false;
            setBusy(false);
        }
    };

    const submitAssignment = () => {
        confirmRef.current?.close();
        if (active === false || !membership?.token || membership.pending || group === membership.group || busyRef.current || unresolved.current) return;
        try {
            void assign({
                path: `/customers/${membership.id}/group`,
                data: { epoch: membership.epoch, request_id: operationId(), membership_token: membership.token, group },
            });
        } catch (failure) {
            setError(toRequestError(failure));
        }
    };

    if (!access.groups) return null;

    return (
        <div className="tmx-layout">
            <section className="tmx-panel tmx-flow" aria-labelledby="tmx-group-review">
                <h2 id="tmx-group-review">{__('Customer membership', 'tradematrix')}</h2>
                <p>{__('Enter a WordPress user ID to read that customer’s current wholesale group.', 'tradematrix')}</p>
                {links.users && <p><a href={links.users}>{__('Open WordPress Users', 'tradematrix')}</a></p>}
                <form className="tmx-fields tmx-field-action-row" onSubmit={(event) => { event.preventDefault(); void load(customer); }}>
                    <label htmlFor="tmx-group-customer">
                        {__('Customer user ID', 'tradematrix')}
                        <input id="tmx-group-customer" ref={customerField} inputMode="numeric" required pattern="[1-9][0-9]{0,18}"
                            maxLength={19} value={customer} disabled={busy || retry !== null}
                            onChange={(event) => { setCustomer(event.currentTarget.value); setMembership(null); setError(null); setNotice(''); }} />
                    </label>
                    <div className="tmx-actions">
                        <button type="submit" className="tmx-primary" disabled={busy || retry !== null}>
                            {__('Look up customer', 'tradematrix')}
                        </button>
                    </div>
                </form>
                <NativeLookup kind="users" enabled={!busy && retry === null && lookup?.users === true}
                    onSelect={(id) => { setCustomer(id); void load(id, true); }} />
                <div role="status">{busy ? __('Checking membership…', 'tradematrix') : notice}</div>
                {error && <p className="tmx-notice" role="alert">{error.message}</p>}
                {retry && (
                    <div className="tmx-notice">
                        <p>{__('The assignment may still have taken effect. Retry the same assignment to reconcile it.', 'tradematrix')}</p>
                        <button type="button" disabled={busy} onClick={() => void assign(retry)}>
                            {__('Retry same assignment', 'tradematrix')}
                        </button>
                    </div>
                )}
                {membership && (
                    <section className="tmx-flow" aria-labelledby="tmx-group-current">
                        <h3 id="tmx-group-current" tabIndex={-1} ref={currentHeading}>{__('Current membership', 'tradematrix')}</h3>
                        <dl>
                            <dt>{__('Customer ID', 'tradematrix')}</dt><dd>{membership.id}</dd>
                            <dt>{__('Group', 'tradematrix')}</dt><dd>{label(membership.group)}</dd>
                            <dt>{__('Membership revision', 'tradematrix')}</dt><dd>{membership.revision}</dd>
                        </dl>
                        {membership.pending || !membership.token ? (
                            <p className="tmx-notice" role="status">
                                {__('A membership operation is unresolved. Assignments are paused for this customer.', 'tradematrix')}
                            </p>
                        ) : (
                            <div className="tmx-fields tmx-field-action-row">
                                <label htmlFor="tmx-group-selection">
                                    {__('Assign group', 'tradematrix')}
                                    <select id="tmx-group-selection" value={group} disabled={busy || retry !== null}
                                        onChange={(event) => setGroup(event.currentTarget.value as Group)}>
                                        <option value="none">{label('none')}</option>
                                        <option value="standard">{label('standard')}</option>
                                        <option value="vip">{label('vip')}</option>
                                    </select>
                                </label>
                                <div className="tmx-actions">
                                    <button type="button" className="tmx-primary" disabled={busy || retry !== null || group === membership.group}
                                        onClick={() => confirmRef.current?.showModal()}>
                                        {__('Review assignment', 'tradematrix')}
                                    </button>
                                </div>
                            </div>
                        )}
                    </section>
                )}
                <dialog ref={confirmRef} aria-labelledby="tmx-group-confirm-title">
                    <h2 id="tmx-group-confirm-title">{__('Confirm membership change', 'tradematrix')}</h2>
                    <p>{__('Review the customer and group before applying this change.', 'tradematrix')}</p>
                    <dl>
                        <dt>{__('Customer ID', 'tradematrix')}</dt><dd>{membership?.id}</dd>
                        <dt>{__('New group', 'tradematrix')}</dt><dd>{label(group)}</dd>
                    </dl>
                    <div className="tmx-actions">
                        <button type="button" autoFocus onClick={() => confirmRef.current?.close()}>{__('Cancel', 'tradematrix')}</button>
                        <button type="button" className="tmx-primary" onClick={submitAssignment}>{__('Apply group change', 'tradematrix')}</button>
                    </div>
                </dialog>
            </section>
            <aside className="tmx-panel tmx-inspector tmx-flow" aria-labelledby="tmx-group-guide">
                <h2 id="tmx-group-guide">{__('Group eligibility', 'tradematrix')}</h2>
                <p>{__('Standard and VIP determine which wholesale pricing rules can apply. Retail keeps native WooCommerce pricing.', 'tradematrix')}</p>
                <p>{__('Assignments preserve the customer’s other WordPress roles. An administrator must have permission to manage the selected customer.', 'tradematrix')}</p>
            </aside>
        </div>
    );
}
