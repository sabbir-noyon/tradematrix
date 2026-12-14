import { __, Fragment, h, operationId, request, toRequestError, useEffect, useRef, useState } from './platform';
import type { ModulesProps, RequestError } from './platform';

type Binding = NonNullable<ModulesProps['binding']>;

interface Configuration {
    epoch: string;
    revision: string;
    binding: Binding;
    current_binding: Binding | null;
    review_required: boolean;
    observation_pending: boolean;
    enabled: boolean;
    enabled_requested: boolean;
}

interface Change {
    epoch: string;
    request_id: string;
    expected_revision: string;
    settings: { acknowledge_binding: Binding } | { enabled: false };
}

function BindingValues({ binding }: { binding: Binding | null }) {
    return (
        <dl>
            <dt>{__('Currency', 'tradematrix')}</dt>
            <dd>{binding?.currency ?? __('Unavailable', 'tradematrix')}</dd>
            <dt>{__('Decimal places', 'tradematrix')}</dt>
            <dd>{binding?.decimals ?? __('Unavailable', 'tradematrix')}</dd>
        </dl>
    );
}

export function Settings({ access, active }: ModulesProps) {
    const [current, setCurrent] = useState<Configuration | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<RequestError | null>(null);
    const [notice, setNotice] = useState('');
    const [action, setAction] = useState<'acknowledge' | 'disable' | null>(null);
    const [retry, setRetry] = useState<Change | null>(null);
    const unresolved = useRef<Change | null>(null);
    const busyRef = useRef(false);
    const dialog = useRef<HTMLDialogElement | null>(null);

    const read = async (signal?: AbortSignal) => {
        try {
            const data = await request<Configuration>('/settings', { signal });
            if (!signal?.aborted) setCurrent(data);
        } catch (failure) {
            if (!signal?.aborted) {
                setCurrent(null);
                setError(toRequestError(failure));
            }
        }
    };

    const refresh = async (signal?: AbortSignal) => {
        if (busyRef.current && !signal) return;
        busyRef.current = true;
        setBusy(true);
        setError(null);
        await read(signal);
        if (signal?.aborted) return;
        busyRef.current = false;
        setBusy(false);
    };

    useEffect(() => {
        if (!access.settings) return;
        const controller = new AbortController();
        void refresh(controller.signal);
        return () => controller.abort();
    }, [access.settings]);

    useEffect(() => {
        if (active === false) {
            if (dialog.current?.open) dialog.current.close();
            return;
        }
        if (action && dialog.current && !dialog.current.open) dialog.current.showModal();
    }, [action, active]);

    const change = async (intent: Change) => {
        if (busyRef.current) return;
        busyRef.current = true;
        setBusy(true);
        setError(null);
        setNotice('');
        unresolved.current = intent;
        try {
            await request('/settings', { method: 'PATCH', data: intent });
            unresolved.current = null;
            setRetry(null);
            setNotice('acknowledge_binding' in intent.settings
                ? __('Binding acknowledged. The pricing engine remains disabled.', 'tradematrix')
                : __('Pricing configuration disabled.', 'tradematrix'));
            await read();
        } catch (failure) {
            const problem = toRequestError(failure);
            unresolved.current = problem.uncertain || (retry !== null && problem.status !== 409) ? intent : null;
            setRetry(unresolved.current);
            if (problem.status === 409) {
                setCurrent(null);
                await read();
            }
            setError(problem);
        } finally {
            busyRef.current = false;
            setBusy(false);
        }
    };

    const canAcknowledge = !!(current?.current_binding && current.review_required && !current.observation_pending);

    const confirm = () => {
        dialog.current?.close();
        if (active === false || !action || !current || busyRef.current || unresolved.current) return;
        const binding = current.current_binding;
        if (action === 'acknowledge' && (!canAcknowledge || !binding)) return;
        if (action === 'disable' && !current.enabled_requested) return;
        const settings: Change['settings'] = action === 'acknowledge' && binding
            ? { acknowledge_binding: { currency: binding.currency, decimals: binding.decimals } }
            : { enabled: false };
        try {
            void change({ epoch: current.epoch, request_id: operationId(), expected_revision: current.revision, settings });
        } catch (failure) {
            setError(toRequestError(failure));
        }
    };

    if (!access.settings) return null;

    return (
        <div className="tmx-layout">
            <section className="tmx-panel tmx-flow" aria-labelledby="tmx-settings-binding">
                <h2 id="tmx-settings-binding">{__('Currency and precision', 'tradematrix')}</h2>
                {current && (
                    <>
                        <div className="tmx-fields">
                            <section aria-labelledby="tmx-settings-current">
                                <h3 id="tmx-settings-current">{__('Current WooCommerce settings', 'tradematrix')}</h3>
                                <BindingValues binding={current.current_binding} />
                            </section>
                            <section aria-labelledby="tmx-settings-acknowledged">
                                <h3 id="tmx-settings-acknowledged">{__('Acknowledged binding', 'tradematrix')}</h3>
                                <BindingValues binding={current.binding} />
                            </section>
                        </div>
                        {current.observation_pending ? (
                            <p className="tmx-notice">
                                {__('A change to WooCommerce pricing settings is still pending. Ask a store administrator to reconcile the observation before acknowledging the binding.', 'tradematrix')}
                            </p>
                        ) : !current.current_binding ? (
                            <p className="tmx-notice">
                                {__('The current currency and precision could not be verified. Check WooCommerce settings and reload this page.', 'tradematrix')}
                            </p>
                        ) : current.review_required ? (
                            <p className="tmx-notice">
                                {__('Review fixed-money rules against the current WooCommerce binding before acknowledging it.', 'tradematrix')}
                            </p>
                        ) : (
                            <p>{__('The current binding is acknowledged.', 'tradematrix')}</p>
                        )}
                        <div className="tmx-actions">
                            {canAcknowledge && (
                                <button type="button" className="tmx-primary" disabled={busy || retry !== null}
                                    onClick={() => setAction('acknowledge')}>
                                    {__('Acknowledge binding', 'tradematrix')}
                                </button>
                            )}
                        </div>
                    </>
                )}
                <div className="tmx-actions">
                    <button type="button" disabled={busy} onClick={() => void refresh()}>
                        {__('Refresh configuration', 'tradematrix')}
                    </button>
                </div>
                <div role="status">{busy ? __('Checking configuration…', 'tradematrix') : notice}</div>
                {error && <p className="tmx-notice" role="alert">{error.message}</p>}
                {retry && (
                    <div className="tmx-notice">
                        <p>{__('The outcome of the last change is unconfirmed. Retry the same change to reconcile it.', 'tradematrix')}</p>
                        <button type="button" disabled={busy} onClick={() => void change(retry)}>
                            {__('Retry same change', 'tradematrix')}
                        </button>
                    </div>
                )}
                <dialog ref={dialog} aria-labelledby="tmx-settings-confirm" onClose={() => setAction(null)}>
                    <h2 id="tmx-settings-confirm">{action === 'acknowledge'
                        ? __('Confirm currency and precision', 'tradematrix')
                        : __('Disable pricing configuration', 'tradematrix')}</h2>
                    {action === 'acknowledge' ? (
                        <>
                            <BindingValues binding={current?.current_binding ?? null} />
                            <p>{__('Acknowledging this binding keeps pricing configuration disabled.', 'tradematrix')}</p>
                        </>
                    ) : (
                        <p>{__('This change disables the store’s wholesale pricing configuration.', 'tradematrix')}</p>
                    )}
                    <div className="tmx-actions">
                        <button type="button" autoFocus onClick={() => dialog.current?.close()}>{__('Cancel', 'tradematrix')}</button>
                        <button type="button" className="tmx-primary" onClick={confirm}>{__('Confirm change', 'tradematrix')}</button>
                    </div>
                </dialog>
            </section>
            <aside className="tmx-panel tmx-inspector tmx-flow" aria-labelledby="tmx-settings-state">
                <h2 id="tmx-settings-state">{__('Engine status', 'tradematrix')}</h2>
                {current ? (
                    <dl>
                        <dt>{__('Pricing revision', 'tradematrix')}</dt><dd>{current.revision}</dd>
                        <dt>{__('Review status', 'tradematrix')}</dt>
                        <dd>{current.review_required ? __('Review required', 'tradematrix') : __('Current', 'tradematrix')}</dd>
                        <dt>{__('Configuration', 'tradematrix')}</dt>
                        <dd>{current.enabled_requested ? __('Enablement requested previously', 'tradematrix') : __('Disabled', 'tradematrix')}</dd>
                        <dt>{__('Availability', 'tradematrix')}</dt>
                        <dd>{current.enabled ? __('Ready in configuration', 'tradematrix') : __('Unavailable', 'tradematrix')}</dd>
                    </dl>
                ) : <p>{__('Configuration status is unavailable until it has been read.', 'tradematrix')}</p>}
                <p>{__('Commerce activation requires a separate review.', 'tradematrix')}</p>
                {current?.enabled_requested && (
                    <button type="button" disabled={busy || retry !== null} onClick={() => setAction('disable')}>
                        {__('Disable pricing configuration', 'tradematrix')}
                    </button>
                )}
            </aside>
        </div>
    );
}
