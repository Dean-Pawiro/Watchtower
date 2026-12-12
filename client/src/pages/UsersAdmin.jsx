import { useCallback, useEffect, useState } from 'react';
import {
  Check, ChevronDown, Globe, History as HistoryIcon, KeyRound, Laptop, Lock, LogOut, Monitor, Play, RefreshCw, ShieldCheck, ShieldOff, Smartphone, Tablet, Trash2,
  TriangleAlert, Unlock, UserPlus, X,
} from 'lucide-react';
import { Link } from 'react-router';
import { api } from '../lib/api.js';
import { useAuth } from '../lib/auth.jsx';
import Avatar from '../components/Avatar.jsx';
import SettingsTabs from '../components/SettingsTabs.jsx';
import PasswordInput from '../components/PasswordInput.jsx';

const input =
  'w-full rounded-md bg-neutral-900 px-3 py-2 text-sm outline-none ring-1 ring-white/10 placeholder:text-neutral-600 focus:ring-white/30';
const button =
  'inline-flex items-center gap-1.5 rounded-md bg-white px-4 py-2 text-sm font-semibold text-black hover:bg-neutral-200 disabled:opacity-50';
const ghost = 'inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs text-neutral-300 ring-1 ring-white/15 hover:ring-white/40 disabled:opacity-50';

const toDate = (s) => (s ? new Date(s.replace(' ', 'T')) : null);
const dateTime = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const regionNames = new Intl.DisplayNames(['en'], { type: 'region' });

function ago(s) {
  const d = toDate(s);
  if (!d) return 'never';
  const sec = Math.round((Date.now() - d.getTime()) / 1000);
  if (sec < 60) return 'just now';
  if (sec < 3600) return `${Math.floor(sec / 60)} min ago`;
  if (sec < 86400) return `${Math.floor(sec / 3600)} h ago`;
  if (sec < 7 * 86400) return `${Math.floor(sec / 86400)} d ago`;
  return dateTime.format(d);
}

const LIVE_POLL_MS = 30_000;

/** "just now", "12 min ago" from a number of seconds (server-computed, so no clock skew). */
const agoSec = (sec) => ago(new Date(Date.now() - sec * 1000).toISOString());

const clock = (s) => {
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const ss = String(s % 60).padStart(2, '0');
  return h ? `${h}:${String(m).padStart(2, '0')}:${ss}` : `${m}:${ss}`;
};

/** What someone is playing right now, with how far along they are. */
function NowWatching({ w }) {
  const pct = w.duration ? Math.min(100, Math.round((w.position / w.duration) * 100)) : null;
  const ep = w.type === 'movie' ? null : w.season ? `S${w.season} E${w.episode}` : `Episode ${w.episode}`;
  return (
    <Link to={`/title/${w.type}/${w.id}`} className="mt-2 flex max-w-sm items-center gap-2.5 rounded-md bg-white/5 p-1.5 pr-3 ring-1 ring-white/10 hover:ring-white/25">
      {w.poster ? (
        <img src={w.poster} alt="" className="h-12 w-8 shrink-0 rounded object-cover" />
      ) : (
        <div className="h-12 w-8 shrink-0 rounded bg-neutral-800" />
      )}
      <div className="min-w-0 flex-1">
        <div className="flex items-center gap-1 text-xs font-medium text-emerald-300">
          <Play size={10} className="fill-current" /> Watching now
        </div>
        <div className="truncate text-sm text-neutral-100">
          {w.title}
          {ep && <span className="text-neutral-400"> · {ep}</span>}
        </div>
        <div className="mt-1 flex items-center gap-2 text-[11px] text-neutral-500">
          {pct !== null && (
            <span className="h-1 flex-1 overflow-hidden rounded-full bg-white/10">
              <span className="block h-full bg-emerald-400" style={{ width: `${pct}%` }} />
            </span>
          )}
          <span className="shrink-0">{clock(w.position)}{w.duration ? ` / ${clock(w.duration)}` : ''}</span>
        </div>
      </div>
    </Link>
  );
}

const typeLabel = { movie: 'Movie', tv: 'Series', anime: 'Anime' };
const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;

/** Admin-only: a small overview of what someone has watched, newest first, one line per title. */
function WatchedOverview({ id }) {
  const [data, setData] = useState(null);
  const [err, setErr] = useState(null);
  const [all, setAll] = useState(false);
  useEffect(() => {
    api.adminUserWatched(id).then(setData, (e) => setErr(e.message));
  }, [id]);

  if (err) return <p className="mt-3 text-xs text-red-300 sm:pl-[52px]">{err}</p>;
  if (!data) return <p className="mt-3 text-xs text-neutral-500 sm:pl-[52px]">Loading…</p>;
  const { counts, titles } = data;
  const shown = all ? titles : titles.slice(0, 6);
  return (
    <div className="mt-3 sm:pl-[52px]">
      <div className="flex flex-wrap gap-x-3 gap-y-1 text-xs text-neutral-400">
        <span>{plural(counts.movie, 'movie', 'movies')}</span>
        <span>{plural(counts.tv, 'series', 'series')}</span>
        <span>{counts.anime} anime</span>
        <span>{plural(counts.episodes, 'episode', 'episodes')} watched</span>
      </div>
      {titles.length === 0 ? (
        <p className="mt-2 text-xs text-neutral-500">Nothing watched yet.</p>
      ) : (
        <ul className="mt-2 divide-y divide-white/5 rounded-md bg-white/[0.02] ring-1 ring-white/10">
          {shown.map((t) => {
            const ep = t.type === 'movie' ? null : t.season ? `S${t.season} E${t.episode}` : `Episode ${t.episode}`;
            const where = t.watched ? 'Finished' : t.duration ? `Stopped at ${clock(t.position)} / ${clock(t.duration)}` : `Stopped at ${clock(t.position)}`;
            return (
              <li key={`${t.type}-${t.id}`}>
                <Link to={`/title/${t.type}/${t.id}`} className="flex items-center gap-2.5 p-1.5 pr-3 hover:bg-white/[0.03]">
                  <div className="h-10 w-7 shrink-0 overflow-hidden rounded bg-neutral-800">
                    {t.poster && (
                      <img src={t.poster} alt="" loading="lazy" onError={(e) => { e.currentTarget.style.display = 'none'; }} className="h-full w-full object-cover" />
                    )}
                  </div>
                  <div className="min-w-0 flex-1">
                    <div className="truncate text-sm text-neutral-100">
                      {t.title}
                      {ep && <span className="text-neutral-400"> · {ep}</span>}
                    </div>
                    <div className="truncate text-[11px] text-neutral-500">
                      {typeLabel[t.type]} · {where}
                    </div>
                  </div>
                  <span className="shrink-0 text-[11px] text-neutral-500">{ago(t.at)}</span>
                </Link>
              </li>
            );
          })}
        </ul>
      )}
      {titles.length > 6 && (
        <button onClick={() => setAll(!all)} className="mt-1.5 text-xs text-neutral-400 hover:text-white">
          {all ? 'Show less' : `Show all ${titles.length}${titles.length >= 40 ? ' latest' : ''}`}
        </button>
      )}
    </div>
  );
}

const waitText = (sec) => {
  const h = Math.floor(sec / 3600);
  const m = Math.ceil((sec % 3600) / 60);
  return h ? `${h} h${m ? ` ${m} min` : ''}` : `${Math.max(1, m)} min`;
};

function countryName(code) {
  try {
    return regionNames.of(code);
  } catch {
    return code;
  }
}

/** "Netherlands · 81.204.0.1", or "Home network" for LAN addresses. */
function Place({ ip, country, local }) {
  return (
    <span className="inline-flex min-w-0 items-center gap-1.5">
      <Globe size={13} className="shrink-0 text-neutral-500" />
      <span className="truncate">
        {local ? 'Home network' : country ? countryName(country) : 'Unknown country'}
        <span className="text-neutral-500"> · {ip}</span>
      </span>
    </span>
  );
}

function DeviceIcon({ type, size = 16 }) {
  const Icon = type === 'phone' ? Smartphone : type === 'tablet' ? Tablet : type === 'desktop' ? Laptop : Monitor;
  return <Icon size={size} className="shrink-0 text-neutral-400" />;
}

function Section({ title, description, actions, children }) {
  return (
    <section className="rounded-lg bg-neutral-900/70 p-5 ring-1 ring-white/10">
      <div className="flex items-start justify-between gap-3">
        <div>
          <h2 className="text-lg font-semibold">{title}</h2>
          {description && <p className="mt-0.5 text-sm text-neutral-400">{description}</p>}
        </div>
        {actions}
      </div>
      <div className="mt-4">{children}</div>
    </section>
  );
}

function Message({ msg }) {
  if (!msg) return null;
  return <p className={`mt-3 text-sm ${msg.ok ? 'text-emerald-300' : 'text-red-300'}`}>{msg.text}</p>;
}

/** The Users tab in Settings: admins only. */
export default function UsersAdmin() {
  const { user } = useAuth();
  const [tick, setTick] = useState(0); // bumping it reloads every section
  const reload = useCallback(() => setTick((t) => t + 1), []);

  if (!user.is_admin) {
    return (
      <div className="mx-auto max-w-4xl space-y-5 px-4 py-8 sm:px-6">
        <h1 className="font-display text-4xl leading-none">Settings</h1>
        <SettingsTabs />
        <p className="text-neutral-400">Only admins can see this page.</p>
      </div>
    );
  }

  return (
    <div className="mx-auto max-w-4xl space-y-5 px-4 py-8 sm:px-6">
      <div className="flex items-center justify-between">
        <h1 className="font-display text-4xl leading-none">Settings</h1>
        <button onClick={reload} className={ghost} title="Reload everything">
          <RefreshCw size={13} /> Refresh
        </button>
      </div>
      <SettingsTabs />
      <Users me={user} tick={tick} onChange={reload} />
      <Devices tick={tick} />
      <Blocks tick={tick} onChange={reload} />
      <Activity tick={tick} />
    </div>
  );
}

// Sort choices for the Users list; the pick is remembered in this browser.
const USER_SORTS = [
  ['added', 'Date added'],
  ['name', 'Name A-Z'],
  ['active', 'Last active'],
  ['signin', 'Last sign-in'],
];
const USER_SORT_KEY = 'wt.usersSort';
const time = (d) => (d ? new Date(d.replace(' ', 'T')).getTime() || 0 : 0);
const USER_SORTERS = {
  added: (a, b) => time(a.created_at) - time(b.created_at) || a.id - b.id,
  name: (a, b) => a.display_name.localeCompare(b.display_name, undefined, { sensitivity: 'base' }),
  // online first, then most recently seen; never signed in last
  active: (a, b) => (b.online - a.online) || (a.seen_ago ?? Infinity) - (b.seen_ago ?? Infinity),
  signin: (a, b) => time(b.last_login_at) - time(a.last_login_at),
};

function Users({ me, tick, onChange }) {
  const [users, setUsers] = useState(null);
  const [sort, setSort] = useState(() => {
    const saved = localStorage.getItem(USER_SORT_KEY);
    return USER_SORTERS[saved] ? saved : 'added';
  });
  const pickSort = (v) => {
    setSort(v);
    localStorage.setItem(USER_SORT_KEY, v);
  };
  const [backup, setBackup] = useState(null);
  const [form, setForm] = useState({ username: '', display_name: '', password: '', is_admin: false });
  const [resetFor, setResetFor] = useState(null);
  const [profileFor, setProfileFor] = useState(null);
  const [newPassword, setNewPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState(null);

  useEffect(() => {
    const load = () => api.users().then((r) => { setUsers(r.users); setBackup(r.backup); }, (e) => setMsg({ text: e.message }));
    load();
    const t = setInterval(load, LIVE_POLL_MS); // keeps the online dots and "Watching" current
    return () => clearInterval(t);
  }, [tick]);

  const field = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value }));

  const run = async (fn, ok) => {
    setBusy(true);
    setMsg(null);
    try {
      await fn();
      if (ok) setMsg({ ok: true, text: ok });
      onChange();
      return true;
    } catch (err) {
      setMsg({ text: err.message });
      return false;
    } finally {
      setBusy(false);
    }
  };

  const create = async (e) => {
    e.preventDefault();
    if (await run(() => api.createUser(form), `Created "${form.username}". Share the username and password with them yourself.`)) {
      setForm({ username: '', display_name: '', password: '', is_admin: false });
    }
  };

  const remove = (u) => {
    if (!window.confirm(`Remove ${u.display_name} (@${u.username})? Their list, progress and history are deleted for good and they are signed out.`)) return;
    run(() => api.deleteUser(u.id), `Removed ${u.display_name}.`);
  };

  const toggleAdmin = (u) => {
    const text = u.is_admin ? `Take admin rights away from ${u.display_name}?` : `Make ${u.display_name} an admin? Admins can add and remove users and see this page.`;
    if (!window.confirm(text)) return;
    run(() => api.updateUser(u.id, { is_admin: !u.is_admin }), `${u.display_name} is ${u.is_admin ? 'no longer an admin' : 'now an admin'}.`);
  };

  const clearPin = (u) => {
    if (!window.confirm(`Remove ${u.display_name}'s PIN? They sign in with their password until they set a new one, and they are signed out everywhere.`)) return;
    run(() => api.updateUser(u.id, { clear_pin: true }), `${u.display_name} now signs in with their password.`);
  };

  const resetPassword = async (e) => {
    e.preventDefault();
    const u = resetFor;
    if (await run(() => api.updateUser(u.id, { password: newPassword }), `New password set for ${u.display_name}. They are signed out everywhere; tell them the new one yourself.`)) {
      setResetFor(null);
      setNewPassword('');
    }
  };

  return (
    <Section
      title="Users"
      description="Everyone on the &quot;Who's watching?&quot; screen. Only admins add or remove users; each person sets their own nickname, picture and PIN."
      actions={
        <select
          value={sort}
          onChange={(e) => pickSort(e.target.value)}
          aria-label="Sort users"
          className="shrink-0 rounded-md bg-neutral-900 px-2.5 py-1.5 text-sm ring-1 ring-white/10 focus:outline-none focus:ring-white/30"
        >
          {USER_SORTS.map(([v, label]) => <option key={v} value={v}>{label}</option>)}
        </select>
      }
    >
      {users && (
        <ul className="divide-y divide-white/5 rounded-md ring-1 ring-white/10">
          {[...users].sort(USER_SORTERS[sort]).map((u) => (
            <li key={u.id} className="px-3 py-3 text-sm">
              <div className="flex flex-wrap items-center gap-3">
                <div className="relative shrink-0" title={u.online ? 'Online now' : u.seen_ago != null ? `Last active ${agoSec(u.seen_ago)}` : 'Not signed in'}>
                  <Avatar avatar={u.avatar} name={u.display_name} id={u.id} className="h-10 w-10" text="text-base" />
                  <span
                    className={`absolute -bottom-0.5 -right-0.5 h-3.5 w-3.5 rounded-full ring-2 ring-neutral-900 ${u.online ? 'bg-emerald-400' : 'bg-neutral-600'}`}
                  />
                </div>
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-1.5 text-neutral-100">
                    {u.display_name} <span className="text-neutral-500">@{u.username}</span>
                    {u.is_admin && <span className="inline-flex items-center gap-0.5 rounded bg-amber-300/10 px-1.5 text-[11px] text-amber-300"><ShieldCheck size={11} /> Admin</span>}
                    {u.id === me.id && <span className="rounded bg-white/10 px-1.5 text-[11px] text-neutral-300">You</span>}
                    {u.online && <span className="text-[11px] text-emerald-300">Online</span>}
                  </div>
                  {u.online_devices >= 2 && (
                    <div
                      className="mt-1 inline-flex items-center gap-1 rounded bg-amber-400/10 px-1.5 py-0.5 text-xs text-amber-300"
                      title="Several devices on this account were active in the last 5 minutes. See Active devices below."
                    >
                      <TriangleAlert size={12} />
                      {u.online_devices} devices online now
                      {u.online_networks >= 2
                        ? ` on ${u.online_networks} different networks: someone else may be using this account`
                        : ', all on one network'}
                    </div>
                  )}
                  {u.watching && <NowWatching w={u.watching} />}
                  <div className="mt-0.5 flex flex-wrap gap-x-3 text-xs text-neutral-500">
                    <span className="inline-flex items-center gap-1">
                      {u.unlock === 'pin' ? <Lock size={11} /> : <KeyRound size={11} />}
                      {u.unlock === 'pin' ? 'PIN' : u.pin_locked ? 'Password (PIN locked)' : 'Password'}
                    </span>
                    {!u.online && u.seen_ago != null && <span>Active {agoSec(u.seen_ago)}</span>}
                    <span>Last sign-in {ago(u.last_login_at)}</span>
                    <span>{u.devices} {u.devices === 1 ? 'device' : 'devices'} signed in</span>
                    {u.linked.length > 0 && <span>Linked {u.linked.map((p) => (p === 'anilist' ? 'AniList' : 'Trakt')).join(', ')}</span>}
                  </div>
                </div>
                <div className="flex basis-full flex-wrap gap-1.5 sm:basis-auto">
                  <button
                    onClick={() => setProfileFor(profileFor === u.id ? null : u.id)}
                    aria-expanded={profileFor === u.id}
                    className={`${ghost} ${profileFor === u.id ? 'text-white ring-white/40' : ''}`}
                  >
                    <HistoryIcon size={12} /> Watched
                    <ChevronDown size={12} className={`transition-transform duration-150 ${profileFor === u.id ? 'rotate-180' : ''}`} />
                  </button>
                  <button disabled={busy} onClick={() => { setResetFor(u); setNewPassword(''); }} className={ghost}>
                    <KeyRound size={12} /> Password
                  </button>
                  {u.has_pin && (
                    <button disabled={busy} onClick={() => clearPin(u)} className={ghost}>
                      <Unlock size={12} /> Remove PIN
                    </button>
                  )}
                  {u.id !== me.id && (
                    <>
                      <button disabled={busy} onClick={() => toggleAdmin(u)} className={ghost}>
                        {u.is_admin ? <ShieldOff size={12} /> : <ShieldCheck size={12} />} {u.is_admin ? 'Remove admin' : 'Make admin'}
                      </button>
                      <button disabled={busy} onClick={() => remove(u)} title={`Remove ${u.username}`} className={`${ghost} hover:text-red-300`}>
                        <Trash2 size={12} /> Remove
                      </button>
                    </>
                  )}
                </div>
              </div>
              {profileFor === u.id && <WatchedOverview id={u.id} />}
              {resetFor?.id === u.id && (
                <form onSubmit={resetPassword} className="mt-3 flex flex-wrap gap-2 pl-[52px]">
                  <PasswordInput
                    autoComplete="new-password"
                    autoFocus
                    placeholder={`New password for ${u.display_name} (10+ characters)`}
                    value={newPassword}
                    onChange={(e) => setNewPassword(e.target.value)}
                    minLength={10}
                    required
                    className={input}
                    wrapperClassName="w-full max-w-xs"
                  />
                  <button disabled={busy || newPassword.length < 10} className={button}><Check size={15} /> Set</button>
                  <button type="button" onClick={() => setResetFor(null)} className={ghost}><X size={12} /> Cancel</button>
                </form>
              )}
            </li>
          ))}
        </ul>
      )}

      <h3 className="mt-6 text-sm font-semibold text-neutral-300">Add a user</h3>
      <form onSubmit={create} className="mt-2 grid gap-3 sm:grid-cols-2">
        <input placeholder="Username" autoComplete="off" value={form.username} onChange={field('username')} className={input} required />
        <input placeholder="Nickname" autoComplete="off" value={form.display_name} onChange={field('display_name')} className={input} />
        <PasswordInput placeholder="Password (10+ characters)" autoComplete="new-password" value={form.password} onChange={field('password')} className={input} minLength={10} required />
        <label className="flex items-center gap-2 text-sm text-neutral-300">
          <input type="checkbox" checked={form.is_admin} onChange={field('is_admin')} className="accent-[var(--color-accent)]" /> Admin (can add and remove users)
        </label>
        <div>
          <button disabled={busy} className={button}>
            <UserPlus size={16} /> Add user
          </button>
        </div>
      </form>
      <Message msg={msg} />
      {backup && (
        <p className="mt-4 border-t border-white/5 pt-3 text-xs text-neutral-500">
          Database backup: weekly, {backup.count} kept{backup.last ? `, last on ${ago(backup.last)}` : ', none yet'} (made by the sync worker).
        </p>
      )}
    </Section>
  );
}

function Devices({ tick }) {
  const [sessions, setSessions] = useState(null);
  const [msg, setMsg] = useState(null);
  const [local, setLocal] = useState(0);

  useEffect(() => {
    const load = () => api.adminSessions().then((r) => setSessions(r.sessions), (e) => setMsg({ text: e.message }));
    load();
    const t = setInterval(load, LIVE_POLL_MS); // keeps the online dots current
    return () => clearInterval(t);
  }, [tick, local]);

  const signOut = async (s) => {
    if (!window.confirm(`Sign ${s.user.name} out on ${s.device.label}?`)) return;
    try {
      await api.adminSignOut(s.id);
      setLocal((n) => n + 1);
    } catch (e) {
      setMsg({ text: e.message });
    }
  };

  return (
    <Section title="Active devices" description="Every phone and computer that is signed in now. Signing one out takes effect on its next click.">
      {!sessions ? (
        <p className="text-sm text-neutral-500">Loading…</p>
      ) : sessions.length === 0 ? (
        <p className="text-sm text-neutral-500">Nobody is signed in.</p>
      ) : (
        <ul className="divide-y divide-white/5 rounded-md ring-1 ring-white/10">
          {sessions.map((s) => (
            <li key={s.id} className="flex items-center gap-3 px-3 py-2.5 text-sm">
              <div className="relative shrink-0" title={s.online ? 'Online now' : 'Not active in the last 5 minutes'}>
                <DeviceIcon type={s.device.type} size={20} />
                <span
                  aria-hidden="true"
                  className={`absolute -bottom-1 -right-1 h-2.5 w-2.5 rounded-full ring-2 ring-neutral-900 ${s.online ? 'bg-emerald-400' : 'bg-neutral-600'}`}
                />
              </div>
              <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-1.5 text-neutral-100">
                  {s.user.name} <span className="text-neutral-400">· {s.device.label}</span>
                  {s.current && <span className="rounded bg-emerald-400/10 px-1.5 text-[11px] text-emerald-300">This device</span>}
                  {s.online && <span className="text-[11px] text-emerald-300">Online</span>}
                </div>
                <div className="mt-0.5 flex flex-wrap gap-x-3 text-xs text-neutral-500" title={s.user_agent || ''}>
                  {s.last_seen ? (
                    <>
                      <Place {...s} />
                      {!s.online && <span>Active {ago(s.last_seen)}</span>}
                    </>
                  ) : (
                    <span>Not used since device tracking was added; details appear on its next visit</span>
                  )}
                  {s.signed_in && <span>Signed in {ago(s.signed_in)}</span>}
                </div>
              </div>
              {!s.current && (
                <button onClick={() => signOut(s)} className={ghost}>
                  <LogOut size={12} /> Sign out
                </button>
              )}
            </li>
          ))}
        </ul>
      )}
      <Message msg={msg} />
    </Section>
  );
}

function Blocks({ tick, onChange }) {
  const [data, setData] = useState(null);
  const [msg, setMsg] = useState(null);

  useEffect(() => {
    api.adminBlocks().then(setData, (e) => setMsg({ text: e.message }));
  }, [tick]);

  const unblock = async (body) => {
    try {
      await api.adminUnblock(body);
      onChange();
    } catch (e) {
      setMsg({ text: e.message });
    }
  };

  const empty = data && data.ips.length === 0 && data.pins.length === 0;

  return (
    <Section
      title="Blocks"
      description={`${data?.max ?? 5} failed sign-ins from one network block it for 12 hours; ${data?.max ?? 5} wrong PINs lock that PIN for 12 hours (the password still works). Failures count down after a good sign-in.`}
    >
      {!data ? (
        <p className="text-sm text-neutral-500">Loading…</p>
      ) : empty ? (
        <p className="text-sm text-neutral-500">Nothing blocked, and no recent failed sign-ins.</p>
      ) : (
        <ul className="divide-y divide-white/5 rounded-md ring-1 ring-white/10">
          {data.ips.map((b) => (
            <li key={b.ip} className="flex items-center gap-3 px-3 py-2.5 text-sm">
              <Globe size={18} className={b.blocked ? 'text-red-400' : 'text-neutral-500'} />
              <div className="min-w-0 flex-1">
                <div className="text-neutral-100"><Place {...b} /></div>
                <div className="text-xs text-neutral-500">
                  {b.blocked ? `Blocked for ${waitText(b.left_sec)}` : `${b.failures} of ${data.max} failures`} · last try {ago(b.last_try)}
                </div>
              </div>
              <button onClick={() => unblock({ ip: b.ip })} className={ghost}>
                <Unlock size={12} /> {b.blocked ? 'Unblock' : 'Clear'}
              </button>
            </li>
          ))}
          {data.pins.map((p) => (
            <li key={p.user.id} className="flex items-center gap-3 px-3 py-2.5 text-sm">
              <Lock size={18} className={p.locked ? 'text-red-400' : 'text-neutral-500'} />
              <div className="min-w-0 flex-1">
                <div className="text-neutral-100">{p.user.name}'s PIN</div>
                <div className="text-xs text-neutral-500">
                  {p.locked ? `Locked for ${waitText(p.left_sec)}` : `${p.failures} wrong ${p.failures === 1 ? 'try' : 'tries'}`}
                </div>
              </div>
              <button onClick={() => unblock({ user_id: p.user.id })} className={ghost}>
                <Unlock size={12} /> {p.locked ? 'Unlock' : 'Clear'}
              </button>
            </li>
          ))}
        </ul>
      )}
      <Message msg={msg} />
    </Section>
  );
}

const REASONS = {
  wrong_pin: 'Wrong PIN',
  wrong_password: 'Wrong password',
  unknown_user: 'Unknown username',
  ip_blocked: 'Network blocked',
  pin_locked: 'PIN locked',
  captcha: 'Failed reCAPTCHA',
};
const METHODS = { pin: 'PIN', password: 'password', username: 'username form' };

function Activity({ tick }) {
  const [users, setUsers] = useState([]);
  const [filter, setFilter] = useState({ user: '', result: '' });
  const [data, setData] = useState(null);
  const [events, setEvents] = useState([]);
  const [open, setOpen] = useState(null);
  const [msg, setMsg] = useState(null);

  useEffect(() => {
    api.users().then((r) => setUsers(r.users), () => {});
  }, [tick]);

  useEffect(() => {
    setMsg(null);
    api.adminActivity(filter).then(
      (r) => {
        setData(r);
        setEvents(r.events);
      },
      (e) => setMsg({ text: e.message }),
    );
  }, [tick, filter]);

  const more = async () => {
    try {
      const r = await api.adminActivity({ ...filter, before: events[events.length - 1].id });
      setData(r);
      setEvents((ev) => [...ev, ...r.events]);
    } catch (e) {
      setMsg({ text: e.message });
    }
  };

  const select = 'rounded-md bg-neutral-900 px-2 py-1.5 text-sm outline-none ring-1 ring-white/10 focus:ring-white/30';

  return (
    <Section
      title="Sign-in log"
      description={`Every sign-in attempt, kept ${data?.keep_days ?? 90} days. "Browser" is the time zone and language the browser reports; it can differ from the country of the IP (for example on a VPN).`}
    >
      {data && (
        <p className="mb-3 text-sm text-neutral-400">
          Last 24 hours: <span className="text-emerald-300">{data.last_day.ok} good</span>,{' '}
          <span className={data.last_day.failed ? 'text-red-300' : ''}>{data.last_day.failed} failed</span>, from {data.last_day.ips}{' '}
          {data.last_day.ips === 1 ? 'address' : 'addresses'}.
        </p>
      )}
      <div className="mb-3 flex flex-wrap gap-2">
        <select value={filter.user} onChange={(e) => setFilter((f) => ({ ...f, user: e.target.value }))} className={select} aria-label="User">
          <option value="">Everyone</option>
          {users.map((u) => <option key={u.id} value={u.id}>{u.display_name}</option>)}
          <option value="unknown">Unknown usernames</option>
        </select>
        <select value={filter.result} onChange={(e) => setFilter((f) => ({ ...f, result: e.target.value }))} className={select} aria-label="Result">
          <option value="">Good and failed</option>
          <option value="ok">Good only</option>
          <option value="failed">Failed only</option>
        </select>
      </div>

      {!data ? (
        <p className="text-sm text-neutral-500">Loading…</p>
      ) : events.length === 0 ? (
        <p className="text-sm text-neutral-500">No sign-ins yet{filter.user || filter.result ? ' for this filter' : ''}.</p>
      ) : (
        <ul className="divide-y divide-white/5 rounded-md ring-1 ring-white/10">
          {events.map((e) => (
            <li key={e.id}>
              <button onClick={() => setOpen(open === e.id ? null : e.id)} className="flex w-full items-center gap-3 px-3 py-2.5 text-left text-sm hover:bg-white/[0.03]">
                <span className={`h-2 w-2 shrink-0 rounded-full ${e.success ? 'bg-emerald-400' : 'bg-red-400'}`} aria-label={e.success ? 'good' : 'failed'} />
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-x-1.5 text-neutral-100">
                    <span>{e.user ? e.user.name : <span className="text-neutral-500">unknown user</span>}</span>
                    <span className={e.success ? 'text-neutral-400' : 'text-red-300'}>
                      {e.success ? `signed in with ${METHODS[e.method] || e.method}` : REASONS[e.reason] || 'Failed'}
                    </span>
                  </div>
                  <div className="mt-0.5 flex flex-wrap gap-x-3 text-xs text-neutral-500">
                    <Place {...e} />
                    <span className="inline-flex items-center gap-1"><DeviceIcon type={e.device.type} size={12} /> {e.device.label}</span>
                  </div>
                </div>
                <span className="shrink-0 text-xs text-neutral-500" title={dateTime.format(toDate(e.at))}>{ago(e.at)}</span>
              </button>
              {open === e.id && (
                <dl className="grid grid-cols-[7rem_1fr] gap-x-3 gap-y-1 bg-black/20 px-3 py-2.5 pl-8 text-xs">
                  <dt className="text-neutral-500">Time</dt><dd className="text-neutral-300">{dateTime.format(toDate(e.at))}</dd>
                  <dt className="text-neutral-500">Method</dt><dd className="text-neutral-300">{METHODS[e.method] || e.method}</dd>
                  <dt className="text-neutral-500">IP address</dt><dd className="text-neutral-300">{e.ip}{e.local ? ' (home network)' : ''}</dd>
                  <dt className="text-neutral-500">Country (IP)</dt><dd className="text-neutral-300">{e.local ? 'n/a' : e.country ? `${countryName(e.country)} (${e.country})` : 'unknown'}</dd>
                  <dt className="text-neutral-500">Browser</dt><dd className="text-neutral-300">{[e.browser.tz, e.browser.lang].filter(Boolean).join(', ') || 'not reported'}</dd>
                  <dt className="text-neutral-500">User agent</dt><dd className="break-all text-neutral-400">{e.user_agent || 'none'}</dd>
                </dl>
              )}
            </li>
          ))}
        </ul>
      )}
      {data?.more && (
        <button onClick={more} className={`${ghost} mt-3`}>Show older</button>
      )}
      <Message msg={msg} />
      {data && (
        <p className="mt-4 border-t border-white/5 pt-3 text-xs text-neutral-500">
          {data.geoip ? (
            <>
              Countries from{' '}
              <a href="https://db-ip.com" target="_blank" rel="noreferrer" className="underline hover:text-neutral-300">IP Geolocation by DB-IP</a>
              , looked up on this server. Updated monthly by the sync worker.
            </>
          ) : (
            'Countries appear once the sync worker has loaded the DB-IP country table (it does this on its next run).'
          )}
        </p>
      )}
    </Section>
  );
}
