import { forwardRef, useEffect, useImperativeHandle, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { useLocation, useNavigate } from 'react-router';
import { ArrowRight, Film, Search, X } from 'lucide-react';
import { api } from '../lib/api.js';
import { TYPE_LABELS } from '../lib/labels.js';

const SHOWN = 5;

/**
 * The search box in the header: suggestions while typing (top 5 from /api/search),
 * arrow keys to pick one, Enter or "View all results" opens the search page.
 * On phones it is a search icon that opens the bar over the header row.
 */
const HeaderSearch = forwardRef(function HeaderSearch(props, ref) {
  const navigate = useNavigate();
  const location = useLocation();
  const inputRef = useRef(null);
  const boxRef = useRef(null);
  const [q, setQ] = useState('');
  const [open, setOpen] = useState(false);
  const [expanded, setExpanded] = useState(false); // phones: the bar is open
  const [state, setState] = useState({ q: '', results: [], loading: false });
  const [active, setActive] = useState(-1); // -1: nothing picked; results.length: "View all"

  // Show the bar, then focus it in the same tap, so phones open the keyboard.
  const expand = () => {
    flushSync(() => setExpanded(true));
    inputRef.current?.focus();
  };
  const collapse = () => {
    setExpanded(false);
    setOpen(false);
    setActive(-1);
    inputRef.current?.blur();
  };

  useImperativeHandle(ref, () => ({ focus: expand }));

  // Close when the page changes (a suggestion or the search page was opened).
  useEffect(() => {
    setOpen(false);
    setExpanded(false);
    setActive(-1);
    inputRef.current?.blur();
  }, [location.pathname, location.search]);

  // Close on a click outside.
  useEffect(() => {
    if (!open && !expanded) return undefined;
    const onDown = (e) => {
      if (boxRef.current?.contains(e.target)) return;
      setOpen(false);
      setExpanded(false);
    };
    document.addEventListener('pointerdown', onDown);
    return () => document.removeEventListener('pointerdown', onDown);
  }, [open, expanded]);

  // Debounced suggestions.
  const term = q.trim();
  useEffect(() => {
    setActive(-1);
    if (term.length < 2) {
      setState({ q: term, results: [], loading: false });
      return undefined;
    }
    setState((s) => ({ ...s, loading: true }));
    const ctrl = new AbortController();
    const t = setTimeout(() => {
      api.search(term, {}, { signal: ctrl.signal }).then(
        (data) => setState({ q: term, results: data.results.slice(0, SHOWN), loading: false }),
        (err) => err.name !== 'AbortError' && setState({ q: term, results: [], loading: false }),
      );
    }, 300);
    return () => { clearTimeout(t); ctrl.abort(); };
  }, [term]);

  const results = state.q === term ? state.results : [];
  const showBox = open && term.length >= 2;
  const allIndex = results.length; // "View all results" sits after the suggestions

  const openAll = () => term && navigate(`/search?q=${encodeURIComponent(term)}`);
  const openItem = (r) => navigate(`/title/${r.type}/${r.id}`);

  const onKeyDown = (e) => {
    if (e.key === 'Escape') {
      collapse();
      return;
    }
    if (!showBox) return;
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      setActive((a) => (a >= allIndex ? 0 : a + 1));
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      setActive((a) => (a <= 0 ? allIndex : a - 1));
    }
  };

  const submit = (e) => {
    e.preventDefault();
    if (active >= 0 && active < results.length) openItem(results[active]);
    else openAll();
  };

  return (
    <>
    {!expanded && (
      <button
        type="button"
        onClick={expand}
        aria-label="Search"
        className="ml-auto rounded-md p-1.5 text-neutral-300 hover:bg-white/5 hover:text-white sm:hidden"
      >
        <Search size={18} />
      </button>
    )}
    <form
      ref={boxRef}
      onSubmit={submit}
      role="search"
      className={`${
        expanded ? 'absolute inset-0 z-40 flex items-center gap-2 bg-neutral-950 px-4' : 'hidden'
      } sm:relative sm:inset-auto sm:z-auto sm:ml-auto sm:block sm:w-full sm:max-w-xs sm:bg-transparent sm:px-0`}
    >
      <div className="relative min-w-0 flex-1">
        <input
          ref={inputRef}
          value={q}
          onChange={(e) => { setQ(e.target.value); setOpen(true); }}
          onFocus={() => { setOpen(true); setActive(-1); }}
          onKeyDown={onKeyDown}
          placeholder="Search titles"
          aria-label="Search titles"
          aria-expanded={showBox}
          aria-controls="header-search-list"
          aria-autocomplete="list"
          role="combobox"
          enterKeyHint="search"
          className="peer w-full rounded-md bg-neutral-900 py-2 pl-3 pr-3 text-base outline-none sm:py-1.5 sm:pr-9 sm:text-sm ring-1 ring-white/10 placeholder:text-neutral-500 focus:ring-white/30"
        />
        {!q && (
          <kbd
            aria-hidden="true"
            className="pointer-events-none absolute right-2 top-1/2 -translate-y-1/2 rounded bg-white/[0.06] px-1.5 font-mono text-xs leading-5 text-neutral-500 ring-1 ring-white/10 peer-focus:hidden max-sm:hidden"
          >
            /
          </kbd>
        )}
      </div>
      <button
        type="button"
        onClick={collapse}
        aria-label="Close search"
        className="shrink-0 rounded-md p-1.5 text-neutral-300 hover:bg-white/5 hover:text-white sm:hidden"
      >
        <X size={20} />
      </button>
      {showBox && (
        <div
          id="header-search-list"
          role="listbox"
          className="absolute inset-x-3 top-full z-40 overflow-hidden sm:inset-x-auto sm:right-0 sm:mt-2 sm:w-[22rem] rounded-lg bg-neutral-900 shadow-xl shadow-black/50 ring-1 ring-white/10"
        >
          {results.length === 0 && (
            <p className="px-3 py-3 text-sm text-neutral-500">
              {state.loading || state.q !== term ? 'Searching…' : `No matches for “${term}”`}
            </p>
          )}
          {results.map((r, i) => (
            <button
              key={`${r.type}-${r.id}`}
              type="button"
              role="option"
              aria-selected={active === i}
              onMouseEnter={() => setActive(i)}
              onClick={() => openItem(r)}
              className={`flex w-full items-center gap-3 px-3 py-2 text-left ${active === i ? 'bg-white/10' : ''}`}
            >
              <div className="h-14 w-10 shrink-0 overflow-hidden rounded bg-neutral-800">
                {r.poster ? (
                  <img src={r.poster} alt="" loading="lazy" className="h-full w-full object-cover" />
                ) : (
                  <div className="grid h-full place-items-center text-neutral-600"><Film size={16} /></div>
                )}
              </div>
              <div className="min-w-0 flex-1">
                <div className="truncate text-sm text-neutral-100">{r.title}</div>
                <div className="text-xs text-neutral-500">
                  {TYPE_LABELS[r.type]}{r.year ? ` · ${r.year}` : ''}
                </div>
              </div>
            </button>
          ))}
          <button
            type="submit"
            role="option"
            aria-selected={active === allIndex}
            onMouseEnter={() => setActive(allIndex)}
            className={`flex w-full items-center justify-between border-t border-white/5 px-3 py-2.5 text-left text-sm text-neutral-300 ${active === allIndex ? 'bg-white/10' : ''}`}
          >
            <span className="truncate">View all results for “{term}”</span>
            <ArrowRight size={14} className="shrink-0" />
          </button>
        </div>
      )}
    </form>
    </>
  );
});

export default HeaderSearch;
