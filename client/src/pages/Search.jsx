import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router';
import { SlidersHorizontal, Search as SearchIcon } from 'lucide-react';
import { api } from '../lib/api.js';
import { TYPE_LABELS } from '../lib/labels.js';
import PosterCard from '../components/PosterCard.jsx';
import Browse from './Browse.jsx';

const TYPES = ['all', 'movie', 'tv', 'anime'];
const SORTS = [
  ['relevance', 'Best match'],
  ['new', 'Newest'],
  ['old', 'Oldest'],
  ['rating', 'Top rated'],
];
const RATINGS = [
  ['', 'Any rating'],
  ...[9, 8, 7, 6, 5].map((n) => [String(n), `${n}+`]),
];
const THIS_YEAR = new Date().getFullYear();
const YEARS = Array.from({ length: THIS_YEAR - 1919 }, (_, i) => String(THIS_YEAR + 1 - i));

const select = 'rounded-md bg-neutral-900 px-2.5 py-1.5 text-sm ring-1 ring-white/10 focus:outline-none focus:ring-white/30';

/** Text search over TMDB + AniList, with filters on the results. */
function TextSearch({ params, setParams }) {
  const q = params.get('q') || '';
  const type = params.get('type') || 'all';
  const sort = params.get('sort') || 'relevance';
  const yearFrom = params.get('year_from') || '';
  const yearTo = params.get('year_to') || '';
  const minRating = params.get('min_rating') || '';
  const [input, setInput] = useState(q);
  const [state, setState] = useState({ loading: false, data: null, error: '' });
  const [page, setPage] = useState(1);
  const [loadingMore, setLoadingMore] = useState(false);

  const set = (k, v, defaultValue = '') => {
    const next = new URLSearchParams(params);
    if (v === '' || v === defaultValue) next.delete(k);
    else next.set(k, v);
    setParams(next, { replace: true });
  };

  useEffect(() => setInput(q), [q]);

  // Debounced live search; the URL holds the query so results survive Back.
  useEffect(() => {
    const t = setTimeout(() => {
      const next = input.trim();
      if (next !== q) set('q', next);
    }, 350);
    return () => clearTimeout(t);
  }, [input]); // eslint-disable-line react-hooks/exhaustive-deps

  // A type asks only its own source (TMDB movie or series search, or AniList), so its
  // best matches come first; "More results" adds the next page.
  useEffect(() => {
    setPage(1);
    if (q.length < 2) {
      setState({ loading: false, data: null, error: '' });
      return undefined;
    }
    const ctrl = new AbortController();
    setState((s) => ({ ...s, loading: true, error: '' }));
    api.search(q, { type }, { signal: ctrl.signal }).then(
      (data) => setState({ loading: false, data, error: '' }),
      (err) => err.name !== 'AbortError' && setState({ loading: false, data: null, error: err.message }),
    );
    return () => ctrl.abort();
  }, [q, type]);

  const loadMore = async () => {
    const next = page + 1;
    setLoadingMore(true);
    try {
      const data = await api.search(q, { type, page: next });
      setState((s) => {
        if (!s.data) return s;
        const seen = new Set(s.data.results.map((r) => `${r.type}-${r.id}`));
        const added = data.results.filter((r) => !seen.has(`${r.type}-${r.id}`));
        return { ...s, data: { ...s.data, results: [...s.data.results, ...added], more: data.more } };
      });
      setPage(next);
    } catch (err) {
      setState((s) => ({ ...s, error: err.message }));
    } finally {
      setLoadingMore(false);
    }
  };

  const all = state.data?.results || [];
  const results = all
    .filter((r) => type === 'all' || r.type === type)
    .filter((r) => !yearFrom || (r.year && r.year >= Number(yearFrom)))
    .filter((r) => !yearTo || (r.year && r.year <= Number(yearTo)))
    .filter((r) => !minRating || (r.rating && r.rating >= Number(minRating)));
  if (sort === 'new') results.sort((a, b) => (b.year || 0) - (a.year || 0));
  if (sort === 'old') results.sort((a, b) => (a.year || 9999) - (b.year || 9999));
  if (sort === 'rating') results.sort((a, b) => (b.rating || 0) - (a.rating || 0));
  const filtered = yearFrom || yearTo || minRating;

  return (
    <div className="space-y-4">
      <label className="relative block">
        <SearchIcon size={20} className="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-neutral-500" />
        <input
          value={input}
          onChange={(e) => setInput(e.target.value)}
          autoFocus
          placeholder="Search movies, TV and anime"
          className="w-full rounded-lg bg-neutral-900 py-3 pl-12 pr-4 text-lg outline-none ring-1 ring-white/10 placeholder:text-neutral-500 focus:ring-white/30"
        />
      </label>

      <div className="flex flex-wrap items-center gap-2">
        {TYPES.map((t) => (
          <button
            key={t}
            onClick={() => set('type', t, 'all')}
            aria-pressed={type === t}
            className={`rounded-md px-3 py-1.5 text-sm ring-1 transition-[box-shadow,color,background-color] duration-150 ${
              type === t ? 'bg-white text-black ring-white' : 'text-neutral-300 ring-white/15 hover:ring-white/40'
            }`}
          >
            {t === 'all' ? 'All' : TYPE_LABELS[t]}
          </button>
        ))}
        <span className="mx-1 hidden h-5 w-px bg-white/10 sm:block" />
        <select value={yearFrom} onChange={(e) => set('year_from', e.target.value)} className={select} aria-label="From year">
          <option value="">From year</option>
          {YEARS.map((y) => (
            <option key={y} value={y}>
              {y}
            </option>
          ))}
        </select>
        <select value={yearTo} onChange={(e) => set('year_to', e.target.value)} className={select} aria-label="To year">
          <option value="">To year</option>
          {YEARS.map((y) => (
            <option key={y} value={y}>
              {y}
            </option>
          ))}
        </select>
        <select value={minRating} onChange={(e) => set('min_rating', e.target.value)} className={select} aria-label="Minimum rating">
          {RATINGS.map(([v, label]) => (
            <option key={v} value={v}>
              {label}
            </option>
          ))}
        </select>
        <select value={sort} onChange={(e) => set('sort', e.target.value, 'relevance')} className={select} aria-label="Sort">
          {SORTS.map(([v, label]) => (
            <option key={v} value={v}>
              {label}
            </option>
          ))}
        </select>
        {state.data && (
          <span className="ml-auto text-sm text-neutral-500">
            {results.length}
            {results.length !== all.length ? ` of ${all.length}` : ''} results
          </span>
        )}
      </div>

      {state.data?.errors?.map((e) => (
        <p key={e.source} className="text-sm text-amber-400">
          {e.message}; showing the other source only.
        </p>
      ))}
      {state.error && <p className="text-red-400">{state.error}</p>}
      {state.loading && !state.data && <p className="text-neutral-500">Searching…</p>}
      {!q && (
        <p className="text-neutral-500">
          Type at least two characters to search TMDB and AniList, or use Advanced filters to browse without a title.
        </p>
      )}
      {state.data && !results.length && (
        <p className="text-neutral-500">
          No results for “{q}”{filtered || type !== 'all' ? ' with these filters' : ''}.
        </p>
      )}

      <div className={`grid grid-cols-2 gap-x-4 gap-y-6 pt-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6 ${state.loading ? 'opacity-60' : ''}`}>
        {results.map((item) => (
          <PosterCard key={`${item.type}-${item.id}`} item={item} />
        ))}
      </div>
      {state.data?.more && (
        <div className="flex justify-center pt-4">
          <button
            onClick={loadMore}
            disabled={loadingMore}
            className="rounded-md bg-white/10 px-5 py-2 text-sm font-medium ring-1 ring-white/15 hover:bg-white/15 disabled:opacity-50"
          >
            {loadingMore ? 'Loading…' : 'More results'}
          </button>
        </div>
      )}
    </div>
  );
}

/** Search page: text search, or "Advanced filters" to browse by genre, year, language… */
export default function Search() {
  const [params, setParams] = useSearchParams();
  const advanced = params.get('mode') === 'advanced';

  // Each tab keeps its own filters; switching starts that tab clean (the query text survives).
  const switchTo = (mode) => {
    const next = new URLSearchParams();
    const q = params.get('q');
    if (q) next.set('q', q);
    if (mode === 'advanced') next.set('mode', 'advanced');
    setParams(next, { replace: true });
  };

  const tab = (active) =>
    `inline-flex items-center gap-2 border-b-2 px-1 pb-2 text-sm font-medium transition-colors duration-150 ${
      active ? 'border-accent text-white' : 'border-transparent text-neutral-400 hover:text-white'
    }`;

  return (
    <div className="page py-6">
      <div className="mb-5 flex gap-6 border-b border-white/10">
        <button onClick={() => switchTo('text')} className={tab(!advanced)} aria-pressed={!advanced}>
          <SearchIcon size={16} /> Search
        </button>
        <button onClick={() => switchTo('advanced')} className={tab(advanced)} aria-pressed={advanced}>
          <SlidersHorizontal size={16} /> Advanced filters
        </button>
      </div>
      {advanced ? <Browse source="all" embedded /> : <TextSearch params={params} setParams={setParams} />}
    </div>
  );
}
