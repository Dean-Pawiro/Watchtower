import { Fragment } from 'react';
import { Check, Star } from 'lucide-react';

/** "8.1" with a star icon. */
export function Rating({ value, size = 12 }) {
  if (!value) return null;
  return (
    <span className="inline-flex items-center gap-1">
      <Star size={size} className="fill-current text-amber-400" aria-label="Rating" />
      {Number(value).toFixed(1)}
    </span>
  );
}

/** Items joined with a middle dot; empty items are skipped. Items may be text or elements. */
/** Green check in a poster's corner for titles you finished. */
export function WatchedBadge({ className = '' }) {
  return (
    <span
      className={`absolute right-1.5 top-1.5 grid h-6 w-6 place-items-center rounded-full bg-emerald-500 text-white shadow ring-2 ring-black/50 ${className}`}
      title="Watched"
      aria-label="Watched"
    >
      <Check size={14} strokeWidth={3} />
    </span>
  );
}

/** Age rating badge, e.g. "16" or "PG-13", with the country it applies to on hover. */
export function AgeRating({ cert }) {
  return (
    <span
      className="inline-flex items-center rounded border border-white/40 px-1.5 text-[11px] font-semibold leading-4 text-neutral-200"
      title={cert.region ? `Age rating (${cert.region})` : 'Adult title'}
    >
      {cert.rating}
    </span>
  );
}

export default function Meta({ items, className = '' }) {
  const list = items.filter((x) => x !== null && x !== undefined && x !== false && x !== '');
  return (
    <span className={`inline-flex flex-wrap items-center gap-x-1.5 ${className}`}>
      {list.map((x, i) => (
        <Fragment key={i}>
          {i > 0 && <span aria-hidden="true">·</span>}
          {x}
        </Fragment>
      ))}
    </span>
  );
}
