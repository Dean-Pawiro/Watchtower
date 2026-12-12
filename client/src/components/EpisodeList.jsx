import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router';
import { Check, CheckCheck, Circle, ListChecks, Play } from 'lucide-react';
import { api } from '../lib/api.js';
import ScrollStrip from './ScrollStrip.jsx';

function ProgressBar({ p }) {
  if (!p) return null;
  if (p.watched) return <span className="mt-2 inline-flex items-center gap-1 text-xs font-medium text-emerald-400"><Check size={14} /> Watched</span>;
  if (!p.duration_sec || !p.position_sec) return null;
  const left = Math.max(1, Math.round((p.duration_sec - p.position_sec) / 60));
  return <span className="mt-2 inline-block text-xs tabular-nums text-neutral-400">{left} min left</span>;
}

/** Where playback stopped: the red rail along the bottom of an episode still. */
function StillRail({ p }) {
  if (!p || p.watched || !p.duration_sec || !p.position_sec) return null;
  const pct = Math.min(100, (p.position_sec / p.duration_sec) * 100);
  return (
    <span className="absolute inset-x-0 bottom-0 h-1 bg-black/50">
      <span className="block h-1 bg-accent" style={{ width: `${pct}%` }} />
    </span>
  );
}

const key = (s, e) => `${s}:${e}`;

const smallBtn =
  'inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm text-neutral-300 ring-1 ring-white/15 transition-[box-shadow,color] duration-150 hover:text-white hover:ring-white/40 disabled:opacity-50';

/** Runs a mark/unmark call and hands the new library + progress to the page. */
function useMarks(onChange) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const run = async (call) => {
    setBusy(true);
    setError('');
    try {
      onChange?.(await call());
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  };
  return { busy, error, run };
}

/** TV: seasons tabs + episodes from TMDB. Anime: numbered episodes from AniList. */
export default function EpisodeList({ media, progress, onChange }) {
  const byEpisode = useMemo(() => new Map(progress.map((p) => [key(p.season, p.episode), p])), [progress]);
  if (media.type === 'anime') return <AnimeEpisodes media={media} byEpisode={byEpisode} onChange={onChange} />;
  return <TvSeasons media={media} byEpisode={byEpisode} onChange={onChange} />;
}

function AnimeEpisodes({ media, byEpisode, onChange }) {
  const [editing, setEditing] = useState(false);
  const { busy, error, run } = useMarks(onChange);
  const id = media.anilist_id;
  const count = media.aired_episodes || media.total_episodes || 0;
  if (!count) return <p className="text-sm text-neutral-500">No episodes have aired yet.</p>;

  const tile = (p) =>
    `rounded-md px-2 py-2 text-center text-sm ring-1 transition-[box-shadow,color,background-color] duration-150 hover:ring-white/50 ${
      p?.watched ? 'bg-emerald-500/15 text-emerald-300 ring-emerald-500/30' : 'bg-neutral-900 ring-white/10'
    }`;

  return (
    <div>
      <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-neutral-400">
          {count}
          {media.total_episodes && media.total_episodes !== count ? ` of ${media.total_episodes}` : ''} episodes
          {media.next_episode && ` · episode ${media.next_episode.episode} airs ${new Date(media.next_episode.air_date).toLocaleDateString()}`}
        </p>
        <div className="flex gap-2">
          {editing && (
            <button disabled={busy} onClick={() => run(() => api.markEpisodes('anime', id, 'season', 0))} className={smallBtn}>
              <CheckCheck size={16} /> Mark all watched
            </button>
          )}
          <button
            onClick={() => setEditing((e) => !e)}
            className={editing ? 'inline-flex items-center gap-1.5 rounded-md bg-white px-3 py-1.5 text-sm font-medium text-black' : smallBtn}
          >
            <ListChecks size={16} /> {editing ? 'Done' : 'Edit marks'}
          </button>
        </div>
      </div>
      {editing && (
        <p className="mb-3 text-xs text-neutral-500">
          Click an episode to mark it and every episode before it as watched. Click a watched one to unmark just that one.
        </p>
      )}
      {error && <p className="mb-2 text-sm text-red-400">{error}</p>}
      <div className={`grid grid-cols-4 gap-2 sm:grid-cols-8 lg:grid-cols-12 ${busy ? 'opacity-60' : ''}`}>
        {Array.from({ length: count }, (_, i) => i + 1).map((n) => {
          const p = byEpisode.get(key(0, n));
          if (editing) {
            return (
              <button
                key={n}
                disabled={busy}
                onClick={() => run(() => (p?.watched ? api.unmark('anime', id, 0, n) : api.markEpisodes('anime', id, 'upto', 0, n)))}
                title={p?.watched ? `Unmark episode ${n}` : `Mark episodes 1-${n} watched`}
                className={tile(p)}
              >
                {n}
              </button>
            );
          }
          return (
            <Link key={n} to={`/watch/anime/${id}/0/${n}`} title={`Play episode ${n}`} className={tile(p)}>
              {n}
              <ProgressBar p={p && !p.watched ? p : null} />
            </Link>
          );
        })}
      </div>
    </div>
  );
}

function TvSeasons({ media, byEpisode, onChange }) {
  const seasons = media.seasons || [];
  const first = seasons.find((s) => s.season_number > 0) || seasons[0];
  const [season, setSeason] = useState(first?.season_number);
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const marks = useMarks(onChange);
  const id = media.tmdb_id;

  useEffect(() => {
    if (season === undefined) return;
    const ctrl = new AbortController();
    setData(null);
    setError('');
    api.season(id, season, { signal: ctrl.signal }).then(setData, (err) => {
      if (err.name !== 'AbortError') setError(err.message);
    });
    return () => ctrl.abort();
  }, [id, season]);

  if (!seasons.length) return <p className="text-sm text-neutral-500">No season information.</p>;

  const today = new Date().toISOString().slice(0, 10);
  const isSpecials = season === 0;

  return (
    <div>
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <ScrollStrip activeKey={season} className="-mx-1 min-w-0 flex-1">
          {seasons.map((s) => (
            <button
              key={s.season_number}
              data-active={s.season_number === season}
              onClick={() => setSeason(s.season_number)}
              className={`shrink-0 rounded-md px-3 py-1 text-sm ring-1 transition-[box-shadow,color,background-color] duration-150 ${
                s.season_number === season ? 'bg-white text-black ring-white' : 'text-neutral-300 ring-white/15 hover:text-white hover:ring-white/40'
              }`}
            >
              {s.name}
            </button>
          ))}
        </ScrollStrip>
        {data && !isSpecials && (
          <button disabled={marks.busy} onClick={() => marks.run(() => api.markEpisodes('tv', id, 'season', season))} className={`${smallBtn} shrink-0`}>
            <CheckCheck size={16} /> Mark season watched
          </button>
        )}
      </div>

      {(error || marks.error) && <p className="mb-2 text-sm text-red-400">{error || marks.error}</p>}
      {!data && !error && <p className="text-sm text-neutral-500">Loading episodes…</p>}

      {data && (
        <ol className={`divide-y divide-white/[0.06] border-y border-white/[0.06] ${marks.busy ? 'opacity-60' : ''}`}>
          {data.episodes.map((ep) => {
            const n = ep.episode_number;
            const p = byEpisode.get(key(season, n));
            const upcoming = !ep.air_date || ep.air_date > today;
            return (
              <li key={n} className="flex items-start gap-4 py-4 sm:gap-5">
                <Link
                  to={`/watch/tv/${id}/${season}/${n}`}
                  aria-label={`Play episode ${n}`}
                  className="group relative aspect-video w-36 shrink-0 overflow-hidden rounded-md bg-neutral-800 ring-1 ring-white/5 sm:w-48"
                >
                  {ep.still && <img src={ep.still} alt="" loading="lazy" className="h-full w-full object-cover" />}
                  <StillRail p={p} />
                  <span className="absolute inset-0 grid place-items-center bg-black/0 text-2xl opacity-0 transition-[opacity,background-color] duration-150 group-hover:bg-black/50 group-hover:opacity-100">
                    <Play size={28} className="fill-current" />
                  </span>
                </Link>
                <div className="min-w-0 flex-1 pt-0.5">
                  <div className="flex flex-wrap items-baseline gap-x-3">
                    <h4 className="font-medium">
                      <span className="mr-2 tabular-nums text-neutral-500">{n}</span>
                      {ep.name}
                    </h4>
                    <span className="text-xs tabular-nums text-neutral-500">
                      {[ep.air_date && (upcoming ? `Airs ${ep.air_date}` : ep.air_date), ep.runtime && `${ep.runtime} min`]
                        .filter(Boolean)
                        .join(' · ')}
                    </span>
                  </div>
                  <p className="mt-1 line-clamp-2 max-w-3xl text-sm leading-relaxed text-neutral-400">{ep.overview}</p>
                  <ProgressBar p={p} />
                </div>
                {!upcoming && !isSpecials && (
                  <button
                    disabled={marks.busy}
                    onClick={() =>
                      marks.run(() => (p?.watched ? api.unmark('tv', id, season, n) : api.markEpisodes('tv', id, 'upto', season, n)))
                    }
                    title={p?.watched ? 'Unmark this episode' : 'Mark watched up to here (earlier episodes and seasons too)'}
                    aria-label={p?.watched ? `Unmark episode ${n}` : `Mark watched up to episode ${n}`}
                    className={`grid h-8 w-8 shrink-0 place-items-center rounded-full ring-1 transition-[box-shadow,color] duration-150 ${
                      p?.watched
                        ? 'text-emerald-400 ring-emerald-500/40 hover:ring-emerald-400'
                        : 'text-neutral-500 ring-white/15 hover:text-white hover:ring-white/40'
                    }`}
                  >
                    {p?.watched ? <Check size={16} /> : <Circle size={16} />}
                  </button>
                )}
              </li>
            );
          })}
        </ol>
      )}
    </div>
  );
}
