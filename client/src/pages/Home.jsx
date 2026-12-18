import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { api } from '../lib/api.js';
import { useHotkeys } from '../lib/useHotkeys.js';
import { rowKeys } from '../lib/rowKeys.js';
import HeroBanner from '../components/HeroBanner.jsx';
import AsianNav from '../components/AsianNav.jsx';
import Row from '../components/Row.jsx';
import RowPoster from '../components/RowPoster.jsx';
import ContinueCard from '../components/ContinueCard.jsx';
import EpisodeCard from '../components/EpisodeCard.jsx';

const CARDS = { continue: ContinueCard, episode: EpisodeCard, poster: RowPoster };

const HERO_TYPES = [
  [null, 'All'],
  ['movie', 'Movies'],
  ['tv', 'Series'],
  ['anime', 'Anime'],
];

/** Small segmented switch. */
function Pills({ options, value, onChange, className = '' }) {
  return (
    <div className={`inline-flex rounded-lg bg-black/50 p-0.5 text-xs ring-1 ring-white/10 backdrop-blur ${className}`}>
      {options.map(([v, label]) => (
        <button
          key={label}
          onClick={() => onChange(v)}
          aria-pressed={v === value}
          className={`rounded-md px-3 py-1 font-medium transition-colors duration-150 ${v === value ? 'bg-white text-black' : 'text-neutral-300 hover:text-white'}`}
        >
          {label}
        </button>
      ))}
    </div>
  );
}

/** Rows that share one spot as tabs (Watching / Your watchlist). */
function TabbedRow({ rows, renderCards }) {
  const [active, setActive] = useState(rows[0].id);
  const row = rows.find((r) => r.id === active) || rows[0];
  const title =
    rows.length === 1 ? (
      row.title
    ) : (
      <div className="-ml-2 flex items-center gap-1">
        {rows.map((r) => (
          <button
            key={r.id}
            onClick={() => setActive(r.id)}
            aria-pressed={r.id === row.id}
            className={`rounded-md px-2 py-0.5 text-lg font-medium transition-colors duration-150 ${
              r.id === row.id ? 'text-white' : 'text-neutral-500 hover:text-neutral-300'
            }`}
          >
            {r.title} <span className="text-sm font-normal tabular-nums text-neutral-500">{r.items.length}</span>
          </button>
        ))}
      </div>
    );
  return (
    <Row key={row.id} title={title}>
      {renderCards(row)}
    </Row>
  );
}

const EMPTY_HINT = {
  movie: 'movies',
  tv: 'series',
  anime: 'anime',
  asian: 'Asian dramas or movies',
};

/** Home page, or one tab of it when type is 'movie', 'tv' or 'anime'. */
export default function Home({ type }) {
  const [state, setState] = useState({ loading: true, error: '', data: null });
  const [heroType, setHeroType] = useState(null); // home page toggle; tabs use their own type
  const [heroes, setHeroes] = useState({ loading: false, list: null });
  useHotkeys(rowKeys);

  const dropFromRow = (rowId, item) =>
    setState((s) => ({
      ...s,
      data: {
        ...s.data,
        rows: s.data.rows
          .map((r) => (r.id === rowId ? { ...r, items: r.items.filter((i) => !(i.type === item.type && i.id === item.id)) } : r))
          .filter((r) => r.items.length > 0),
      },
    }));
  const removeFromContinue = async (item) => {
    await api.removeFromContinue(item.type, item.id);
    dropFromRow('continue', item);
    return true;
  };
  // Watching row: takes the title out of your library; progress and history stay, and so does the
  // AniList entry (the sync never deletes AniList entries; Trakt only removes watchlist items)
  const removeFromLibrary = async (item) => {
    if (!window.confirm(`Remove "${item.title}" from your library?

Your progress and history are kept. Its AniList and Trakt entries stay too; remove them there if you want.`)) return false;
    await api.removeFromLibrary(item.type, item.id);
    dropFromRow('watching', item);
    return true;
  };

  useEffect(() => {
    const ctrl = new AbortController();
    setState({ loading: true, error: '', data: null });
    api.home(type, { signal: ctrl.signal }).then(
      (data) => setState({ loading: false, error: '', data }),
      (err) => err.name !== 'AbortError' && setState({ loading: false, error: err.message, data: null }),
    );
    return () => ctrl.abort();
  }, [type]);

  useEffect(() => {
    setHeroType(null);
    setHeroes({ loading: false, list: null });
  }, [type]);

  const pickHero = (t) => {
    setHeroType(t);
    if (t === null) return setHeroes({ loading: false, list: null }); // back to the page's own slides
    setHeroes((h) => ({ ...h, loading: true }));
    api.homeHero(t).then(
      (r) => setHeroes({ loading: false, list: r.heroes }),
      () => setHeroes({ loading: false, list: null }),
    );
  };

  if (state.loading) {
    return (
      <div className="space-y-8 px-gutter py-8">
        <div className="h-[50vh] animate-pulse rounded-lg bg-neutral-900" />
        {[0, 1].map((i) => (
          <div key={i} className="flex gap-4 overflow-hidden">
            {Array.from({ length: 8 }, (_, j) => (
              <div key={j} className="aspect-[2/3] w-36 shrink-0 animate-pulse rounded-md bg-neutral-900" />
            ))}
          </div>
        ))}
      </div>
    );
  }
  if (state.error) return <p className="p-8 text-red-400">{state.error}</p>;

  const { rows } = state.data;
  const heroList = heroes.list || state.data.heroes || [];
  const renderCards = (row) => {
    const Card = CARDS[row.kind] || RowPoster;
    return row.items.map((item) => (
      <Card
        key={`${item.type}-${item.id}-${item.season ?? ''}-${item.episode ?? ''}`}
        item={item}
        onRemove={row.id === 'continue' ? removeFromContinue : row.id === 'watching' ? removeFromLibrary : undefined}
        removeLabel={row.id === 'watching' ? 'from your library' : undefined}
      />
    ));
  };
  // Group rows that share a spot (row.group), keeping the first one's place.
  const blocks = [];
  for (const row of rows) {
    const g = row.group && blocks.find((b) => b.group === row.group);
    if (g) g.rows.push(row);
    else blocks.push({ group: row.group, rows: [row] });
  }
  const hero = heroList.length > 0;
  const hasPersonal = rows.some((r) => ['continue', 'up_next', 'new_episodes', 'watching', 'watchlist'].includes(r.id));

  return (
    <div className={`space-y-10 pb-16 ${hero ? '' : 'pt-8'}`}>
      {hero && (
        <HeroBanner
          heroes={heroList}
          loading={heroes.loading}
          toggle={
            type === 'asian' ? <AsianNav /> : type ? null : <Pills options={HERO_TYPES} value={heroType} onChange={pickHero} />
          }
        />
      )}

      <div className={`space-y-10 ${hero ? 'relative -mt-8 md:-mt-12' : ''}`}>
        {!hasPersonal && (
          <p className="px-gutter text-sm text-neutral-400">
            Your rows (continue watching, new episodes, watchlist) appear here once you start watching {type ? EMPTY_HINT[type] : ''} or{' '}
            <Link to="/search" className="text-white underline decoration-white/30 underline-offset-4 hover:decoration-white">
              add titles
            </Link>
            .
          </p>
        )}
        {blocks.map((b) =>
          b.group ? (
            <TabbedRow key={b.group} rows={b.rows} renderCards={renderCards} />
          ) : (
            <Row key={b.rows[0].id} title={b.rows[0].title}>
              {renderCards(b.rows[0])}
            </Row>
          ),
        )}
      </div>
    </div>
  );
}
