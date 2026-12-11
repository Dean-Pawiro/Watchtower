import { useCallback, useEffect, useState } from 'react';
import { Captions, Download, X } from 'lucide-react';
import { api } from '../lib/api.js';
import { cueAt, parseSubtitles } from '../lib/subtitles.js';

const LANG_KEY = 'wt.subs.lang';
const ON_KEY = 'wt.subs.on';

/**
 * Watchtower's own subtitles for one episode or film: on/off and language (kept per
 * device), the files found (best first), the chosen file's cues, and a sooner/later
 * offset kept per title.
 */
export function useOwnSubtitles({ type, id, season, episode, titleKey }) {
  const [on, setOnState] = useState(() => localStorage.getItem(ON_KEY) === '1');
  const [lang, setLangState] = useState(() => localStorage.getItem(LANG_KEY) || 'en');
  const [offset, setOffsetState] = useState(0);
  const [list, setList] = useState({ key: '', options: [], languages: {}, configured: true });
  const [choice, setChoice] = useState(null);
  const [cues, setCues] = useState([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [wanted, setWanted] = useState(false); // the panel is open: load the list even when off

  const setOn = (v) => {
    localStorage.setItem(ON_KEY, v ? '1' : '0');
    setOnState(v);
  };
  const setLang = (v) => {
    localStorage.setItem(LANG_KEY, v);
    setLangState(v);
  };
  useEffect(() => setOffsetState(Number(localStorage.getItem(`wt.subs.offset.${titleKey}`)) || 0), [titleKey]);
  const setOffset = (v) => {
    const r = Math.round(v * 10) / 10;
    localStorage.setItem(`wt.subs.offset.${titleKey}`, String(r));
    setOffsetState(r);
  };

  const listKey = `${type}/${id}/${season ?? ''}/${episode ?? ''}/${lang}`;
  useEffect(() => {
    if (!(on || wanted) || !id) return undefined;
    if (list.key === listKey) return undefined;
    const ctrl = new AbortController();
    setBusy(true);
    setError('');
    setChoice(null);
    setCues([]);
    api.subtitles(type, id, { season, episode, lang }, { signal: ctrl.signal }).then(
      (r) => {
        setList({ key: listKey, options: r.options || [], languages: r.languages || {}, configured: r.configured });
        setChoice(r.options?.[0]?.id || null);
        setBusy(false);
      },
      (e) => {
        if (e.name === 'AbortError') return;
        setError(e.message);
        setBusy(false);
      },
    );
    return () => ctrl.abort();
  }, [on, wanted, listKey]); // eslint-disable-line react-hooks/exhaustive-deps

  const [text, setText] = useState({ id: null, raw: '' });
  useEffect(() => {
    if (!on || !choice || text.id === choice) return undefined;
    let live = true;
    setBusy(true);
    api.subtitleFile(choice).then(
      (raw) => {
        if (!live) return;
        setText({ id: choice, raw });
        setBusy(false);
      },
      (e) => {
        if (!live) return;
        setError(e.message);
        setBusy(false);
      },
    );
    return () => {
      live = false;
    };
  }, [on, choice]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => setCues(on && text.id === choice ? parseSubtitles(text.raw) : []), [on, choice, text]);

  const download = useCallback(
    async (fileName) => {
      if (!choice) return;
      setError('');
      try {
        const raw = text.id === choice ? text.raw : await api.subtitleFile(choice);
        const ext = /^\s*WEBVTT/.test(raw) ? 'vtt' : 'srt';
        const url = URL.createObjectURL(new Blob([raw], { type: 'text/plain;charset=utf-8' }));
        const a = document.createElement('a');
        a.href = url;
        a.download = `${fileName}.${lang}.${ext}`;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 10000);
      } catch (e) {
        setError(e.message);
      }
    },
    [choice, text, lang],
  );

  const options = list.key === listKey ? list.options : [];
  return {
    on, setOn, lang, setLang, offset, setOffset, options, choice, setChoice, cues, busy, error,
    languages: list.languages, configured: list.configured, setWanted, download,
  };
}

const btn = 'rounded-md px-2.5 py-1.5 text-sm ring-1 ring-white/15 hover:ring-white/40 disabled:opacity-50';
const select = 'rounded-md bg-neutral-900 px-2 py-1.5 text-sm outline-none ring-1 ring-white/15 focus:ring-white/40';
const LANGS_FALLBACK = { en: 'English', nl: 'Dutch' };

/** Settings for Watchtower's own subtitles, under the player. */
export function SubtitlePanel({ subs, fileName, rareTimes, onClose }) {
  const { setWanted } = subs;
  useEffect(() => {
    setWanted(true);
    return () => setWanted(false);
  }, [setWanted]);
  const langs = Object.keys(subs.languages || {}).length ? subs.languages : LANGS_FALLBACK;
  const fmt = (o) => `${o > 0 ? '+' : ''}${o.toFixed(1)} s`;

  return (
    <div className="mx-auto max-w-7xl px-4 pb-4 sm:px-6">
      <div className="rounded-lg bg-neutral-900/80 p-4 ring-1 ring-white/10">
        <div className="flex items-center justify-between">
          <h2 className="inline-flex items-center gap-2 font-semibold">
            <Captions size={16} /> Subtitles
          </h2>
          <button onClick={onClose} aria-label="Close" className="text-neutral-400 hover:text-white">
            <X size={18} />
          </button>
        </div>
        <p className="mt-1 text-sm text-neutral-400">
          Watchtower's own subtitles show over the player and follow its timing. In the player's own fullscreen they're hidden: use Watchtower's
          Fullscreen button. Or download the file and load it in the player's subtitle menu.
        </p>
        {rareTimes && (
          <p className="mt-1 text-sm text-amber-300">This player rarely reports its position, so the timing can drift: try another source or download the file.</p>
        )}
        {!subs.configured && <p className="mt-1 text-sm text-amber-300">No subtitle service is set up on the server.</p>}
        <div className="mt-3 flex flex-wrap items-center gap-2">
          <button
            onClick={() => subs.setOn(!subs.on)}
            className={`rounded-full px-3 py-1 text-sm ${subs.on ? 'bg-white text-black' : 'ring-1 ring-white/15 hover:ring-white/40'}`}
          >
            {subs.on ? 'On' : 'Off'}
          </button>
          <select value={subs.lang} onChange={(e) => subs.setLang(e.target.value)} className={select} aria-label="Language">
            {Object.entries(langs).map(([code, name]) => (
              <option key={code} value={code}>
                {name}
              </option>
            ))}
          </select>
          <select
            value={subs.choice || ''}
            onChange={(e) => subs.setChoice(e.target.value)}
            disabled={!subs.options.length}
            className={`${select} max-w-full sm:max-w-md`}
            aria-label="Subtitle file"
          >
            {!subs.options.length && <option value="">{subs.busy ? 'Searching…' : 'None found'}</option>}
            {subs.options.map((o, i) => (
              <option key={o.id} value={o.id}>
                {i + 1}. {o.machine ? 'Machine translation' : o.release}
                {o.hi ? ' (HI)' : ''}
              </option>
            ))}
          </select>
          <button onClick={() => subs.download(fileName)} disabled={!subs.choice} className={`${btn} inline-flex items-center gap-1.5`}>
            <Download size={14} /> Download
          </button>
        </div>
        <div className="mt-3 flex flex-wrap items-center gap-2 text-sm">
          <span className="text-neutral-400">Timing</span>
          <button onClick={() => subs.setOffset(subs.offset - 0.5)} className={btn}>
            Sooner
          </button>
          <span className="w-16 text-center tabular-nums">{fmt(subs.offset)}</span>
          <button onClick={() => subs.setOffset(subs.offset + 0.5)} className={btn}>
            Later
          </button>
          {subs.offset !== 0 && (
            <button onClick={() => subs.setOffset(0)} className="text-neutral-400 hover:text-white">
              Reset
            </button>
          )}
          {subs.busy && <span className="text-neutral-500">Loading…</span>}
        </div>
        {subs.error && <p className="mt-2 text-sm text-red-300">{subs.error}</p>}
      </div>
    </div>
  );
}

/** The current subtitle line, over the player (inside the box Watchtower fullscreens). */
export function SubtitleOverlay({ cues, clock, offset }) {
  const [line, setLine] = useState('');
  useEffect(() => {
    if (!cues.length) {
      setLine('');
      return undefined;
    }
    const tick = () => setLine(clock.started() ? cueAt(cues, clock.now() - offset)?.text || '' : '');
    tick();
    const t = setInterval(tick, 150);
    return () => clearInterval(t);
  }, [cues, clock, offset]);
  if (!line) return null;
  return (
    <div className="pointer-events-none absolute inset-x-0 bottom-[11%] z-10 flex justify-center px-4">
      <p className="whitespace-pre-line rounded bg-black/60 px-2 py-0.5 text-center text-[clamp(14px,2.4vw,32px)] font-medium leading-snug text-white [text-shadow:0_1px_2px_#000]">
        {line}
      </p>
    </div>
  );
}
