import { useState } from 'react';
import { Link } from 'react-router';
import { Clapperboard } from 'lucide-react';
import { AgeRating, Rating } from './Meta.jsx';
import LibraryControl from './LibraryControl.jsx';
import PosterCard from './PosterCard.jsx';
import { TYPE_LABELS } from '../lib/labels.js';

const card = 'rounded-lg bg-neutral-900 p-4 ring-1 ring-white/10 sm:p-5';

// FINISHED -> Finished, TV_SHORT -> TV short; short codes (TV, OVA, ONA) stay upper case
const pretty = (v) => {
  if (!v) return null;
  const [first, ...rest] = String(v).split('_');
  const head = first.length <= 3 ? first : first[0] + first.slice(1).toLowerCase();
  return [head, ...rest.map((w) => w.toLowerCase())].join(' ');
};
const fmtDate = (d) =>
  d ? new Date(d.length === 10 ? `${d}T12:00:00` : d).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' }) : null;

/** Long text clipped to a few lines with a "More" toggle. */
function Clamp({ text, lines = 3 }) {
  const [open, setOpen] = useState(false);
  if (!text) return null;
  const long = text.length > 260;
  return (
    <div>
      <p className={`whitespace-pre-line text-sm leading-relaxed text-neutral-300 ${open || !long ? '' : lines === 2 ? 'line-clamp-2' : 'line-clamp-3'}`}>
        {text}
      </p>
      {long && (
        <button onClick={() => setOpen((o) => !o)} className="mt-1 text-xs text-neutral-400 hover:text-white">
          {open ? 'Less' : 'More'}
        </button>
      )}
    </div>
  );
}

/** The current episode (or the movie): number + title, date, overview, and the player controls. */
export function EpisodeInfo({ media, target, episode, controls }) {
  const anime = media.type === 'anime';
  const info = anime ? media.episode_info?.[target.episode] : null;
  const name = media.type === 'movie' ? media.title : episode?.name || info?.title;
  const heading =
    media.type === 'movie' ? name : media.type === 'tv' ? `S${target.season} E${target.episode}${name ? `. ${name}` : ''}` : `${target.episode}. ${name || `Episode ${target.episode}`}`;
  const ep = episode || (info ? { air_date: info.air_date, runtime: info.runtime, overview: info.overview } : null);
  const facts = [
    fmtDate(ep?.air_date),
    ep?.runtime ? `${ep.runtime} min` : media.type !== 'tv' && media.runtime ? `${media.runtime} min` : null,
  ].filter(Boolean);

  return (
    <section className={`${card} space-y-3`}>
      <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
        <h2 className="text-lg font-semibold">{heading}</h2>
        {facts.map((f) => (
          <span key={f} className="rounded bg-white/5 px-2 py-0.5 text-xs text-neutral-400 ring-1 ring-white/10">
            {f}
          </span>
        ))}
      </div>
      {controls}
      {media.type !== 'movie' && ep?.overview && (
        <div className="border-t border-white/10 pt-3">
          <Clamp text={ep.overview} lines={2} />
        </div>
      )}
    </section>
  );
}

/** Poster, title, genres, overview and a facts grid for the title being watched. */
export function MediaInfo({ media: m, href, library, onLibrary }) {
  const id = m.type === 'anime' ? m.anilist_id : m.tmdb_id;
  const seasons = m.seasons?.filter((s) => s.season_number > 0).length;
  const facts = [
    ['Type', m.type === 'anime' ? pretty(m.format) || 'Anime' : TYPE_LABELS[m.type]],
    ['Status', pretty(m.status)],
    ['Year', m.year],
    ['Age rating', m.certification ? <AgeRating key="a" cert={m.certification} /> : null],
    ['Seasons', m.type === 'tv' ? seasons || null : null],
    ['Episodes', m.type !== 'movie' ? m.total_episodes || (m.aired_episodes ? `${m.aired_episodes} so far` : null) : null],
    ['Length', m.runtime ? `${m.runtime} min${m.type === 'movie' ? '' : ' / ep'}` : null],
    ['Rating', m.rating ? <Rating key="r" value={m.rating} /> : null],
    ['Studio', m.studios?.length ? m.studios.join(', ') : null],
    ['Next episode', m.next_episode ? `Ep ${m.next_episode.episode}${m.next_episode.air_date ? ` · ${fmtDate(m.next_episode.air_date)}` : ''}` : null],
  ].filter(([, v]) => v);

  return (
    <section className={`${card} flex flex-col gap-5 sm:flex-row`}>
      <Link to={href} className="w-32 shrink-0 self-start sm:w-40">
        {m.poster ? (
          <img src={m.poster} alt="" className="w-full rounded-md ring-1 ring-white/10" />
        ) : (
          <div className="grid aspect-[2/3] place-items-center rounded-md bg-neutral-800 text-xs text-neutral-500">No poster</div>
        )}
      </Link>
      <div className="min-w-0 flex-1 space-y-3">
        <div>
          <Link to={href} className="text-xl font-bold hover:underline md:text-2xl">
            {m.title}
          </Link>
          {m.original_title && m.original_title !== m.title && <p className="text-sm italic text-neutral-400">{m.original_title}</p>}
        </div>
        {m.genres?.length > 0 && (
          <div className="flex flex-wrap gap-1.5">
            {m.genres.map((g) => (
              <span key={g} className="rounded-full bg-white/10 px-2.5 py-0.5 text-xs">
                {g}
              </span>
            ))}
          </div>
        )}
        <Clamp text={m.overview || 'No overview available.'} />
        <dl className="grid grid-cols-2 gap-x-6 gap-y-1.5 text-sm md:grid-cols-3">
          {facts.map(([k, v]) => (
            <div key={k} className="min-w-0">
              <dt className="inline text-neutral-500">{k}: </dt>
              <dd className="inline font-medium text-neutral-200">{v}</dd>
            </div>
          ))}
        </dl>
        <div className="flex flex-wrap items-start gap-2 pt-1">
          <LibraryControl type={m.type} id={id} library={library} onChange={onLibrary} />
          {m.trailer_youtube && (
            <a
              href={`https://www.youtube.com/watch?v=${encodeURIComponent(m.trailer_youtube)}`}
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex items-center gap-2 rounded-md px-3 py-2 text-sm ring-1 ring-white/20 hover:ring-white/50"
            >
              <Clapperboard size={16} /> Trailer
            </a>
          )}
        </div>
      </div>
    </section>
  );
}

const RELATION_LABELS = {
  PREQUEL: 'Prequel',
  SEQUEL: 'Sequel',
  PARENT: 'Parent story',
  SIDE_STORY: 'Side story',
  SPIN_OFF: 'Spin-off',
  ALTERNATIVE: 'Alternative',
  SUMMARY: 'Summary',
  ADAPTATION: 'Adaptation',
  SOURCE: 'Source',
};

/**
 * Related titles. Anime: AniList relations (sequels, movies, specials…).
 * TV and movies have no such link on TMDB, so they show the top recommendations.
 */
export function Related({ media }) {
  const anime = media.type === 'anime';
  const items = anime ? media.relations || [] : (media.recommendations || []).slice(0, 6);
  if (!items.length || (!anime && media.type === 'movie')) return null; // movies: "More like this" covers it

  return (
    <section>
      <h2 className="mb-3 text-sm font-semibold uppercase tracking-wide text-neutral-400">{anime ? 'Related' : 'Similar shows'}</h2>
      <div className="space-y-2">
        {items.map((r) => (
          <Link
            key={`${r.type}-${r.id}`}
            to={`/title/${r.type}/${r.id}`}
            className="flex gap-3 rounded-md bg-neutral-900 p-2 ring-1 ring-white/10 hover:ring-white/30"
          >
            <div className="aspect-[2/3] w-14 shrink-0 overflow-hidden rounded bg-neutral-800">
              {r.poster && <img src={r.poster} alt="" loading="lazy" className="h-full w-full object-cover" />}
            </div>
            <div className="min-w-0 self-center">
              <div className="line-clamp-2 text-sm font-medium leading-snug">{r.title}</div>
              <div className="mt-1 flex flex-wrap gap-1.5 text-[11px] text-neutral-400">
                {r.relation && <span className="rounded bg-accent/20 px-1.5 text-red-200">{RELATION_LABELS[r.relation] || pretty(r.relation)}</span>}
                {r.format && <span className="rounded bg-white/5 px-1.5">{pretty(r.format)}</span>}
                {r.year && <span>{r.year}</span>}
                {!anime && r.rating ? <Rating value={r.rating} /> : null}
              </div>
            </div>
          </Link>
        ))}
      </div>
    </section>
  );
}

export function MoreLikeThis({ items }) {
  if (!items?.length) return null;
  return (
    <section className="pt-2">
      <h2 className="mb-3 text-sm font-semibold uppercase tracking-wide text-neutral-400">More like this</h2>
      <div className="grid grid-cols-3 gap-x-3 gap-y-5 sm:grid-cols-4 md:grid-cols-5 xl:grid-cols-6">
        {items.map((r) => (
          <PosterCard key={`${r.type}-${r.id}`} item={r} />
        ))}
      </div>
    </section>
  );
}
