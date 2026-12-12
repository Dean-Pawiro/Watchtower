import { useState } from 'react';
import { Check, Eye } from 'lucide-react';
import { api } from '../lib/api.js';

/** Manual "watched" toggle for a movie (marks without playing; click again to undo). */
export default function MovieWatched({ id, progress, onChange }) {
  const watched = progress.some((p) => p.watched);
  const [busy, setBusy] = useState(false);

  const toggle = async () => {
    setBusy(true);
    try {
      if (watched) {
        onChange(await api.unmark('movie', id, 0, 0));
      } else {
        await api.markWatched({ type: 'movie', id, position: 0 });
        const r = await api.media('movie', id);
        onChange(r);
      }
    } finally {
      setBusy(false);
    }
  };

  return (
    <button
      onClick={toggle}
      disabled={busy}
      title={watched ? 'Click to undo' : 'Mark as watched without playing'}
      className={`inline-flex items-center gap-2 rounded-md px-4 py-2 text-sm ring-1 transition-[box-shadow,color] duration-150 disabled:opacity-50 ${
        watched ? 'text-emerald-300 ring-emerald-500/40 hover:ring-emerald-400' : 'text-neutral-300 ring-white/15 hover:text-white hover:ring-white/40'
      }`}
    >
      {watched ? <Check size={16} /> : <Eye size={16} />} {watched ? 'Watched' : 'Mark watched'}
    </button>
  );
}
