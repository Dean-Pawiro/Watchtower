import { useState } from 'react';
import { Bell, BellRing } from 'lucide-react';
import { api } from '../lib/api.js';

const dateFmt = new Intl.DateTimeFormat(undefined, {
  day: 'numeric',
  month: 'long',
  year: 'numeric',
});

/** "Out to stream 12 January 2027", "Season 3 starts …", or that there's no date yet. */
export function releaseLabel(up) {
  const when = up.date ? dateFmt.format(new Date(`${up.date}T12:00:00`)) : null;
  switch (up.kind) {
    case 'digital':
      return when ? `Out to stream ${when}` : 'Streaming date not announced yet';
    case 'season':
      return when ? `Season ${up.season} starts ${when}` : `Season ${up.season} date not announced yet`;
    case 'premiere':
      return when ? `Premieres ${when}` : 'Premiere date not announced yet';
    default:
      return when ? `Out ${when}` : 'Release date not announced yet';
  }
}

/**
 * "Notify me" on a title that isn't out yet: the bell shows it once it is.
 * Only shown when the details have `upcoming`.
 */
export default function RemindButton({ type, id, upcoming, on, onChange }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  if (!upcoming) return null;

  const toggle = async () => {
    setBusy(true);
    setError('');
    try {
      const r = on ? await api.removeReminder(type, id) : await api.addReminder(type, id);
      onChange(r.reminder);
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  };

  const Icon = on ? BellRing : Bell;
  return (
    <div className="relative">
      <button
        onClick={toggle}
        disabled={busy}
        aria-pressed={on}
        title={
          on ? 'You get a notification in the bell when it comes out. Click to cancel.' : 'Get a notification in the bell when it comes out'
        }
        className={`inline-flex items-center gap-2 rounded-md px-4 py-2 text-sm ring-1 transition-[box-shadow,color,background-color] duration-150 disabled:opacity-60 ${
          on ? 'bg-white/10 text-white ring-white/30 hover:ring-white/50' : 'text-neutral-300 ring-white/15 hover:text-white hover:ring-white/40'
        }`}
      >
        <Icon size={16} /> {on ? 'Reminder on' : 'Notify me'}
      </button>
      <span className="absolute left-0 top-full mt-1 whitespace-nowrap text-xs text-neutral-500">{error || releaseLabel(upcoming)}</span>
    </div>
  );
}
