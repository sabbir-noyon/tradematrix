import { h, useEffect, useRef, useState, __, nativeRequest, toRequestError } from './platform';

type Kind = 'products' | 'categories' | 'variations' | 'users';
type Record = { id: number | string; name?: string; sku?: string; attributes?: { name: string; option: string }[] };
type Props = { kind: Kind; enabled: boolean; onSelect: (id: string) => void; parentId?: string };
type LookupResult =
  | { key: string; status: 'pending' }
  | { key: string; status: 'failed'; message: string }
  | { key: string; status: 'ready'; records: Record[]; selected: string };

function resultLabel(record: Record): string {
  return record.name || record.attributes?.map(({ name, option }) => name + ': ' + option).join(', ') || record.sku || String(record.id);
}

export function NativeLookup({ kind, enabled, onSelect, parentId = '' }: Props) {
  const [term, setTerm] = useState('');
  const [result, setResult] = useState<LookupResult | null>(null);
  const current = useRef<AbortController | null>(null);
  const variation = kind === 'variations';
  const validParent = !variation || /^[1-9][0-9]{0,18}$/.test(parentId);
  const query = term.trim();
  const key = JSON.stringify([kind, parentId, query]);
  const visible = result?.key === key ? result : null;
  const canSearch = enabled && validParent && (variation || query.length >= 2);
  const label = { products: __('Products'), categories: __('Product categories'), variations: __('Product variations'), users: __('Customer and subscriber accounts') }[kind];

  function cancelSearch() {
    current.current?.abort();
    current.current = null;
  }

  useEffect(() => {
    setResult(null);
    return cancelSearch;
  }, [kind, parentId, enabled]);

  async function find() {
    if (!canSearch || current.current) return;
    const controller = new AbortController();
    current.current = controller;
    setResult({ key, status: 'pending' });
    const endpoint = ({
      products: '/wc/v3/products',
      categories: '/wc/v3/products/categories',
      variations: '/wc/v3/products/' + parentId + '/variations',
      users: '/wp/v2/users',
    })[kind];
    const params = new URLSearchParams({ per_page: '8', _fields: variation ? 'id,sku,attributes' : 'id,name' });
    if (kind === 'users') params.set('roles', 'customer,subscriber');
    if (!variation) params.set('search', query);
    try {
      const rows = await nativeRequest<Record[]>(endpoint + '?' + params, { signal: controller.signal });
      if (current.current !== controller) return;
      const records = rows.filter(row => typeof row.id === 'number' ? Number.isSafeInteger(row.id) && row.id > 0 : /^[1-9][0-9]{0,18}$/.test(row.id));
      setResult({ key, status: 'ready', records, selected: '' });
    } catch (failure) {
      if (current.current === controller) setResult({ key, status: 'failed', message: toRequestError(failure).message });
    } finally {
      if (current.current === controller) current.current = null;
    }
  }

  if (!enabled) return null;

  return <details className="tmx-lookup">
    <summary>{label}</summary>
    <div className="tmx-flow">
      {!variation && <label>{__('Search by name')}
        <input type="search" value={term} maxLength={80} onChange={event => {
          const next = event.target.value;
          if (next.trim() !== query) {
            cancelSearch();
            setResult(null);
          }
          setTerm(next);
        }}
          onKeyDown={event => {
            if (event.key === 'Enter') {
              event.preventDefault();
              void find();
            }
          }} />
      </label>}
      {variation && !validParent && <p>{__('Enter the parent product ID before looking up variations.')}</p>}
      <div><button type="button" disabled={!canSearch || visible?.status === 'pending'}
        onClick={() => void find()}>{variation ? __('Find variations') : __('Search')}</button></div>
      {visible?.status === 'pending' && <p role="status">{__('Searching…')}</p>}
      {visible?.status === 'failed' && <p className="tmx-notice" role="alert">{visible.message} {__('You can enter an ID directly.')}</p>}
      {visible?.status === 'ready' && (visible.records.length === 0
        ? <p role="status">{__('No matching records.')}</p>
        : <ul>
          {visible.records.map(row => <li key={String(row.id)}><button type="button" onClick={() => {
            onSelect(String(row.id));
            setResult({ ...visible, selected: resultLabel(row) });
          }}>{resultLabel(row)} · #{row.id}</button></li>)}
        </ul>)}
      {visible?.status === 'ready' && visible.selected && <p role="status">{__('Selected:')} {visible.selected}</p>}
    </div>
  </details>;
}
