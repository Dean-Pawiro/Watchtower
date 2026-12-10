import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router';
import { api } from '../lib/api.js';
import AsianNav from '../components/AsianNav.jsx';
import PosterCard from '../components/PosterCard.jsx';

const ASIAN_LANGS = [
  ['all', 'All countries'],
  ['ko', 'Korea'],
  ['zh', 'China / Hong Kong / Taiwan'],
  ['ja', 'Japan'],
  ['th', 'Thailand'],
  ['tl', 'Philippines'],
  ['sea', 'Indonesia / Vietnam / Malaysia'],
];
const ALL_LANGS = [
  ['all', 'Any language'],
  ['en', 'English'],
  ['ko', 'Korean'],
  ['ja', 'Japanese'],
  ['zh', 'Chinese'],
  ['es', 'Spanish'],
  ['fr', 'French'],
  ['de', 'German'],
  ['it', 'Italian'],
  ['pt', 'Portuguese'],
  ['hi', 'Indian languages'],
  ['tr', 'Turkish'],
  ['nl', 'Dutch'],
  ['th', 'Thai'],
  ['tl', 'Filipino'],
  ['sea', 'Indonesian / Vietnamese / Malay'],
];
const KINDS = {
  tv: 'Series',
  movie: 'Movies',
  anime: 'Anime',
};
const SORTS = [
  ['popular', 'Popular'],
  ['new', 'Newest'],
  ['rating', 'Top rated'],
];
const STATUSES = [
  ['', 'Any status'],
  ['airing', 'Airing'],
  ['ended', 'Finished'],
  ['upcoming', 'Upcoming'],
];
const MOVIE_STATUSES = [
  ['', 'Any status'],
  ['ended', 'Released'],
  ['upcoming', 'Upcoming'],
];
const FORMATS = [
  ['', 'Any format'],
  ['TV', 'TV'],
  ['TV_SHORT', 'TV short'],
  ['MOVIE', 'Movie'],
  ['ONA', 'ONA'],
  ['OVA', 'OVA'],
  ['SPECIAL', 'Special'],
];
const SEASONS = [
  ['', 'Any season'],
  ['WINTER', 'Winter'],
  ['SPRING', 'Spring'],
  ['SUMMER', 'Summer'],
  ['FALL', 'Fall'],
];
const RATINGS = [
  ['', 'Any rating'],
  ...[9, 8, 7, 6, 5].map((n) => [String(n), `${n}+`]),
];
const THIS_YEAR = new Date().getFullYear();
const YEARS = Array.from({ length: THIS_YEAR - 1919 }, (_, i) => THIS_YEAR + 1 - i);

const PAGES = {
  asian: {
    title: 'Browse Asian dramas and movies',
    nav: true,
    kinds: ['tv', 'movie'],
    langs: ASIAN_LANGS,
    defaults: { kind: 'tv', lang: 'all', sort: 'popular' },
  },
  vivamax: {
    title: 'Vivamax',
    note: 'Filipino films and series from Vivamax. Many are rated 18+.',
    nav: true,
    kinds: ['movie', 'tv'],
    langs: null,
    defaults: { kind: 'movie', lang: 'all', sort: 'new' },
  },
  all: {
    kinds: ['movie', 'tv', 'anime'],
    langs: ALL_LANGS,
    defaults: { kind: 'movie', lang: 'all', sort: 'popular' },
  },
};

const FILTER_KEYS = ['kind', 'lang', 'sort', 'status', 'genre', 'year_from', 'year_to', 'min_rating', 'format', 'season'];

const select = 'rounded-md bg-neutral-900 px-2.5 py-1.5 text-sm ring-1 ring-white/10 focus:outline-none focus:ring-white/30';

function Select({ value, onChange, options, label }) {
  return (
    <select value={value} onChange={(e) => onChange(e.target.value)} className={select} aria-label={label}>
      {options.map(([v, text]) => (
        <option key={v} value={v}>
          {text}
        </option>
      ))}
    </select>
  );
}

/**
 * A filterable, paged poster grid. source 'asian' filters by Asian country,
 * 'vivamax' by the Vivamax studio, 'all' is the search page's advanced filters
 * (any language; anime from AniList). Filters live in the URL.
 */
export default function Browse({ source, embedded = false }) {
  const page = PAGES[source];
  const [params, setParams] = useSearchParams();
  const f = Object.fromEntries(FILTER_KEYS.map((k) => [k, params.get(k) || page.defaults[k] || '']));
  if (!page.kinds.includes(f.kind)) f.kind = page.defaults.kind;
  const anime = f.kind === 'anime';

  const [genres, setGenres] = useState({ tv: [], movie: [], anime: [] });
  const [list, setList] = useState({ items: [], page: 0, total_pages: 0, total_results: 0 });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const query = (pageNo) => {
    const q = { source, kind: f.kind, sort: f.sort, page: pageNo };
    if (page.langs && !anime) q.lang = f.lang;
    for (const k of ['status', 'genre', 'year_from', 'year_to', 'min_rating']) if (f[k]) q[k] = f[k];
    if (anime) for (const k of ['format', 'season']) if (f[k]) q[k] = f[k];
    return q;
  };
  const key = JSON.stringify(query(1));

  useEffect(() => {
    api.browseGenres().then(setGenres, () => {});
  }, []);

  useEffect(() => {
    const ctrl = new AbortController();
    setLoading(true);
    setError('');
    api.browse(query(1), { signal: ctrl.signal }).then(
      (r) => {
        setList(r);
        setLoading(false);
      },
      (err) => {
        if (err.name === 'AbortError') return;
        setError(err.message);
        setLoading(false);
      },
    );
    return () => ctrl.abort();
  }, [key]); // eslint-disable-line react-hooks/exhaustive-deps

  const more = () => {
    setLoading(true);
    api.browse(query(list.page + 1)).then(
      (r) => {
        setList((l) => {
          const seen = new Set(l.items.map((i) => `${i.type}-${i.id}`));
          return { ...r, items: [...l.items, ...r.items.filter((i) => !seen.has(`${i.type}-${i.id}`))] };
        });
        setLoading(false);
      },
      (err) => {
        setError(err.message);
        setLoading(false);
      },
    );
  };

  const set = (k, v) => {
    const next = new URLSearchParams(params);
    if (v === '' || v === page.defaults[k]) next.delete(k);
    else next.set(k, v);
    if (k === 'kind') ['genre', 'format', 'season', 'status'].forEach((x) => next.delete(x)); // differ per kind
    setParams(next, { replace: true });
  };
  const active = FILTER_KEYS.some((k) => k !== 'kind' && params.get(k));
  const reset = () => {
    const next = new URLSearchParams(params);
    FILTER_KEYS.forEach((k) => k !== 'kind' && next.delete(k));
    setParams(next, { replace: true });
  };

  const yearOptions = (label) => [['', label], ...YEARS.map((y) => [String(y), String(y)])];
  const count = list.total_results.toLocaleString();

  return (
    <div className={embedded ? 'space-y-6' : 'mx-auto max-w-7xl space-y-6 px-4 pb-16 pt-6 sm:px-6'}>
      {page.title && (
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h1 className="text-2xl font-bold">{page.title}</h1>
            {page.note && <p className="mt-1 text-sm text-neutral-400">{page.note}</p>}
          </div>
          {page.nav && <AsianNav />}
        </div>
      )}

      <div className="flex flex-wrap items-center gap-2">
        <div className="inline-flex rounded-md bg-neutral-900 p-0.5 text-sm ring-1 ring-white/10">
          {page.kinds.map((v) => (
            <button
              key={v}
              onClick={() => set('kind', v)}
              aria-pressed={f.kind === v}
              className={`rounded px-3 py-1 font-medium ${f.kind === v ? 'bg-white text-black' : 'text-neutral-300 hover:text-white'}`}
            >
              {KINDS[v]}
            </button>
          ))}
        </div>
        {page.langs && !anime && <Select label="Language" value={f.lang} onChange={(v) => set('lang', v)} options={page.langs} />}
        <Select
          label="Genre"
          value={f.genre}
          onChange={(v) => set('genre', v)}
          options={[['', 'All genres'], ...(genres[f.kind] || []).map((g) => [String(g.id), g.name])]}
        />
        {anime && <Select label="Format" value={f.format} onChange={(v) => set('format', v)} options={FORMATS} />}
        {anime && <Select label="Season" value={f.season} onChange={(v) => set('season', v)} options={SEASONS} />}
        <Select label="From year" value={f.year_from} onChange={(v) => set('year_from', v)} options={yearOptions('From year')} />
        <Select label="To year" value={f.year_to} onChange={(v) => set('year_to', v)} options={yearOptions('To year')} />
        <Select
          label="Status"
          value={f.status}
          onChange={(v) => set('status', v)}
          options={f.kind === 'movie' ? MOVIE_STATUSES : STATUSES}
        />
        <Select label="Minimum rating" value={f.min_rating} onChange={(v) => set('min_rating', v)} options={RATINGS} />
        <Select label="Sort" value={f.sort} onChange={(v) => set('sort', v)} options={SORTS} />
        {active && (
          <button onClick={reset} className="px-2 text-sm text-neutral-400 underline-offset-4 hover:text-white hover:underline">
            Reset
          </button>
        )}
        {/* AniList reports 5000 for any large result set, so no count then */}
        {!loading && !error && !list.total_capped && <span className="ml-auto text-sm text-neutral-500">{count} titles</span>}
      </div>

      {error && <p className="text-red-400">{error}</p>}

      <div className={`grid grid-cols-2 gap-x-4 gap-y-6 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6 ${loading && list.items.length ? 'opacity-60' : ''}`}>
        {list.items.map((item) => (
          <PosterCard key={`${item.type}-${item.id}`} item={item} />
        ))}
        {loading &&
          list.items.length === 0 &&
          Array.from({ length: 12 }, (_, i) => <div key={i} className="aspect-[2/3] animate-pulse rounded-md bg-neutral-900" />)}
      </div>

      {!loading && !error && list.items.length === 0 && <p className="text-neutral-400">Nothing matches these filters.</p>}

      {list.page > 0 && list.page < list.total_pages && (
        <div className="text-center">
          <button
            onClick={more}
            disabled={loading}
            className="rounded-md px-5 py-2 text-sm font-semibold ring-1 ring-white/20 hover:ring-white/50 disabled:opacity-50"
          >
            {loading ? 'Loading…' : 'Load more'}
          </button>
        </div>
      )}
    </div>
  );
}
