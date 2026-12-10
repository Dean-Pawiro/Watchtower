import { useEffect, useState } from 'react';
import { Play, X } from 'lucide-react';

const COUNTDOWN = 10;

/**
 * "Up next" card over the player. While `counting` it counts down 10 s and then
 * calls onPlay (auto-play); otherwise it just offers the next episode.
 */
export default function NextUpCard({ label, title, counting, onPlay, onCancel }) {
  const [left, setLeft] = useState(COUNTDOWN);

  useEffect(() => {
    if (!counting) return undefined;
    if (left <= 0) {
      onPlay();
      return undefined;
    }
    const t = setTimeout(() => setLeft((n) => n - 1), 1000);
    return () => clearTimeout(t);
  }, [left, counting]); // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <div className="absolute bottom-20 right-4 z-10 w-72 rounded-lg bg-neutral-900/95 p-4 shadow-2xl ring-1 ring-white/10 backdrop-blur sm:right-6">
      <div className="flex items-start justify-between gap-2">
        <div className="text-xs uppercase tracking-wide text-neutral-400">
          {counting ? `Next episode in ${left}s` : 'Up next'}
        </div>
        <button onClick={onCancel} aria-label="Close" className="-m-1 p-1 text-neutral-500 hover:text-white">
          <X size={14} />
        </button>
      </div>
      <div className="mt-1 font-medium">{label}</div>
      {title && <div className="truncate text-sm text-neutral-400">{title}</div>}
      {counting && (
        <div className="mt-3 h-1 rounded bg-white/10">
          <div
            className="h-1 rounded bg-accent transition-[width] duration-1000 ease-linear"
            style={{ width: `${((COUNTDOWN - left) / COUNTDOWN) * 100}%` }}
          />
        </div>
      )}
      <div className="mt-3 flex gap-2">
        <button
          onClick={onPlay}
          className="inline-flex flex-1 items-center justify-center gap-1.5 rounded-md bg-white py-1.5 text-sm font-semibold text-black hover:bg-neutral-200"
        >
          <Play size={14} className="fill-current" /> Play now
        </button>
        {counting && (
          <button onClick={onCancel} className="rounded-md px-3 py-1.5 text-sm text-neutral-300 ring-1 ring-white/20 hover:ring-white/50">
            Cancel
          </button>
        )}
      </div>
    </div>
  );
}
