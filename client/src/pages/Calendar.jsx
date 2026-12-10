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
    <Link to={itemHref(i)} title={`${i.title} · ${itemLabel(i)}${i.name ? ` · ${i.name}` : ''}`} className="block truncate rounded bg-white/5 px-1.5 py-0.5 text-[11px] leading-tight text-neutral-200 hover:bg-white/15">
      {i.kind === 'release' && <Film size={10} className="mr-1 inline" />}
      {i.time && <span className="text-neutral-500">{i.time} </span>}
      {i.title} <span className="text-neutral-500">{itemLabel(i)}</span>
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
    <div className="mx-auto max-w-7xl px-4 py-8 sm:px-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-semibold">Calendar</h1>
          <p className="text-sm text-neutral-400">New episodes and movie releases for titles on your list (not dropped).</p>
        </div>
        <div className="flex items-center gap-2">
          <button onClick={() => shift(-1)} aria-label="Previous month" className="grid h-8 w-8 place-items-center rounded-full ring-1 ring-white/15 hover:ring-white/40">
            <ChevronLeft size={18} />
          </button>
          <span className="w-40 text-center font-medium">{monthFmt.format(new Date(month.y, month.m, 1))}</span>
          <button onClick={() => shift(1)} aria-label="Next month" className="grid h-8 w-8 place-items-center rounded-full ring-1 ring-white/15 hover:ring-white/40">
            <ChevronRight size={18} />
          </button>
          <button onClick={() => setMonth({ y: now.getFullYear(), m: now.getMonth() })} className="ml-1 rounded-md px-3 py-1.5 text-sm ring-1 ring-white/15 hover:ring-white/40">
            Today
          </button>
        </div>
      </div>

      {state.error && <p className="mt-4 rounded-md bg-red-500/10 p-3 text-sm text-red-200">{state.error}</p>}

      {/* Month grid on wider screens */}
      <div className={`mt-6 hidden overflow-hidden rounded-lg ring-1 ring-white/10 md:block ${state.loading ? 'opacity-60' : ''}`}>
        <div className="grid grid-cols-7 bg-neutral-900 text-xs text-neutral-500">
          {WEEKDAYS.map((d) => (
            <div key={d} className="px-2 py-1.5">{d}</div>
          ))}
        </div>
        <div className="grid grid-cols-7">
          {days.map((d) => {
            const key = iso(d);
            const list = byDay.get(key) || [];
            return (
              <div key={key} className={`min-h-28 border-t border-l border-white/5 p-1.5 first:border-l-0 [&:nth-child(7n+1)]:border-l-0 ${inMonth(d) ? '' : 'bg-black/30 text-neutral-600'}`}>
                <div className={`mb-1 text-xs ${key === today ? 'inline-grid h-5 w-5 place-items-center rounded-full bg-accent font-semibold text-white' : ''}`}>{d.getDate()}</div>
                <div className="space-y-0.5">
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
            <h2 className={`mb-2 text-sm font-semibold ${iso(d) === today ? 'text-accent' : 'text-neutral-300'}`}>{dayFmt.format(d)}</h2>
            <ul className="space-y-1.5">
              {byDay.get(iso(d)).map((i, n) => (
                <li key={n}>
                  <Link to={itemHref(i)} className="flex items-center gap-3 rounded-md bg-neutral-900/70 p-2 ring-1 ring-white/5">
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
