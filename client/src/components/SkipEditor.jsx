import { useEffect, useState } from 'react';
import { Timer, X } from 'lucide-react';
import { api } from '../lib/api.js';

export const fmtTime = (s) => `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}`;

/** "1:23" or "83" -> seconds; null when not a time. */
function parseTime(v) {
  const m = String(v).trim().match(/^(?:(\d+):)?(\d{1,2})$/);
  if (!m) return null;
  return (m[1] ? Number(m[1]) * 60 : 0) + Number(m[2]);
}

const KINDS = { intro: 'Intro', recap: 'Recap' };
const input = 'w-20 rounded-md bg-neutral-900 px-2 py-1.5 text-sm outline-none ring-1 ring-white/15 focus:ring-white/40';
const btn = 'rounded-md px-2.5 py-1.5 text-sm ring-1 ring-white/15 hover:ring-white/40 disabled:opacity-50';

/** Set intro/recap times once per show; "Now" takes the player's current position. */
export default function SkipEditor({ media, skip, auto = [], position, onSaved, onClose }) {
  const [kind, setKind] = useState('intro');
  const current = skip.find((s) => s.kind === kind);
  const automatic = current ? null : auto.find((s) => s.kind === kind);
  const [start, setStart] = useState('');
  const [end, setEnd] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const id = media.type === 'anime' ? media.anilist_id : media.tmdb_id;

  useEffect(() => {
    setStart(current ? fmtTime(current.start) : '');
    setEnd(current ? fmtTime(current.end) : '');
    setError('');
  }, [kind, current?.start, current?.end]); // eslint-disable-line react-hooks/exhaustive-deps

  const run = async (call) => {
    setBusy(true);
    setError('');
    try {
      onSaved((await call()).skip);
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  };

  const save = () => {
    const s = parseTime(start);
    const e = parseTime(end);
    if (s === null || e === null) return setError('Use minutes:seconds, like 1:30.');
    run(() => api.saveSkip(media.type, id, kind, s, e));
  };

  return (
    <div className="mx-auto max-w-7xl px-4 pb-4 sm:px-6">
      <div className="rounded-lg bg-neutral-900/80 p-4 ring-1 ring-white/10">
        <div className="flex items-center justify-between">
          <h2 className="inline-flex items-center gap-2 font-semibold">
            <Timer size={16} /> Skip times for this show
          </h2>
          <button onClick={onClose} aria-label="Close" className="text-neutral-400 hover:text-white">
            <X size={18} />
          </button>
        </div>
        <p className="mt-1 text-sm text-neutral-400">
          Set them once; every episode then shows a Skip button during that part. Press Now while the player is at the right spot.
        </p>
        <div className="mt-3 flex flex-wrap items-center gap-2">
          {Object.entries(KINDS).map(([k, label]) => (
            <button
              key={k}
              onClick={() => setKind(k)}
              className={`rounded-full px-3 py-1 text-sm ${k === kind ? 'bg-white text-black' : 'ring-1 ring-white/15 hover:ring-white/40'}`}
            >
              {label}
            </button>
          ))}
          <span className="mx-2 h-5 w-px bg-white/10" />
          <label className="text-sm text-neutral-400">Starts</label>
          <input value={start} onChange={(e) => setStart(e.target.value)} placeholder="0:00" className={input} />
          <button onClick={() => setStart(fmtTime(position))} className={btn}>Now</button>
          <label className="ml-2 text-sm text-neutral-400">Ends</label>
          <input value={end} onChange={(e) => setEnd(e.target.value)} placeholder="1:30" className={input} />
          <button onClick={() => setEnd(fmtTime(position))} className={btn}>Now</button>
          <button onClick={save} disabled={busy} className="ml-2 rounded-md bg-white px-3 py-1.5 text-sm font-semibold text-black hover:bg-neutral-200 disabled:opacity-50">
            Save
          </button>
          {current && (
            <button onClick={() => run(() => api.deleteSkip(media.type, id, kind))} disabled={busy} className={btn}>
              Remove
            </button>
          )}
        </div>
        {automatic && (
          <p className="mt-2 text-sm text-neutral-400">
            Using AniSkip's {kind} for this episode ({fmtTime(automatic.start)} to {fmtTime(automatic.end)}). Save your own to use yours instead, for every episode.
          </p>
        )}
        {error && <p className="mt-2 text-sm text-red-300">{error}</p>}
      </div>
    </div>
  );
}
