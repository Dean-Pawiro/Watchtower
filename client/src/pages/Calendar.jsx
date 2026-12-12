import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router';
import { ChevronLeft, ChevronRight, Film } from 'lucide-react';
import { api } from '../lib/api.js';

const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const monthFmt = new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric' });
const dayFmt = new Intl.DateTimeFormat(undefined, { weekday: 'long', day: 'numeric', month: 'long' });
const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

/** Monday-first 6-week grid around the given month. */
function gridFor(year, month) {
  const first = new Date(year, month, 1);
  const start = new Date(year, month, 1 - ((first.getDay() + 6) % 7));
  return Array.from({ length: 42 }, (_, i) => new Date(start.getFullYear(), start.getMonth(), start.getDate() + i));
}

function itemHref(i) {
  if (i.kind === 'release') return `/title/movie/${i.id}`;
  return i.type === 'anime' ? `/watch/anime/${i.id}/0/${i.episode}` : `/watch/tv/${i.id}/${i.season}/${i.episode}`;
}

function itemLabel(i) {
  if (i.kind === 'release') return 'Release';
  return i.type === 'tv' ? `S${i.season} E${i.episode}` : `Ep ${i.episode}`;
}

function Chip({ i }) {
  return (
    <Link to={itemHref(i)} title={`${i.title} · ${itemLabel(i)}${i.name ? ` · ${i.name}` : ''}`} className="flex items-center gap-2 rounded-md bg-white/[0.05] p-1 pr-2 text-xs leading-4 text-neutral-200 transition-colors duration-150 hover:bg-white/[0.1]">
      {i.poster ? (
        <img src={i.poster} alt="" loading="lazy" className="h-8 w-[1.375rem] shrink-0 rounded-sm object-cover" />
      ) : (
        <span className="grid h-8 w-[1.375rem] shrink-0 place-items-center rounded-sm bg-neutral-800 text-neutral-500">
          <Film size={12} />
        </span>
      )}
      <span className="min-w-0">
        <span className="block truncate">{i.title}</span>
        <span className="block truncate tabular-nums text-neutral-500">{[i.time, itemLabel(i)].filter(Boolean).join(' · ')}</span>
      </span>
    </Link>
  );
}

/** Air dates of episodes and movie releases for titles on your list. */
export default function Calendar() {
  const now = new Date();
  const [month, setMonth] = useState({ y: now.getFullYear(), m: now.getMonth() });
  const days = useMemo(() => gridFor(month.y, month.m), [month]);
  const [state, setState] = useState({ loading: true, error: '', items: [] });
  const today = iso(now);

  useEffect(() => {
    const ctrl = new AbortController();
    setState((s) => ({ ...s, loading: true, error: '' }));
    api.calendar(iso(days[0]), iso(days[41]), { signal: ctrl.signal }).then(
      (r) => setState({ loading: false, error: r.errors ? 'Some titles could not be loaded.' : '', items: r.items }),
      (e) => e.name !== 'AbortError' && setState({ loading: false, error: e.message, items: [] }),
    );
    return () => ctrl.abort();
  }, [days]);

  const byDay = useMemo(() => {
    const map = new Map();
    for (const i of state.items) map.set(i.date, [...(map.get(i.date) || []), i]);
    return map;
  }, [state.items]);

  const shift = (n) => setMonth(({ y, m }) => ({ y: new Date(y, m + n, 1).getFullYear(), m: new Date(y, m + n, 1).getMonth() }));
  const inMonth = (d) => d.getMonth() === month.m;
  const agenda = days.filter((d) => inMonth(d) && byDay.has(iso(d)));

  return (
    <div className="page pb-16 pt-12">
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="font-display text-4xl leading-none">Calendar</h1>
          <p className="mt-3 max-w-2xl text-sm leading-relaxed text-neutral-400">New episodes and movie releases for titles on your list (not dropped).</p>
        </div>
        <div className="flex items-center gap-2">
          <button onClick={() => shift(-1)} aria-label="Previous month" className="grid h-9 w-9 place-items-center rounded-md ring-1 ring-white/15 transition-[box-shadow] duration-150 hover:ring-white/40">
            <ChevronLeft size={18} />
          </button>
          <span className="w-48 text-center font-display text-2xl">{monthFmt.format(new Date(month.y, month.m, 1))}</span>
          <button onClick={() => shift(1)} aria-label="Next month" className="grid h-9 w-9 place-items-center rounded-md ring-1 ring-white/15 transition-[box-shadow] duration-150 hover:ring-white/40">
            <ChevronRight size={18} />
          </button>
          <button onClick={() => setMonth({ y: now.getFullYear(), m: now.getMonth() })} className="ml-1 h-9 rounded-md px-3 text-sm ring-1 ring-white/15 transition-[box-shadow] duration-150 hover:ring-white/40">
            Today
          </button>
        </div>
      </div>

      {state.error && <p className="mt-4 rounded-md bg-red-500/10 p-3 text-sm text-red-200">{state.error}</p>}

      {/* Month grid on wider screens */}
      <div className={`mt-8 hidden overflow-hidden rounded-xl ring-1 ring-white/[0.08] md:block ${state.loading ? 'opacity-60' : ''}`}>
        <div className="grid grid-cols-7 bg-neutral-900 text-xs text-neutral-400">
          {WEEKDAYS.map((d) => (
            <div key={d} className="px-3 py-2">{d}</div>
          ))}
        </div>
        <div className="grid grid-cols-7">
          {days.map((d) => {
            const key = iso(d);
            const list = byDay.get(key) || [];
            return (
              <div key={key} className={`min-h-32 border-t border-l border-white/[0.06] p-2 first:border-l-0 [&:nth-child(7n+1)]:border-l-0 ${inMonth(d) ? '' : 'bg-black/30 text-neutral-600'}`}>
                <div className={`mb-1.5 text-xs tabular-nums ${key === today ? 'inline-grid h-5 w-5 place-items-center rounded-full bg-accent font-medium text-white' : ''}`}>{d.getDate()}</div>
                <div className="space-y-1">
                  {list.slice(0, 4).map((i, n) => <Chip key={n} i={i} />)}
                  {list.length > 4 && <div className="px-1 text-[11px] text-neutral-500">+{list.length - 4} more</div>}
                </div>
              </div>
            );
          })}
        </div>
      </div>

      {/* Agenda on phones */}
      <div className="mt-6 space-y-5 md:hidden">
        {agenda.map((d) => (
          <section key={iso(d)}>
            <h2 className={`mb-2 text-sm font-medium ${iso(d) === today ? 'text-accent' : 'text-neutral-300'}`}>{dayFmt.format(d)}</h2>
            <ul className="space-y-1.5">
              {byDay.get(iso(d)).map((i, n) => (
                <li key={n}>
                  <Link to={itemHref(i)} className="flex items-center gap-3 rounded-lg bg-neutral-900 p-2 ring-1 ring-white/[0.06]">
                    {i.poster && <img src={i.poster} alt="" className="h-12 w-8 rounded object-cover" />}
                    <div className="min-w-0">
                      <div className="truncate text-sm">{i.title}</div>
                      <div className="text-xs text-neutral-500">{[i.time, itemLabel(i), i.name].filter(Boolean).join(' · ')}</div>
                    </div>
                  </Link>
                </li>
              ))}
            </ul>
          </section>
        ))}
      </div>

      {!state.loading && state.items.filter((i) => i.date.slice(5, 7) === String(month.m + 1).padStart(2, '0')).length === 0 && (
        <p className="mt-4 text-sm text-neutral-500">
          Nothing on your list airs or releases this month. Add currently airing shows or upcoming movies to see them here.
        </p>
      )}
    </div>
  );
}
