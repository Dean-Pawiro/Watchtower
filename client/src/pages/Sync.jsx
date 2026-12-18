import { useCallback, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { AlertTriangle, ArrowLeft, Check, CloudDownload, CloudUpload, Link2, LoaderCircle, RefreshCw, RotateCcw, Trash2, Unlink } from 'lucide-react';
import { api } from '../lib/api.js';

const ABOUT = {
  anilist: 'Anime: episode progress, status and rating.',
  trakt: 'Movies and TV: watched history and watchlist.',
  mal: 'Anime: episode progress, status and rating (alongside or instead of AniList).',
};

const NAMES = { anilist: 'AniList', trakt: 'Trakt', mal: 'MyAnimeList' };

const ACTIONS = {
  watched: 'Watched',
  entry: 'List update',
  watchlist_add: 'Add to watchlist',
  watchlist_remove: 'Remove from watchlist',
};

const fmt = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const when = (s) => (s ? fmt.format(new Date(s.replace(' ', 'T'))) : 'never');

function itemLabel(p) {
  const ep = p.type === 'tv' && p.episode ? ` S${p.season} E${p.episode}` : p.type === 'anime' && p.episode ? ` Ep ${p.episode}` : '';
  return `${p.title}${ep}`;
}

function Account({ a, onChange, onNote, busy, setBusy, showSendAll }) {
  const connect = async () => {
    setBusy(a.provider);
    try {
      const { url } = await api.syncConnect(a.provider);
      window.location.assign(url);
    } catch (e) {
      setBusy('');
      onChange(e.message);
    }
  };
  const disconnect = async () => {
    if (!window.confirm(`Unlink ${a.name}? Nothing is deleted on ${a.name}; items waiting to be sent stay queued.`)) return;
    setBusy(a.provider);
    try {
      await api.syncDisconnect(a.provider);
      onChange();
    } catch (e) {
      onChange(e.message);
    } finally {
      setBusy('');
    }
  };

  const sendAll = async () => {
    if (!window.confirm(`Send your whole anime list to ${a.name}? Titles there are only added or moved forward, never lowered or removed.`)) return;
    setBusy(a.provider);
    try {
      const { queued } = await api.syncSendAll(a.provider);
      onNote(`${queued} anime queued for ${a.name}. About 25 go out per minute.`);
      onChange();
    } catch (e) {
      onChange(e.message);
    } finally {
      setBusy('');
    }
  };

  const waiting = a.pending + a.retrying;
  return (
    <section className="rounded-lg bg-neutral-900/70 p-5 ring-1 ring-white/10">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="text-lg font-semibold">{a.name}</h2>
          <p className="text-sm text-neutral-400">{ABOUT[a.provider]}</p>
        </div>
        {a.connected ? (
          <button
            onClick={disconnect}
            disabled={busy === a.provider}
            className="inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm text-neutral-300 ring-1 ring-white/20 hover:ring-white/50 disabled:opacity-50"
          >
            <Unlink size={14} /> Unlink
          </button>
        ) : (
          <button
            onClick={connect}
            disabled={!a.configured || busy === a.provider}
            className="inline-flex items-center gap-1.5 rounded-md bg-white px-4 py-1.5 text-sm font-semibold text-black hover:bg-neutral-200 disabled:opacity-40"
          >
            {busy === a.provider ? <LoaderCircle size={14} className="animate-spin" /> : <Link2 size={14} />} Connect
          </button>
        )}
      </div>

      {!a.configured && (
        <p className="mt-4 rounded-md bg-amber-500/10 p-3 text-sm text-amber-200">
          Not set up yet: add <code>{a.provider.toUpperCase()}_CLIENT_ID</code>{a.provider === 'anilist' && <>, <code>ANILIST_CLIENT_SECRET</code></>} and{' '}
          <code>APP_URL</code> to <code>.env</code>.
          {a.redirect_uri && (
            <>
              {' '}Use this redirect URL when you register the app: <code className="break-all">{a.redirect_uri}</code>
            </>
          )}
        </p>
      )}

      {a.connected && (
        <dl className="mt-4 grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-4">
          <div>
            <dt className="text-neutral-500">Account</dt>
            <dd className="inline-flex items-center gap-1 text-neutral-200">
              <Check size={14} className="text-emerald-400" /> {a.username || 'connected'}
            </dd>
          </div>
          <div>
            <dt className="text-neutral-500">Import</dt>
            <dd className="text-neutral-200">{a.imported_at ? `Last pull ${when(a.pulled_at)}` : 'Starts within a minute'}</dd>
          </div>
          <div>
            <dt className="text-neutral-500">Last sent</dt>
            <dd className="text-neutral-200">{when(a.pushed_at)}</dd>
          </div>
          <div>
            <dt className="text-neutral-500">Waiting</dt>
            <dd className="text-neutral-200">
              {waiting} item{waiting === 1 ? '' : 's'}
              {a.stuck > 0 && <span className="text-red-400"> · {a.stuck} failed</span>}
            </dd>
          </div>
        </dl>
      )}
      {showSendAll && (a.provider === 'anilist' || a.provider === 'mal') && (
        <div className="mt-4 flex flex-wrap items-center gap-3">
          <button
            onClick={sendAll}
            disabled={busy === a.provider}
            className="inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm text-neutral-300 ring-1 ring-white/20 hover:ring-white/50 disabled:opacity-50"
          >
            <CloudUpload size={14} /> Send whole anime list
          </button>
          <span className="text-xs text-neutral-500">
            Adds what {a.name} is missing from {a.provider === 'mal' ? 'AniList' : 'MyAnimeList'}, and titles you tracked before linking.
          </span>
        </div>
      )}
      {!a.connected && a.configured && waiting > 0 && (
        <p className="mt-4 text-sm text-neutral-400">
          {waiting} item{waiting === 1 ? '' : 's'} will be sent once you connect.
        </p>
      )}
      {a.error && (
        <p className="mt-4 inline-flex items-start gap-2 rounded-md bg-red-500/10 p-3 text-sm text-red-200">
          <AlertTriangle size={16} className="mt-0.5 shrink-0" /> {a.error}
        </p>
      )}
    </section>
  );
}

export default function Sync() {
  const [params, setParams] = useSearchParams();
  const [state, setState] = useState({ loading: true, error: '', data: null });
  const [busy, setBusy] = useState('');
  const [note, setNote] = useState('');

  const load = useCallback(async (error = '') => {
    try {
      const data = await api.syncStatus();
      setState({ loading: false, error, data });
    } catch (e) {
      setState((s) => ({ ...s, loading: false, error: e.message }));
    }
  }, []);

  useEffect(() => {
    load();
    const t = setInterval(() => load(), 30000); // picks up the worker's progress
    return () => clearInterval(t);
  }, [load]);

  useEffect(() => {
    const p = params.get('connected');
    if (p) {
      setNote(`${NAMES[p] ?? p} connected. The first import runs within a minute.`);
      setParams({}, { replace: true });
    }
  }, [params, setParams]);

  const run = async (what) => {
    setBusy(what);
    setNote('');
    try {
      if (what === 'push') {
        const r = await api.syncRun();
        setState({ loading: false, error: '', data: r.status });
        setNote(r.busy ? 'The worker is running right now; your items go out with it.' : 'Queue sent.');
      } else {
        await api.syncPull();
        setNote('Pull scheduled: the worker fetches your lists within a minute.');
        load();
      }
    } catch (e) {
      setState((s) => ({ ...s, error: e.message }));
    } finally {
      setBusy('');
    }
  };

  const itemAction = async (fn, id) => {
    try {
      await fn(id);
      load();
    } catch (e) {
      setState((s) => ({ ...s, error: e.message }));
    }
  };

  const data = state.data;
  const anyConnected = data?.accounts.some((a) => a.connected);
  // the send-all buttons copy one anime service's list to the other, so they need both
  const bothAnime = ['anilist', 'mal'].every((p) => data?.accounts?.find((a) => a.provider === p)?.connected);

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 sm:px-6">
      <Link to="/settings" className="inline-flex items-center gap-1.5 text-sm text-neutral-400 hover:text-white">
        <ArrowLeft size={16} /> Settings
      </Link>
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-display text-4xl leading-none">Sync</h1>
          <p className="text-sm text-neutral-400">
            Watchtower is the source of truth. Changes are sent every minute; your lists are pulled once a day and
            merged so the highest progress wins.
          </p>
        </div>
        {anyConnected && (
          <div className="flex gap-2">
            <button
              onClick={() => run('push')}
              disabled={!!busy}
              className="inline-flex items-center gap-1.5 rounded-md bg-white px-4 py-1.5 text-sm font-semibold text-black hover:bg-neutral-200 disabled:opacity-50"
            >
              <RefreshCw size={14} className={busy === 'push' ? 'animate-spin' : ''} /> Send now
            </button>
            <button
              onClick={() => run('pull')}
              disabled={!!busy}
              className="inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm ring-1 ring-white/20 hover:ring-white/50 disabled:opacity-50"
            >
              <CloudDownload size={14} /> Pull now
            </button>
          </div>
        )}
      </div>

      {note && <p className="rounded-md bg-emerald-500/10 p-3 text-sm text-emerald-200">{note}</p>}
      {state.error && <p className="rounded-md bg-red-500/10 p-3 text-sm text-red-200">{state.error}</p>}
      {state.loading && <p className="text-neutral-500">Loading…</p>}

      {data && (
        <>
          <div className="space-y-4">
            {data.accounts.map((a) => (
              <Account key={a.provider} a={a} busy={busy} setBusy={setBusy} onChange={load} onNote={setNote} showSendAll={bothAnime} />
            ))}
          </div>

          <section>
            <h2 className="mb-3 text-lg font-semibold">Failed items</h2>
            {data.problems.length === 0 ? (
              <p className="text-sm text-neutral-500">Nothing has failed.</p>
            ) : (
              <ul className="divide-y divide-white/5 rounded-lg ring-1 ring-white/10">
                {data.problems.map((p) => (
                  <li key={p.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 text-sm">
                    <div className="min-w-0 flex-1">
                      <div className="truncate text-neutral-200">{itemLabel(p)}</div>
                      <div className="text-xs text-neutral-500">
                        {NAMES[p.target] ?? p.target} · {ACTIONS[p.action] ?? p.action} ·{' '}
                        {p.stuck ? 'gave up' : `try ${p.attempts + 1} at ${when(p.next_try)}`}
                      </div>
                      {p.error && <div className="text-xs text-red-300">{p.error}</div>}
                    </div>
                    <button
                      onClick={() => itemAction(api.syncRetry, p.id)}
                      className="inline-flex items-center gap-1 text-neutral-400 hover:text-white"
                    >
                      <RotateCcw size={14} /> Retry
                    </button>
                    <button
                      onClick={() => itemAction(api.syncDrop, p.id)}
                      className="inline-flex items-center gap-1 text-neutral-400 hover:text-red-300"
                    >
                      <Trash2 size={14} /> Drop
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </section>
        </>
      )}
    </div>
  );
}
