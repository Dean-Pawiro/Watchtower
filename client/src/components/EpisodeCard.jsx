import { Link } from 'react-router';
import { airLabel, episodeLabel } from '../lib/format.js';

/** Landscape card for your next episode of a show, or one that is new for you or airing soon. */
export default function EpisodeCard({ item }) {
  const href = item.is_new || item.up_next
    ? `/watch/${item.type}/${item.id}/${item.season}/${item.episode}`
    : `/title/${item.type}/${item.id}`;
  const image = item.backdrop || item.poster;

  return (
    <Link to={href} title={item.title} className="group block w-64 shrink-0 snap-start sm:w-72">
      <div className="relative aspect-video overflow-hidden rounded-md bg-neutral-900 ring-1 ring-white/5 transition-shadow duration-150 group-hover:ring-white/40">
        {image && <img src={image} alt="" loading="lazy" className="h-full w-full object-cover transition duration-300 group-hover:scale-105" />}
        <div className="absolute inset-0 bg-gradient-to-t from-black/80 via-transparent to-transparent" />
        {(item.is_new || !item.up_next) && (
          <span
            className={`absolute left-2 top-2 rounded px-1.5 py-0.5 text-[11px] font-medium leading-4 ${
              item.is_new ? 'bg-accent text-white' : 'bg-black/70 text-neutral-200'
            }`}
          >
            {item.is_new ? 'New' : airLabel(item.air_at, item.type === 'anime')}
          </span>
        )}
        <span className="absolute bottom-2 left-2 text-sm font-medium">{episodeLabel(item.type, item.season, item.episode)}</span>
      </div>
      <div className="mt-2 truncate text-sm text-neutral-200">{item.title}</div>
      <div className="text-xs text-neutral-500">
        {item.up_next ? `Last watched ${airLabel(item.watched_at, false).replace(/^[TY]/, (c) => c.toLowerCase())}` : item.is_new ? `Aired ${airLabel(item.air_at, false).toLowerCase()}` : item.status ? 'On your list' : '\u00a0'}
      </div>
    </Link>
  );
}
