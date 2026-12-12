import { useCallback, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { X } from 'lucide-react';
import { api } from '../lib/api.js';
import { STATUS_LABELS, TYPE_LABELS } from '../lib/labels.js';

const STATUSES = ['watching', 'plan_to_watch', 'completed', 'on_hold', 'dropped'];
const TYPES = [
  ['', 'All'],
  ['movie', 'Movies'],
  ['tv', 'TV'],
  ['anime', 'Anime'],
];

const select =
  'rounded-md bg-neutral-900 px-2 py-1.5 text-sm text-neutral-200 ring-1 ring-white/10 hover:ring-white/30 focus:outline-none focus:ring-white/40';

function progressLabel(item) {
  if (item.type === 'movie') return item.watched ? 'Watched' : '';
  if (!item.watched && !item.total_episodes) return '';
  return `${item.watched}${item.total_episodes ? ` / ${item.total_episodes}` : ''} ep`;
}

function Row({ item, onSaved, onRemoved }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const save = async (fields) => {
    setBusy(true);
    setError('');
    try {
      const r = await api.setLibrary(item.type, item.id, { status: item.status, ...fields });
      onSaved(item, r.library);
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  };

  const remove = async () => {
    if (!window.confirm(`Remove "${item.title}" from your list? Your watch history is kept.`)) return;
    setBusy(true);
    try {
      await api.removeFromLibrary(item.type, item.id);
      onRemoved(item);
    } catch (e) {
      setError(e.message);
      setBusy(false);
    }
  };

  return (
    <li className={`flex items-center gap-3 px-3 py-2.5 sm:gap-4 ${busy ? 'opacity-60' : ''}`}>
      <Link to={`/title/${item.type}/${item.id}`} className="shrink-0">
        <div className="h-16 w-11 overflow-hidden rounded bg-neutral-800">
          {item.poster && <img src={item.poster} alt="" loading="lazy" className="h-full w-full object-cover" />}
        </div>
      </Link>
      <div className="min-w-0 flex-1">
        <Link to={`/title/${item.type}/${item.id}`} className="line-clamp-1 text-sm text-neutral-100 hover:underline">
          {item.title}
        </Link>
        <div className="text-xs text-neutral-500">
          {[TYPE_LABELS[item.type], item.year, progressLabel(item)].filter(Boolean).join(' · ')}
        </div>
        {error && <div className="text-xs text-red-300">{error}</div>}
      </div>
      <select
        aria-label="Status"
        value={item.status}
        disabled={busy}
        onChange={(e) => save({ status: e.target.value })}
        className={`${select} max-w-32`}
      >
        {STATUSES.map((s) => (
          <option key={s} value={s}>
            {STATUS_LABELS[s]}
          </option>
        ))}
      </select>
      <select
        aria-label="Rating"
        value={item.rating ?? ''}
        disabled={busy}
        onChange={(e) => save({ rating: e.target.value ? Number(e.target.value) : null })}
        className={`${select} hidden w-20 sm:block`}
      >
        <option value="">Rate</option>
        {[10, 9, 8, 7, 6, 5, 4, 3, 2, 1].map((n) => (
          <option key={n} value={n}>
            {n}/10
          </option>
        ))}
      </select>
      <button
        onClick={remove}
        disabled={busy}
        aria-label={`Remove ${item.title}`}
        title="Remove from list"
        className="grid h-8 w-8 shrink-0 place-items-center rounded-full text-neutral-500 hover:bg-white/5 hover:text-white"
      >
        <X size={16} />
      </button>
    </li>
  );
}

/** A simple overview of your library: pick a status and type, change status or rating, remove. */
export default function MyList() {
  const [params, setParams] = useSearchParams();
  const status = STATUSES.includes(params.get('status')) ? params.get('status') : 'watching';
  const type = TYPES.some(([t]) => t && t === params.get('type')) ? params.get('type') : '';
  const [state, setState] = useState({ loading: true, error: '', items: [], counts: {} });

  const set = (next) => {
    const p = { status, type, ...next };
    setParams(Object.fromEntries(Object.entries(p).filter(([, v]) => v)), { replace: true });
  };

  const load = useCallback(
    (signal) =>
      api.library(status, type, { signal }).then(
        (r) => setState({ loading: false, error: '', items: r.items, counts: r.counts }),
        (e) => e.name !== 'AbortError' && setState((s) => ({ ...s, loading: false, error: e.message })),
      ),
    [status, type],
  );

  useEffect(() => {
    const ctrl = new AbortController();
    setState((s) => ({ ...s, loading: true }));
    load(ctrl.signal);
    return () => ctrl.abort();
  }, [load]);

  const onSaved = (item, lib) => {
    setState((s) => {
      const moved = lib.status !== item.status;
      const counts = moved
        ? { ...s.counts, [item.status]: (s.counts[item.status] || 1) - 1, [lib.status]: (s.counts[lib.status] || 0) + 1 }
        : s.counts;
      const items = moved
        ? s.items.filter((i) => i !== item)
        : s.items.map((i) => (i === item ? { ...i, rating: lib.rating } : i));
      return { ...s, items, counts };
    });
  };
  const onRemoved = (item) =>
    setState((s) => ({
      ...s,
      items: s.items.filter((i) => i !== item),
      counts: { ...s.counts, [item.status]: (s.counts[item.status] || 1) - 1 },
    }));

  return (
    <div className="mx-auto max-w-4xl px-4 py-8 sm:px-6">
      <h1 className="font-display text-4xl leading-none">My list</h1>

      <div className="scrollbar-none mt-5 flex gap-1 overflow-x-auto border-b border-white/10">
        {STATUSES.map((s) => (
          <button
            key={s}
            onClick={() => set({ status: s })}
            className={`-mb-px shrink-0 border-b-2 px-3 py-2 text-sm ${
              s === status ? 'border-accent text-white' : 'border-transparent text-neutral-400 hover:text-white'
            }`}
          >
            {STATUS_LABELS[s]} <span className="text-neutral-500">{state.counts[s] ?? 0}</span>
          </button>
        ))}
      </div>

      <div className="mt-4 flex gap-2">
        {TYPES.map(([t, label]) => (
          <button
            key={label}
            onClick={() => set({ type: t })}
            className={`rounded-md px-3 py-1.5 text-sm ${
              t === type ? 'bg-white text-black' : 'text-neutral-300 ring-1 ring-white/15 hover:ring-white/40'
            }`}
          >
            {label}
          </button>
        ))}
      </div>

      {state.error && <p className="mt-4 rounded-md bg-red-500/10 p-3 text-sm text-red-200">{state.error}</p>}

      {state.loading && !state.items.length ? (
        <p className="mt-6 text-neutral-500">Loading…</p>
      ) : state.items.length === 0 ? (
        <p className="mt-6 text-sm text-neutral-500">
          Nothing here yet. Use <Link to="/search" className="text-neutral-300 underline">Search</Link> to add titles.
        </p>
      ) : (
        <ul className="mt-4 divide-y divide-white/5 rounded-lg ring-1 ring-white/10">
          {state.items.map((item) => (
            <Row key={`${item.type}-${item.id}`} item={item} onSaved={onSaved} onRemoved={onRemoved} />
          ))}
        </ul>
      )}
    </div>
  );
}
