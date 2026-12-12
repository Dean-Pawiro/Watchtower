import { Link } from 'react-router';
import { TYPE_LABELS } from '../lib/labels.js';
import Meta, { Rating, WatchedBadge } from './Meta.jsx';

export default function PosterCard({ item }) {
  return (
    <Link to={`/title/${item.type}/${item.id}`} className="group block" title={item.title}>
      <div className="relative aspect-[2/3] overflow-hidden rounded-md bg-neutral-900 ring-1 ring-white/5 transition-shadow duration-150 group-hover:ring-white/30">
        {item.poster ? (
          <img
            src={item.poster}
            alt=""
            loading="lazy"
            className="h-full w-full object-cover transition duration-300 group-hover:scale-105"
          />
        ) : (
          <div className="grid h-full place-items-center p-3 text-center text-sm text-neutral-500">{item.title}</div>
        )}
        <span className="absolute left-1.5 top-1.5 rounded bg-black/70 px-1.5 py-0.5 text-[11px] font-medium leading-4 text-neutral-200">
          {TYPE_LABELS[item.type]}
        </span>
        {item.status === 'completed' && <WatchedBadge />}
      </div>
      <div className="mt-2 line-clamp-2 text-sm leading-snug text-neutral-200">{item.title}</div>
      <Meta className="text-xs text-neutral-500" items={[item.year, <Rating key="r" value={item.rating} />]} />
    </Link>
  );
}
