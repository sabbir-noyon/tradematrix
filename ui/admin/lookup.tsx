import { h, useEffect, useRef, useState, __, nativeRequest, toRequestError } from './platform';

type Kind = 'products' | 'categories' | 'variations' | 'users';
type Record = { id: number | string; name?: string; sku?: string; attributes?: { name: string; option: string }[] };
type Props = { kind: Kind; enabled: boolean; onSelect: (id: string) => void; parentId?: string };

function resultLabel(record: Record): string {
  return record.name || record.attributes?.map(({ name, option }) => name + ': ' + option).join(', ') || record.sku || String(record.id);
}

export function NativeLookup({ kind, enabled, onSelect, parentId = '' }: Props) {
  const [term, setTerm] = useState('');
  const [records, setRecords] = useState<Record[] | null>(null);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState('');
  const [selected, setSelected] = useState('');
  const current = useRef<AbortController | null>(null);
  const variation = kind === 'variations';
  const validParent = !variation || /^[1-9][0-9]{0,18}$/.test(parentId);
  const label = { products: __('Products'), categories: __('Product categories'), variations: __('Product variations'), users: __('Customer and subscriber accounts') }[kind];

  useEffect(() => {
    current.current?.abort();
    setRecords(null);
    setPending(false);
    setSelected('');
    setError('');
    return () => current.current?.abort();
  }, [kind, parentId]);

  async function find() {
    current.current?.abort();
    const controller = new AbortController();
    current.current = controller;
    setRecords(null);
    setSelected('');
    setError('');
    setPending(true);
    const endpoint = ({
      products: '/wc/v3/products',
      categories: '/wc/v3/products/categories',
      variations: '/wc/v3/products/' + parentId + '/variations',
      users: '/wp/v2/users',
    })[kind];
    const params = new URLSearchParams({ per_page: '8', _fields: variation ? 'id,sku,attributes' : 'id,name' });
    if (kind === 'users') params.set('roles', 'customer,subscriber');
    if (!variation) params.set('search', term.trim());
    try {
      const rows = await nativeRequest<Record[]>(endpoint + '?' + params, { signal: controller.signal });
      if (!controller.signal.aborted) setRecords(rows.filter(row => typeof row.id === 'number' ? Number.isSafeInteger(row.id) && row.id > 0 : /^[1-9][0-9]{0,18}$/.test(row.id)));
    } catch (failure) {
      if (!controller.signal.aborted) setError(toRequestError(failure).message);
    } finally {
      if (!controller.signal.aborted) setPending(false);
    }
  }

  if (!enabled) return null;

  return <details className="tmx-lookup">
    <summary>{label}</summary>
    <div className="tmx-flow">
      {!variation && <label>{__('Search by name')}
        <input type="search" value={term} maxLength={80} onChange={event => setTerm(event.target.value)}
          onKeyDown={event => {
            if (event.key === 'Enter') {
              event.preventDefault();
              if (!pending && term.trim().length >= 2) void find();
            }
          }} />
      </label>}
      {variation && !validParent && <p>{__('Enter the parent product ID before looking up variations.')}</p>}
      <div><button type="button" disabled={pending || !validParent || (!variation && term.trim().length < 2)}
        onClick={() => void find()}>{variation ? __('Find variations') : __('Search')}</button></div>
      {pending && <p role="status">{__('Searching…')}</p>}
      {error && <p className="tmx-notice" role="alert">{error} {__('You can enter an ID directly.')}</p>}
      {records?.length === 0 && <p role="status">{__('No matching records.')}</p>}
      {records && records.length > 0 && <ul>
        {records.map(row => <li key={String(row.id)}><button type="button" onClick={() => {
          onSelect(String(row.id));
          setSelected(resultLabel(row));
        }}>{resultLabel(row)} · #{row.id}</button></li>)}
      </ul>}
      {selected && <p role="status">{__('Selected:')} {selected}</p>}
    </div>
  </details>;
}
