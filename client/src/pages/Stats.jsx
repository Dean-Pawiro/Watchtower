import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { Flame, Table2 } from 'lucide-react';
import { api } from '../lib/api.js';

const monthShort = new Intl.DateTimeFormat(undefined, { month: 'short' });
const monthLong = new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric' });
const asDate = (ym) => new Date(`${ym}-01T12:00:00`);
const num = new Intl.NumberFormat();

function Tile({ label, value, hint }) {
  return (
    <div className="rounded-lg bg-neutral-900/70 p-4 ring-1 ring-white/10">
      <div className="text-xs text-neutral-500">{label}</div>
      <div className="mt-1 text-3xl font-medium tabular-nums">{value}</div>
      {hint && <div className="mt-0.5 text-xs text-neutral-500">{hint}</div>}
    </div>
  );
}

/** Single-series column chart: hours per month, hover for the exact value. */
function MonthChart({ months }) {
  const [hover, setHover] = useState(null);
  const [table, setTable] = useState(false);
  const max = Math.max(1, ...months.map((m) => m.hours));
  const peak = months.reduce((a, b) => (b.hours > a.hours ? b : a), months[0]);

  return (
    <section className="rounded-lg bg-neutral-900/70 p-5 ring-1 ring-white/10">
      <div className="flex items-center justify-between">
        <h2 className="font-medium">Hours watched per month</h2>
        <button onClick={() => setTable((t) => !t)} className="inline-flex items-center gap-1.5 text-xs text-neutral-400 transition-colors duration-150 hover:text-white">
          <Table2 size={14} /> {table ? 'Show chart' : 'Show table'}
        </button>
      </div>

      {table ? (
        <table className="mt-4 w-full text-sm">
          <thead className="text-left text-xs text-neutral-500">
            <tr><th className="py-1 font-normal">Month</th><th className="py-1 text-right font-normal">Hours</th><th className="py-1 text-right font-normal">Plays</th></tr>
          </thead>
          <tbody className="tabular-nums">
            {months.map((m) => (
              <tr key={m.month} className="border-t border-white/5">
                <td className="py-1.5">{monthLong.format(asDate(m.month))}</td>
                <td className="py-1.5 text-right">{m.hours}</td>
                <td className="py-1.5 text-right">{m.plays}</td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : (
        <div className="relative mt-6">
          <div className="flex h-44 items-end gap-0.5 border-b border-white/10">
            {months.map((m) => {
              const h = (m.hours / max) * 100;
              return (
                <div
                  key={m.month}
                  className="relative flex h-full flex-1 items-end justify-center"
                  onMouseEnter={() => setHover(m)}
                  onMouseLeave={() => setHover(null)}
                >
                  {m === peak && m.hours > 0 && (
                    <span className="absolute text-xs tabular-nums text-neutral-300" style={{ bottom: `calc(${h}% + 4px)` }}>
                      {m.hours}
                    </span>
                  )}
                  <div
                    className={`w-full max-w-6 rounded-t-[4px] transition-opacity duration-150 bg-accent ${hover && hover !== m ? 'opacity-50' : ''}`}
                    style={{ height: m.hours > 0 ? `max(${h}%, 2px)` : 0 }}
                  />
                </div>
              );
            })}
          </div>
          <div className="mt-1.5 flex gap-0.5 text-xs text-neutral-500">
            {months.map((m) => (
              <div key={m.month} className="flex-1 text-center">{monthShort.format(asDate(m.month))}</div>
            ))}
          </div>
          {hover && (
            <div className="pointer-events-none absolute -top-2 left-1/2 -translate-x-1/2 rounded-md bg-neutral-800 px-3 py-1.5 text-xs shadow-lg ring-1 ring-white/10">
              <span className="text-neutral-400">{monthLong.format(asDate(hover.month))}: </span>
              <span className="tabular-nums text-neutral-100">{hover.hours} h · {hover.plays} plays</span>
            </div>
          )}
        </div>
      )}
    </section>
  );
}

/** Horizontal bars, grey with the top genre in red, count at the bar end. */
function Genres({ genres }) {
  const max = Math.max(1, ...genres.map((g) => g.titles));
  return (
    <section className="rounded-lg bg-neutral-900/70 p-5 ring-1 ring-white/10">
      <h2 className="font-medium">Top genres</h2>
      <p className="text-xs text-neutral-500">Titles you are watching or finished</p>
      <ul className="mt-4 space-y-2">
        {genres.map((g, i) => (
          <li key={g.genre} className="grid grid-cols-[7rem_1fr] items-center gap-3 text-sm" title={`${g.genre}: ${g.titles} titles`}>
            <span className="truncate text-neutral-300">{g.genre}</span>
            <div className="flex items-center gap-2">
              <div className={`h-2 rounded-r-[4px] ${i === 0 ? 'bg-accent' : 'bg-neutral-600'}`} style={{ width: `${(g.titles / max) * 85}%` }} />
              <span className="text-xs tabular-nums text-neutral-400">{g.titles}</span>
            </div>
          </li>
        ))}
      </ul>
    </section>
  );
}

export default function Stats() {
  const [state, setState] = useState({ loading: true, error: '', data: null });

  useEffect(() => {
    const ctrl = new AbortController();
    api.stats({ signal: ctrl.signal }).then(
      (data) => setState({ loading: false, error: '', data }),
      (e) => e.name !== 'AbortError' && setState({ loading: false, error: e.message, data: null }),
    );
    return () => ctrl.abort();
  }, []);

  if (state.loading) return <p className="p-8 text-neutral-500">Loading…</p>;
  if (state.error) return <p className="p-8 text-red-400">{state.error}</p>;
  const { totals, months, genres, streak, year } = state.data;
  const hasHistory = months.some((m) => m.plays > 0);

  return (
    <div className="page space-y-5 py-8">
      <div>
        <h1 className="font-display text-4xl leading-none">Stats</h1>
        <p className="text-sm text-neutral-400">
          Hours are estimates where the length isn't known (imports and manual marks).{' '}
          <Link to="/history" className="text-neutral-200 underline hover:text-white">See your full history</Link>
        </p>
      </div>

      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Tile label="Hours watched" value={num.format(totals.hours)} />
        <Tile label="Episodes" value={num.format(totals.episodes)} />
        <Tile label="Movies" value={num.format(totals.movies)} />
        <Tile label="Titles finished" value={num.format(totals.completed)} />
      </div>

      <div className="grid gap-5 lg:grid-cols-[2fr_1fr]">
        <div className="space-y-5">
          <MonthChart months={months} />
          {!hasHistory && (
            <p className="text-sm text-neutral-500">
              Months and streaks count what you watch in Watchtower; imported AniList progress has no dates, so it only shows in the totals.
            </p>
          )}
        </div>
        <div className="space-y-5">
          <section className="rounded-lg bg-neutral-900/70 p-5 ring-1 ring-white/10">
            <h2 className="inline-flex items-center gap-2 font-medium"><Flame size={16} className="text-accent" /> Streak</h2>
            <div className="mt-3 flex gap-8">
              <div><div className="text-3xl font-medium tabular-nums">{streak.current}</div><div className="text-xs text-neutral-500">days now</div></div>
              <div><div className="text-3xl font-medium tabular-nums">{streak.longest}</div><div className="text-xs text-neutral-500">longest</div></div>
            </div>
          </section>
          {genres.length > 0 && <Genres genres={genres} />}
        </div>
      </div>

      <section className="rounded-lg bg-gradient-to-br from-accent/25 to-neutral-900 p-6 ring-1 ring-white/10">
        <h2 className="text-lg font-medium">Your {year.year}</h2>
        <div className="mt-4 flex flex-wrap items-center gap-8">
          {year.top_title && (
            <Link to={`/title/${year.top_title.type}/${year.top_title.id}`} className="flex items-center gap-3">
              {year.top_title.poster && <img src={year.top_title.poster} alt="" className="h-24 w-16 rounded object-cover" />}
              <div>
                <div className="text-xs text-neutral-400">Most watched</div>
                <div className="font-medium">{year.top_title.title}</div>
                <div className="text-xs text-neutral-400">{year.top_title.plays} plays</div>
              </div>
            </Link>
          )}
          <div><div className="text-3xl font-medium tabular-nums">{num.format(year.hours)}</div><div className="text-xs text-neutral-400">hours</div></div>
          <div><div className="text-3xl font-medium tabular-nums">{num.format(year.plays)}</div><div className="text-xs text-neutral-400">episodes and movies</div></div>
          <div><div className="text-3xl font-medium tabular-nums">{year.finished}</div><div className="text-xs text-neutral-400">titles finished</div></div>
          {year.busiest_month && (
            <div><div className="text-xl font-medium">{monthLong.format(asDate(year.busiest_month))}</div><div className="text-xs text-neutral-400">busiest month</div></div>
          )}
        </div>
      </section>
    </div>
  );
}
