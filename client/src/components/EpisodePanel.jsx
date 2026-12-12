import { useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router';
import { Check, Image, LayoutList, Search } from 'lucide-react';
import { api } from '../lib/api.js';

const RANGE = 100; // anime with more episodes than this get range chips (1–100, 101–200, …)

const fmtDate = (d) =>
  d ? new Date(d.length === 10 ? `${d}T12:00:00` : d).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' }) : '';

/** One row in the list: thumbnail (or just the number), title, overview, date. */
function EpisodeRow({ href, number, title, overview, date, thumb, current, progress, compact, future }) {
  const ref = useRef(null);
  useEffect(() => {
    const el = ref.current;
    const box = el?.closest('[data-episode-scroll]');
    if (current && box) box.scrollTop = el.offsetTop - box.clientHeight / 2 + el.clientHeight / 2;
  }, [current]);
  const pct = progress && !progress.watched && progress.duration_sec ? Math.min(100, (progress.position_sec / progress.duration_sec) * 100) : 0;

  const body = (
    <>
      {!compact && (
        <div className="relative aspect-video w-32 shrink-0 overflow-hidden rounded bg-neutral-800">
          {thumb && <img src={thumb} alt="" loading="lazy" className="h-full w-full object-cover" />}
          <span className="absolute bottom-1 left-1 rounded bg-black/75 px-1.5 py-0.5 text-[11px] font-medium leading-4">Ep {number}</span>
          {pct > 0 && (
            <div className="absolute inset-x-0 bottom-0 h-0.5 bg-white/20">
              <div className="h-full bg-accent" style={{ width: `${pct}%` }} />
            </div>
          )}
        </div>
      )}
      <div className="min-w-0 flex-1">
        <div className="flex items-start gap-2">
          {compact && title !== `Episode ${number}` && <span className="w-8 shrink-0 text-right text-neutral-500 tabular-nums">{number}</span>}
          <span className={`line-clamp-1 flex-1 text-sm font-medium ${current ? 'text-white' : 'text-neutral-200'}`}>{title}</span>
          {progress?.watched && <Check size={14} className="mt-0.5 shrink-0 text-emerald-400" aria-label="Watched" />}
        </div>
        {!compact && overview && <p className="mt-0.5 line-clamp-2 text-xs leading-snug text-neutral-400">{overview}</p>}
        {!compact && date && <p className="mt-1 text-right text-[11px] text-neutral-500">{fmtDate(date)}</p>}
      </div>
    </>
  );

  const cls = `flex gap-3 rounded-md p-1.5 transition-colors duration-150 ${
    current ? 'bg-accent/25 ring-1 ring-accent' : future ? 'opacity-40' : 'hover:bg-white/5'
  } ${compact ? 'items-center' : ''}`;

  if (future) {
    return (
      <div ref={ref} className={cls} title="Not aired yet">
        {body}
      </div>
    );
  }
  return (
    <Link ref={ref} to={href} className={cls} aria-current={current ? 'true' : undefined}>
      {body}
    </Link>
  );
}

/**
 * The episode picker next to the player: season switcher (TV), filter,
 * thumbnail or compact view, current episode highlighted and scrolled to.
 */
export default function EpisodePanel({ media, target, progress }) {
  const isAnime = media.type === 'anime';
  const id = isAnime ? media.anilist_id : media.tmdb_id;
  const [season, setSeason] = useState(target.season);
  const [seasonData, setSeasonData] = useState(null);
  const [filter, setFilter] = useState('');
  const [compact, setCompact] = useState(() => localStorage.getItem('wt.episodes.compact') === '1');
  const [range, setRange] = useState(() => Math.floor((target.episode - 1) / RANGE));

  useEffect(() => setSeason(target.season), [target.season]);
  useEffect(() => setRange(Math.floor((target.episode - 1) / RANGE)), [target.episode]);
  useEffect(() => localStorage.setItem('wt.episodes.compact', compact ? '1' : '0'), [compact]);

  useEffect(() => {
    if (isAnime) return undefined;
    const ctrl = new AbortController();
    setSeasonData(null);
    api.season(id, season, { signal: ctrl.signal }).then(setSeasonData, (err) => {
      if (err.name !== 'AbortError') setSeasonData({ episodes: [], error: err.message });
    });
    return () => ctrl.abort();
  }, [isAnime, id, season]);

  const byEpisode = useMemo(() => new Map(progress.map((p) => [`${p.season}:${p.episode}`, p])), [progress]);
  const today = new Date().toISOString().slice(0, 10);

  // A uniform list for both kinds: { number, title, overview, date, thumb, future }
  const episodes = useMemo(() => {
    if (isAnime) {
      const total = media.total_episodes || media.aired_episodes || 0;
      const aired = media.aired_episodes ?? total;
      const info = media.episode_info || {};
      return Array.from({ length: Math.max(total, aired) }, (_, i) => {
        const n = i + 1;
        return {
          number: n,
          title: info[n]?.title || `Episode ${n}`,
          thumb: info[n]?.thumb || null,
          overview: info[n]?.overview || '',
          date: info[n]?.air_date || null,
          future: n > aired,
        };
      });
    }
    return (seasonData?.episodes || []).map((e) => ({
      number: e.episode_number,
      title: e.name || `Episode ${e.episode_number}`,
      overview: e.overview,
      date: e.air_date,
      thumb: e.still,
      future: !e.air_date || e.air_date > today,
    }));
  }, [isAnime, media, seasonData, today]);

  const hasThumbs = episodes.some((e) => e.thumb);
  const ranges = isAnime && episodes.length > RANGE ? Math.ceil(episodes.length / RANGE) : 0;
  const q = filter.trim().toLowerCase();
  const shown = episodes.filter((e) => {
    if (q) return String(e.number) === q || e.title.toLowerCase().includes(q);
    if (ranges) return Math.floor((e.number - 1) / RANGE) === range;
    return true;
  });
  const epSeason = isAnime ? 0 : season;
  const seasons = (media.seasons || []).filter((s) => s.episode_count > 0);

  return (
    <div className="flex h-full min-h-0 flex-col rounded-lg bg-neutral-900 ring-1 ring-white/10">
      <div className="flex flex-wrap items-center gap-2 border-b border-white/10 p-2">
        {seasons.length > 0 && (
          <select
            value={season}
            onChange={(e) => setSeason(Number(e.target.value))}
            className="rounded-md bg-neutral-800 px-2 py-1.5 text-sm ring-1 ring-white/10"
            aria-label="Season"
          >
            {seasons.map((s) => (
              <option key={s.season_number} value={s.season_number}>
                {s.name}
              </option>
            ))}
          </select>
        )}
        {ranges > 0 && (
          <select
            value={range}
            onChange={(e) => setRange(Number(e.target.value))}
            className="rounded-md bg-neutral-800 px-2 py-1.5 text-sm ring-1 ring-white/10"
            aria-label="Episode range"
          >
            {Array.from({ length: ranges }, (_, i) => (
              <option key={i} value={i}>
                {i * RANGE + 1}–{Math.min((i + 1) * RANGE, episodes.length)}
              </option>
            ))}
          </select>
        )}
        <label className="relative min-w-0 flex-1">
          <Search size={14} className="pointer-events-none absolute left-2 top-1/2 -translate-y-1/2 text-neutral-500" />
          <input
            value={filter}
            onChange={(e) => setFilter(e.target.value)}
            placeholder="Filter episodes…"
            className="w-full rounded-md bg-neutral-800 py-1.5 pl-7 pr-2 text-sm ring-1 ring-white/10 placeholder:text-neutral-500 focus:outline-none focus:ring-white/30"
          />
        </label>
        {hasThumbs && <button
          onClick={() => setCompact((c) => !c)}
          className="rounded-md p-1.5 text-neutral-400 ring-1 ring-white/10 hover:text-white"
          title={compact ? 'Show thumbnails' : 'Compact list'}
          aria-label={compact ? 'Show thumbnails' : 'Compact list'}
        >
          {compact ? <Image size={16} /> : <LayoutList size={16} />}
        </button>}
      </div>

      <div data-episode-scroll className="relative min-h-0 flex-1 space-y-1 overflow-y-auto p-2">
        {!isAnime && !seasonData && <p className="p-3 text-sm text-neutral-500">Loading episodes…</p>}
        {seasonData?.error && <p className="p-3 text-sm text-red-400">{seasonData.error}</p>}
        {(isAnime || seasonData) && shown.length === 0 && !seasonData?.error && (
          <p className="p-3 text-sm text-neutral-500">{q ? 'No episode matches.' : 'No episodes listed.'}</p>
        )}
        {shown.map((e) => (
          <EpisodeRow
            key={e.number}
            {...e}
            compact={compact || !hasThumbs}
            href={`/watch/${media.type}/${id}/${epSeason}/${e.number}`}
            current={epSeason === target.season && e.number === target.episode}
            progress={byEpisode.get(`${epSeason}:${e.number}`)}
          />
        ))}
      </div>
    </div>
  );
}

/** "Season 2 Part 2" out of "Mushoku Tensei: Jobless Reincarnation Season 2 Part 2". */
function seasonLabel(first, title, i) {
  if (i === 0) return 'Season 1';
  let n = 0;
  while (n < first.length && first[n] === title[n]) n++;
  const cut = first.lastIndexOf(' ', n) + 1; // back to a word boundary
  const rest = title.slice(n === first.length ? n : cut).replace(/^[\s:\-–]+/, '').trim();
  return rest && rest.length <= 30 ? rest : `Season ${i + 1}`;
}

/** Anime franchise seasons (prequels/sequels on AniList), the current one marked. */
export function AnimeSeasons({ anilistId }) {
  const [seasons, setSeasons] = useState(null);
  useEffect(() => {
    const ctrl = new AbortController();
    api.animeSeasons(anilistId, { signal: ctrl.signal }).then(
      (r) => setSeasons(r.seasons),
      () => setSeasons([]),
    );
    return () => ctrl.abort();
  }, [anilistId]);

  if (!seasons || seasons.length < 2) return null;
  return (
    <section>
      <h2 className="mb-3 text-sm font-medium text-neutral-400">Seasons</h2>
      <div className="grid grid-cols-2 gap-2">
        {seasons.map((s, i) => {
          const current = s.id === Number(anilistId);
          return (
            <Link
              key={s.id}
              to={`/watch/anime/${s.id}`}
              title={s.title}
              className={`relative flex h-20 items-end overflow-hidden rounded-md bg-neutral-800 p-2 ring-1 ${
                current ? 'ring-2 ring-accent' : 'ring-white/10 hover:ring-white/40'
              }`}
            >
              {s.poster && <img src={s.poster} alt="" loading="lazy" className="absolute inset-0 h-full w-full object-cover opacity-50" />}
              <div className="absolute inset-0 bg-gradient-to-t from-black/90 to-black/10" />
              <div className="relative min-w-0">
                {current && <span className="mb-0.5 inline-block rounded bg-accent px-1 text-[11px] font-medium leading-4">Current</span>}
                <div className="line-clamp-1 text-sm font-medium leading-tight">{seasonLabel(seasons[0].title, s.title, i)}</div>
                <div className="truncate text-[11px] text-neutral-300">
                  {[s.year, s.episodes ? `${s.episodes} ep` : null].filter(Boolean).join(' · ') || 'Upcoming'}
                </div>
              </div>
            </Link>
          );
        })}
      </div>
    </section>
  );
}
