import { useState } from 'react';
import { Link } from 'react-router';
import { X } from 'lucide-react';
import { STATUS_LABELS, TYPE_LABELS } from '../lib/labels.js';
import Meta, { Rating, WatchedBadge } from './Meta.jsx';
import { nextShowing } from './TblShowtimes.jsx';

/**
 * Poster in a homescreen row. On hover it shows the backdrop, year, rating and your status.
 * With onRemove (the Watching row) an X removes the title; removeLabel says from what.
 */
export default function RowPoster({ item, onRemove, removeLabel }) {
  const [removing, setRemoving] = useState(false);
  const meta = [item.year, <Rating key="r" value={item.rating} size={11} />, TYPE_LABELS[item.type]];

  const remove = async () => {
    setRemoving(true);
    try {
      if (!(await onRemove(item))) setRemoving(false);
    } catch {
      setRemoving(false);
    }
  };

  return (
    <div className={`group relative w-32 shrink-0 snap-start sm:w-36 md:w-40 ${removing ? 'opacity-50' : ''}`}>
      <Link to={`/title/${item.type}/${item.id}`} title={item.title} className="block">
        <div className="relative aspect-[2/3] overflow-hidden rounded-md bg-neutral-900 ring-1 ring-white/5 transition-shadow duration-150 group-hover:ring-white/40">
          {item.poster ? (
            <img src={item.poster} alt="" loading="lazy" className="h-full w-full object-cover" />
          ) : (
            <div className="grid h-full place-items-center p-3 text-center text-sm text-neutral-500">{item.title}</div>
          )}

          {/* hover card */}
          <div className="absolute inset-0 flex flex-col justify-end opacity-0 transition-opacity duration-200 ease-out group-hover:opacity-100 group-has-[a:focus-visible]:opacity-100">
            {item.backdrop && <img src={item.backdrop} alt="" loading="lazy" className="absolute inset-0 h-full w-full object-cover" />}
            <div className="absolute inset-0 bg-gradient-to-t from-black via-black/70 to-black/10" />
            <div className="relative space-y-1 p-2.5">
              <div className="line-clamp-3 text-sm font-medium leading-tight">{item.title}</div>
              <Meta className="text-[11px] text-neutral-300" items={meta} />
              {item.status && (
                <span className="inline-block rounded bg-accent px-1.5 py-0.5 text-[11px] font-medium leading-4">
                  {STATUS_LABELS[item.status]}
                </span>
              )}
            </div>
          </div>

          {item.tbl_next && (
            <span
              className="absolute bottom-1.5 left-1.5 rounded bg-accent px-1.5 py-0.5 text-[11px] font-medium leading-4 tabular-nums group-hover:hidden"
              title="Next showing at TBL Cinemas"
            >
              {nextShowing(item.tbl_next)}
            </span>
          )}
          {item.watched_eps > 0 && (
            <span className="absolute bottom-1.5 left-1.5 rounded bg-black/75 px-1.5 py-0.5 text-[11px] font-medium leading-4 group-hover:hidden">
              {item.watched_eps} ep watched
            </span>
          )}
          {item.status === 'completed' ? (
            <WatchedBadge className="group-hover:hidden" />
          ) : (
            item.status &&
            !onRemove && (
              <span
                className="absolute right-1.5 top-1.5 h-2.5 w-2.5 rounded-full bg-accent ring-2 ring-black/60 group-hover:hidden"
                title={STATUS_LABELS[item.status]}
              />
            )
          )}
        </div>
      </Link>
      {onRemove && (
        <button
          type="button"
          onClick={remove}
          disabled={removing}
          aria-label={`Remove ${item.title} ${removeLabel}`}
          title={`Remove ${removeLabel}`}
          className="absolute right-1.5 top-1.5 grid h-7 w-7 place-items-center rounded-full bg-black/70 text-neutral-200 opacity-100 ring-1 ring-white/20 transition-[opacity,background-color,color] duration-150 hover:bg-black hover:text-white focus-visible:opacity-100 md:opacity-0 md:group-hover:opacity-100"
        >
          <X size={16} />
        </button>
      )}
    </div>
  );
}
