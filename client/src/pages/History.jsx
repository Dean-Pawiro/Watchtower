import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { Play, X } from 'lucide-react';
import { api } from '../lib/api.js';
import { episodeLabel } from '../lib/format.js';

const TYPES = [
  ['', 'All'],
  ['movie', 'Movies'],
  ['tv', 'TV'],
  ['anime', 'Anime'],
];

const dayFmt = new Intl.DateTimeFormat(undefined, {
  weekday: 'long',
  day: 'numeric',
  month: 'long',
});
const dayYearFmt = new Intl.DateTimeFormat(undefined, {
  weekday: 'long',
  day: 'numeric',
  month: 'long',
  year: 'numeric',
});
const timeFmt = new Intl.DateTimeFormat(undefined, {
  hour: '2-digit',
  minute: '2-digit',
});

const dayKey = (iso) => new Date(iso).toDateString();

function dayHeading(iso) {
  const d = new Date(iso);
  const days = Math.round((new Date().setHours(0, 0, 0, 0) - new Date(d).setHours(0, 0, 0, 0)) / 86400000);
  if (days === 0) return 'Today';
  if (days === 1) return 'Yesterday';
  return (d.getFullYear() === new Date().getFullYear() ? dayFmt : dayYearFmt).format(d);
}

function length(sec) {
  if (!sec) return null;
  const m = Math.round(sec / 60);
  return m >= 60 ? `${Math.floor(m / 60)} h ${m % 60} min` : `${m} min`;
}

function Entry({ item, onRemove }) {
  const [busy, setBusy] = useState(false);
  const ep = item.season !== null || item.episode !== null;
  const watchTo = ep ? `/watch/${item.type}/${item.id}/${item.season ?? 0}/${item.episode}` : `/watch/${item.type}/${item.id}`;
  const remove = async () => {
    setBusy(true);
    try {
      await api.deleteHistory(item.entry);
      onRemove(item.entry);
    } catch {
      setBusy(false);
    }
  };

  return (
    <li className={`group flex items-center gap-3 px-3 py-2.5 sm:gap-4 ${busy ? 'opacity-50' : ''}`}>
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
          {[
            ep ? episodeLabel(item.type, item.season, item.episode) : 'Movie',
            timeFmt.format(new Date(item.watched_at)),
            length(item.seconds),
          ]
            .filter(Boolean)
            .join(' · ')}
        </div>
      </div>
      <Link
        to={watchTo}
        aria-label={`Watch ${item.title} again`}
        title="Watch again"
        className="grid h-8 w-8 shrink-0 place-items-center rounded-full text-neutral-400 hover:bg-white/5 hover:text-white"
      >
        <Play size={16} />
      </Link>
      <button
        onClick={remove}
        disabled={busy}
        aria-label="Remove from history"
        title="Remove from history (stays marked watched)"
        className="grid h-8 w-8 shrink-0 place-items-center rounded-full text-neutral-500 hover:bg-white/5 hover:text-white"
      >
        <X size={16} />
      </button>
    </li>
  );
}

/** Everything you finished, newest first, grouped by day. */
export default function History() {
  const [params, setParams] = useSearchParams();
  const type = TYPES.some(([t]) => t && t === params.get('type')) ? params.get('type') : '';
  const [state, setState] = useState({
    loading: true,
    error: '',
    items: [],
    more: false,
  });

  useEffect(() => {
    const ctrl = new AbortController();
    setState({ loading: true, error: '', items: [], more: false });
    api.history(type, 0, { signal: ctrl.signal }).then(
      (d) => setState({ loading: false, error: '', items: d.items, more: d.more }),
      (e) => e.name !== 'AbortError' && setState((s) => ({ ...s, loading: false, error: e.message })),
    );
    return () => ctrl.abort();
  }, [type]);

  const loadMore = () => {
    setState((s) => ({ ...s, loading: true }));
    api.history(type, state.items.length).then(
      (d) =>
        setState((s) => {
          // anything watched meanwhile shifts the list: skip entries already shown
          const seen = new Set(s.items.map((i) => i.entry));
          return {
            loading: false,
            error: '',
            items: [...s.items, ...d.items.filter((i) => !seen.has(i.entry))],
            more: d.more,
          };
        }),
      (e) => setState((s) => ({ ...s, loading: false, error: e.message })),
    );
  };

  const onRemove = (entry) =>
    setState((s) => ({
      ...s,
      items: s.items.filter((i) => i.entry !== entry),
    }));

  const groups = [];
  for (const item of state.items) {
    const key = dayKey(item.watched_at);
    if (groups.at(-1)?.key !== key) groups.push({ key, heading: dayHeading(item.watched_at), items: [] });
    groups.at(-1).items.push(item);
  }

  return (
    <div className="mx-auto max-w-4xl px-4 py-8 sm:px-6">
      <h1 className="font-display text-4xl leading-none">History</h1>
      <p className="text-sm text-neutral-400">Every movie and episode you finished, newest first.</p>

      <div className="mt-5 flex gap-2">
        {TYPES.map(([t, label]) => (
          <button
            key={label}
            onClick={() => setParams(t ? { type: t } : {}, { replace: true })}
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
        <p className="mt-6 text-sm text-neutral-500">Nothing here yet. Movies and episodes show up here once you finish them.</p>
      ) : (
        <div className="mt-4 space-y-6">
          {groups.map((g) => (
            <section key={g.key}>
              <h2 className="mb-2 text-sm font-semibold text-neutral-300">{g.heading}</h2>
              <ul className="divide-y divide-white/5 rounded-lg ring-1 ring-white/10">
                {g.items.map((item) => (
                  <Entry key={item.entry} item={item} onRemove={onRemove} />
                ))}
              </ul>
            </section>
          ))}
          {state.more && (
            <button
              onClick={loadMore}
              disabled={state.loading}
              className="w-full rounded-md py-2 text-sm text-neutral-300 ring-1 ring-white/15 hover:ring-white/40 disabled:opacity-50"
            >
              {state.loading ? 'Loading…' : 'Load more'}
            </button>
          )}
        </div>
      )}
    </div>
  );
}
