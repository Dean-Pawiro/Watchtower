import { useState } from 'react';
import { Link } from 'react-router';
import { Play, X } from 'lucide-react';

const epLabel = (i) => (i.type === 'tv' ? `S${i.season} · E${i.episode}` : i.type === 'anime' ? `Episode ${i.episode}` : null);

const remaining = (i) => {
  if (!i.duration_sec) return null;
  const min = Math.max(1, Math.round((i.duration_sec - i.position_sec) / 60));
  return `${min} min left`;
};

/**
 * A backdrop card in the Continue watching row; opens the watch page at the
 * saved spot. The X removes it from the row (onRemove).
 */
export default function ContinueCard({ item, onRemove }) {
  const [removing, setRemoving] = useState(false);
  const href =
    item.type === 'movie'
      ? `/watch/movie/${item.id}`
      : `/watch/${item.type}/${item.id}/${item.season}/${item.episode}`;
  const pct = item.duration_sec ? Math.min(100, (item.position_sec / item.duration_sec) * 100) : 0;
  const image = item.backdrop || item.poster;

  const remove = async () => {
    setRemoving(true);
    try {
      await onRemove(item);
    } catch {
      setRemoving(false);
    }
  };

  return (
    <div className={`group relative w-72 shrink-0 snap-start transition-opacity ${removing ? 'opacity-40' : ''}`}>
      <Link to={href} className="block" title={item.title}>
        <div className="relative aspect-video overflow-hidden rounded-md bg-neutral-900 ring-1 ring-white/5 transition-shadow duration-150 group-hover:ring-white/30">
          {image && (
            <img src={image} alt="" loading="lazy" className="h-full w-full object-cover transition duration-300 group-hover:scale-105" />
          )}
          <div className="absolute inset-0 grid place-items-center bg-black/0 transition-colors duration-150 group-hover:bg-black/40">
            <span className="inline-flex items-center gap-1.5 rounded-md bg-white/90 px-3 py-1 text-sm font-medium text-black opacity-0 transition-opacity duration-150 group-hover:opacity-100">
              <Play size={14} className="fill-current" /> Resume
            </span>
          </div>
          <div className="absolute inset-x-0 bottom-0 h-1 bg-white/20">
            <div className="h-1 bg-accent" style={{ width: `${pct}%` }} />
          </div>
        </div>
        <div className="mt-2 truncate pr-6 text-sm text-neutral-200">{item.title}</div>
        <div className="text-xs text-neutral-500">{[epLabel(item), remaining(item)].filter(Boolean).join(' · ')}</div>
      </Link>

      {onRemove && (
        <button
          type="button"
          onClick={remove}
          disabled={removing}
          aria-label={`Remove ${item.title} from Continue watching`}
          title="Remove from Continue watching"
          className="absolute right-1.5 top-1.5 grid h-7 w-7 place-items-center rounded-full bg-black/70 text-neutral-200 opacity-100 ring-1 ring-white/20 transition-[opacity,background-color,color] duration-150 hover:bg-black hover:text-white focus-visible:opacity-100 md:opacity-0 md:group-hover:opacity-100"
        >
          <X size={16} />
        </button>
      )}
    </div>
  );
}
