import { useState } from 'react';
import { Plus } from 'lucide-react';
import { api } from '../lib/api.js';
import { STATUS_LABELS } from '../lib/labels.js';

export default function LibraryControl({ type, id, library, onChange }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const run = async (fn) => {
    setBusy(true);
    setError('');
    try {
      await fn();
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  };

  const save = (fields) =>
    run(async () => {
      const r = await api.setLibrary(type, id, { status: library?.status || 'plan_to_watch', ...fields });
      onChange(r.library);
    });

  const remove = () =>
    run(async () => {
      await api.removeFromLibrary(type, id);
      onChange(null);
    });

  if (!library) {
    return (
      <div>
        <button
          disabled={busy}
          onClick={() => save({ status: 'plan_to_watch' })}
          className="inline-flex items-center gap-1.5 rounded-md bg-white/10 px-4 py-2 text-sm font-medium transition-colors duration-150 hover:bg-white/15 disabled:opacity-50"
        >
          <Plus size={16} /> Add to library
        </button>
        {error && <p className="mt-2 text-sm text-red-400">{error}</p>}
      </div>
    );
  }

  const selectCls =
    'rounded-md bg-neutral-900 px-3 py-2 text-sm ring-1 ring-white/10 outline-none focus:ring-white/40 disabled:opacity-50';

  return (
    <div>
      <div className="flex flex-wrap items-center gap-2">
        <label className="sr-only" htmlFor="status">Status</label>
        <select id="status" disabled={busy} value={library.status} onChange={(e) => save({ status: e.target.value })} className={selectCls}>
          {Object.entries(STATUS_LABELS).map(([value, label]) => (
            <option key={value} value={value}>{label}</option>
          ))}
        </select>
        <label className="sr-only" htmlFor="rating">Rating</label>
        <select
          id="rating"
          disabled={busy}
          value={library.rating ?? ''}
          onChange={(e) => save({ rating: e.target.value ? Number(e.target.value) : null })}
          className={selectCls}
        >
          <option value="">No rating</option>
          {[10, 9, 8, 7, 6, 5, 4, 3, 2, 1].map((n) => (
            <option key={n} value={n}>Rating {n}/10</option>
          ))}
        </select>
        <button disabled={busy} onClick={remove} className="px-2 py-2 text-sm text-neutral-400 transition-colors duration-150 hover:text-white disabled:opacity-50">
          Remove
        </button>
      </div>
      {error && <p className="mt-2 text-sm text-red-400">{error}</p>}
    </div>
  );
}
