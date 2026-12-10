import { ExternalLink, Ticket } from 'lucide-react';

const dayFmt = new Intl.DateTimeFormat(undefined, { weekday: 'long', day: 'numeric', month: 'long' });
const shortDay = new Intl.DateTimeFormat(undefined, { weekday: 'short' });
const asDate = (ymd) => new Date(`${ymd}T12:00:00`);

function dayLabel(ymd) {
  const days = Math.round((asDate(ymd) - new Date().setHours(12, 0, 0, 0)) / 86400000);
  if (days === 0) return 'Today';
  if (days === 1) return 'Tomorrow';
  return dayFmt.format(asDate(ymd));
}

/** "Today 17:00", "Fri 20:15": the next TBL showing, for poster cards. */
export function nextShowing({ date, time }) {
  const days = Math.round((asDate(date) - new Date().setHours(12, 0, 0, 0)) / 86400000);
  const day = days === 0 ? 'Today' : days === 1 ? 'Tomorrow' : shortDay.format(asDate(date));
  return `${day} ${time}`;
}

/** Showtimes at TBL Cinemas on the title page, grouped by day. */
export default function TblShowtimes({ tbl }) {
  if (!tbl?.showings?.length) return null;
  const days = [];
  for (const s of tbl.showings) {
    if (days.at(-1)?.date !== s.date) days.push({ date: s.date, times: [] });
    days.at(-1).times.push(s.time);
  }
  return (
    <section>
      <h3 className="mb-3 inline-flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-neutral-400">
        <Ticket size={16} className="text-accent" /> Playing at TBL Cinemas
      </h3>
      <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
        {days.map((d) => (
          <div key={d.date} className="rounded-md bg-white/5 px-3 py-2 ring-1 ring-white/10">
            <div className="text-sm text-neutral-200">{dayLabel(d.date)}</div>
            <div className="mt-1 flex flex-wrap gap-1.5">
              {d.times.map((t) => (
                <span key={t} className="rounded bg-accent/15 px-2 py-0.5 text-sm tabular-nums text-white ring-1 ring-accent/30">
                  {t}
                </span>
              ))}
            </div>
          </div>
        ))}
      </div>
      <a
        href={tbl.url}
        target="_blank"
        rel="noopener noreferrer"
        className="mt-3 inline-flex items-center gap-1.5 text-xs text-neutral-400 hover:text-white"
      >
        Tickets and info on tblcinemas.com <ExternalLink size={12} />
      </a>
    </section>
  );
}
