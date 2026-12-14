import { h, useEffect, useRef, useState, createRoot, __, request, toRequestError, type ModulesProps } from './platform';
import { Rules } from './rules';
import { Groups } from './groups';
import { Simulator } from './simulator';
import { Settings } from './settings';
import './admin.css';

type Page = 'overview' | 'rules' | 'groups' | 'simulator' | 'settings';
type Readiness = {
  revision: string;
  enabled: boolean;
  enabled_requested: boolean;
  review_required: boolean;
  observation_pending: boolean;
  current_binding: ModulesProps['binding'];
  binding: ModulesProps['binding'];
};

function Overview({ config }: { config: ModulesProps }) {
  const [settings, setSettings] = useState<Readiness | null>(null);
  const [revision, setRevision] = useState('');
  const [error, setError] = useState('');
  const [attempt, setAttempt] = useState(0);
  useEffect(() => {
    if (!config.access.settings && !config.access.rules) return;
    const work = new AbortController();
    setError('');
    if (config.access.settings) {
      request<Readiness>('/settings', { signal: work.signal }).then(setSettings, failure => {
        if (!work.signal.aborted) setError(toRequestError(failure).message);
      });
    } else {
      request<{ revision: string }>('/rules?page=1&per_page=1', { signal: work.signal }).then(result => {
        setRevision(result.revision);
      }, failure => {
        if (!work.signal.aborted) setError(toRequestError(failure).message);
      });
    }
    return () => work.abort();
  }, [config.access.rules, config.access.settings, attempt]);

  const native = settings ? settings.current_binding : config.binding;
  const readiness = !settings ? (config.access.settings ? __('Pricing status unavailable') : __('Readiness available to administrators')) :
    settings.observation_pending ? __('Monetary observation pending') :
    settings.review_required ? __('Binding review required') : settings.enabled || settings.enabled_requested ?
      __('Pricing requested in configuration') : __('Pricing disabled');

  return <div className="tmx-flow">
    <section className="tmx-readiness">
      <div><h2>{__('Wholesale pricing operations')}</h2>
        <p>{__('Manage rule precedence, customer eligibility and the prices returned by the simulator.')}</p></div>
      <dl>
        <div><dt>{__('Pricing status')}</dt><dd>{readiness}</dd></div>
        <div><dt>{__('WooCommerce currency')}</dt>
          <dd>{native ? native.currency + ' / ' + native.decimals + ' ' + __('decimals') : __('Unavailable')}</dd></div>
        {(settings?.revision || revision) && <div><dt>{__('Revision')}</dt><dd>{settings?.revision || revision}</dd></div>}
      </dl>
    </section>
    {error && <div className="tmx-notice" role="alert">{error} <button type="button" onClick={() => setAttempt(attempt + 1)}>{__('Retry')}</button></div>}
    {!error && !settings && !revision && (config.access.rules || config.access.settings) &&
      <p role="status">{__('Reading the current configuration…')}</p>}
    <div className="tmx-layout">
      <section className="tmx-panel tmx-flow">
        <h2>{__('Pricing workflow')}</h2>
        <ol className="tmx-flow">
          {config.access.rules && <li><a href="#rules">{__('Review pricing rules')}</a><br />{__('Choose the customer group, target and quantity required by each rule.')}</li>}
          {config.access.groups && <li><a href="#groups">{__('Manage customer groups')}</a><br />{__('Assign an eligible account to Standard or VIP, or return it to native retail pricing.')}</li>}
          {config.access.rules && <li><a href="#simulator">{__('Run a simulation')}</a><br />{__('Compare the server’s decision with the catalog or a fictional amount.')}</li>}
          {config.access.settings && <li><a href="#settings">{__('Review the monetary binding')}</a><br />{__('Check WooCommerce currency and precision before acknowledging the current values.')}</li>}
        </ol>
      </section>
      <aside className="tmx-panel tmx-inspector"><h2>{__('Rule precedence')}</h2>
        <p>{__('Higher priority wins first. A tie favors the most specific target, then the smallest rule ID. Only one rule applies.')}</p>
        {config.access.rules && <a href="#rules">{__('Open the rule register')}</a>}
      </aside>
    </div>
  </div>;
}

function MerchantApp({ config }: { config: ModulesProps }) {
  const allowed: Page[] = ['overview'];
  if (config.access.rules) allowed.push('rules');
  if (config.access.groups) allowed.push('groups');
  if (config.access.rules) allowed.push('simulator');
  if (config.access.settings) allowed.push('settings');
  const route = () => allowed.find(tab => window.location.hash === '#' + tab) ?? 'overview';
  const [page, setPage] = useState(route);
  const [visited, setVisited] = useState<Page[]>(() => [route()]);
  const title = useRef<HTMLHeadingElement>(null);
  const focus = useRef(false);
  const pages = {
    overview: __('Overview'), rules: __('Pricing rules'), groups: __('Customer groups'),
    simulator: __('Pricing simulator'), settings: __('Settings'),
  };

  useEffect(() => {
    const navigate = () => {
      const next = route();
      focus.current = true;
      setPage(next);
      setVisited(previous => previous.includes(next) ? previous : [...previous, next]);
    };
    window.addEventListener('hashchange', navigate);
    return () => window.removeEventListener('hashchange', navigate);
  }, [config]);

  useEffect(() => {
    if (focus.current) {
      title.current?.focus();
      focus.current = false;
    }
  }, [page]);

  return <div className="tmx-shell">
    <a className="tmx-skip" href="#tmx-workspace" onClick={event => {
      event.preventDefault();
      title.current?.focus();
    }}>{__('Skip to TradeMatrix workspace')}</a>
    <header className="tmx-shell-head">
      <div className="tmx-brand"><strong>TradeMatrix</strong><span>{__('Wholesale operations')}</span></div>
      <nav aria-label={__('TradeMatrix navigation')}>
        {allowed.map(name => <a key={name} href={'#' + name} aria-current={page === name ? 'page' : undefined}>{pages[name]}</a>)}
      </nav>
    </header>
    <section id="tmx-workspace" aria-labelledby="tmx-title">
      <h1 tabIndex={-1} ref={title} id="tmx-title">{pages[page]}</h1>
      {page === 'overview' && <Overview config={config} />}
      {config.access.rules && visited.includes('rules') && <div hidden={page !== 'rules'}><Rules {...config} active={page === "rules"} /></div>}
      {config.access.groups && visited.includes('groups') && <div hidden={page !== 'groups'}><Groups {...config} active={page === "groups"} /></div>}
      {config.access.rules && visited.includes('simulator') && <div hidden={page !== 'simulator'}><Simulator {...config} /></div>}
      {config.access.settings && visited.includes('settings') && <div hidden={page !== 'settings'}><Settings {...config} active={page === "settings"} /></div>}
    </section>
  </div>;
}

const mount = document.getElementById('tradematrix-admin');
const config = (window as Window & { TradeMatrixAdmin?: ModulesProps }).TradeMatrixAdmin;
if (mount && config?.access && Object.values(config.access).some(value => value === true)) {
  createRoot(mount).render(<MerchantApp config={config} />);
}
