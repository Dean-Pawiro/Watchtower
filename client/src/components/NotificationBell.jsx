import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useLocation, useNavigate } from 'react-router';
import { Bell, BellRing } from 'lucide-react';
import { api } from '../lib/api.js';
import { releaseLabel } from './RemindButton.jsx';

const POLL_MS = 10 * 60 * 1000;
const NOTIFIED_KEY = 'wt.notified'; // keys this device already showed a system notification for
const SYSTEM_KEY = 'wt.notify'; // 'on' when system notifications are switched on here

const epLabel = (n) => (n.type === 'anime' ? `Episode ${n.episode}` : `S${n.season} E${n.episode}`);
const isRelease = (n) => n.kind === 'release';
// a reminder's title came out: "Out now", "Season 3 is out"
const outLabel = (n) =>
  n.release_kind === 'season' ? `Season ${n.season} is out` : n.release_kind === 'digital' ? 'Out to stream now' : 'Out now';
const itemLabel = (n) => (isRelease(n) ? outLabel(n) : epLabel(n));
const itemLink = (n) => (isRelease(n) ? `/title/${n.type}/${n.id}` : `/watch/${n.type}/${n.id}/${n.season}/${n.episode}`);

function ago(iso) {
  const days = Math.floor((Date.now() - new Date(iso).getTime()) / 86400000);
  return days <= 0 ? 'today' : days === 1 ? 'yesterday' : `${days} days ago`;
}

// System notifications need a secure page (https or localhost), so not over plain
// http on the LAN. The bell works everywhere.
const systemAvailable = () => typeof window !== 'undefined' && 'Notification' in window && window.isSecureContext;

function readNotified() {
  try {
    return new Set(JSON.parse(localStorage.getItem(NOTIFIED_KEY) || '[]'));
  } catch {
    return new Set();
  }
}

/**
 * Bell in the header: new episodes of the shows you're watching, and titles you
 * asked to be reminded of once they're out ("Coming up" lists those). Checks every
 * 10 minutes and when the tab comes back; opening it marks them read. Can also
 * pop up a system notification while Watchtower is open in a tab.
 */
export default function NotificationBell() {
  const [data, setData] = useState({ items: [], waiting: [], unread: 0 });
  const [open, setOpen] = useState(false);
  const [system, setSystem] = useState(
    () => systemAvailable() && localStorage.getItem(SYSTEM_KEY) === 'on' && Notification.permission === 'granted',
  );
  const ref = useRef(null);
  const location = useLocation();
  const navigate = useNavigate();

  const notifySystem = useCallback(
    (items) => {
      if (!system) return;
      const done = readNotified();
      for (const n of items) {
        if (done.has(n.key)) continue;
        done.add(n.key);
        const note = isRelease(n)
          ? new Notification(`${outLabel(n)}: ${n.title}`, {
              body: 'The title you asked to hear about is out',
              icon: n.poster || '/logo.png',
              tag: n.key,
            })
          : new Notification(`New episode: ${n.title}`, {
              body: `${epLabel(n)} is out`,
              icon: n.poster || '/logo.png',
              tag: n.key,
            });
        note.onclick = () => {
          window.focus();
          navigate(itemLink(n));
          note.close();
        };
      }
      localStorage.setItem(NOTIFIED_KEY, JSON.stringify([...done].slice(-200)));
    },
    [system, navigate],
  );

  const load = useCallback(() => {
    api.notifications().then(
      (d) => {
        setData(d);
        notifySystem(d.items.filter((n) => n.unread));
      },
      () => {},
    );
  }, [notifySystem]);

  useEffect(() => {
    load();
    const t = setInterval(load, POLL_MS);
    const onVisible = () => document.visibilityState === 'visible' && load();
    document.addEventListener('visibilitychange', onVisible);
    return () => {
      clearInterval(t);
      document.removeEventListener('visibilitychange', onVisible);
    };
  }, [load]);

  useEffect(() => setOpen(false), [location.pathname]);

  useEffect(() => {
    if (!open) return undefined;
    const onClick = (e) => !ref.current?.contains(e.target) && setOpen(false);
    const onKey = (e) => e.key === 'Escape' && setOpen(false);
    document.addEventListener('mousedown', onClick);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onClick);
      document.removeEventListener('keydown', onKey);
    };
  }, [open]);

  const toggle = () => {
    const next = !open;
    setOpen(next);
    if (next && data.unread > 0) {
      api.notificationsSeen().catch(() => {});
      // keep the dots on this list while it's open; the badge goes away
      setData((d) => ({ ...d, unread: 0 }));
    }
  };

  const enableSystem = async () => {
    if (!systemAvailable()) return;
    const p = await Notification.requestPermission();
    if (p !== 'granted') return;
    // don't pop up everything that's already listed
    localStorage.setItem(NOTIFIED_KEY, JSON.stringify(data.items.map((n) => n.key)));
    localStorage.setItem(SYSTEM_KEY, 'on');
    setSystem(true);
  };
  const disableSystem = () => {
    localStorage.setItem(SYSTEM_KEY, 'off');
    setSystem(false);
  };

  const Icon = data.unread > 0 ? BellRing : Bell;

  return (
    <div ref={ref} className="relative">
      <button
        onClick={toggle}
        aria-label={data.unread ? `Notifications, ${data.unread} new` : 'Notifications'}
        aria-haspopup="menu"
        aria-expanded={open}
        className="relative rounded-md p-1.5 text-neutral-300 hover:bg-white/5 hover:text-white"
      >
        <Icon size={18} />
        {data.unread > 0 && (
          <span className="absolute -right-0.5 -top-0.5 grid h-4 min-w-4 place-items-center rounded-full bg-accent px-1 text-[10px] font-bold text-white">
            {data.unread > 9 ? '9+' : data.unread}
          </span>
        )}
      </button>

      {open && (
        <div
          role="menu"
          className="absolute right-0 mt-2 w-80 max-w-[calc(100vw-2rem)] overflow-hidden rounded-md bg-neutral-900 text-sm shadow-xl ring-1 ring-white/10"
        >
          <div className="border-b border-white/5 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">
            New episodes and releases
          </div>
          <div className="max-h-[28rem] overflow-y-auto">
            {data.items.length === 0 ? (
              <p className="px-3 py-6 text-center text-neutral-500">
                Nothing new. Episodes of shows you're watching show up here when they air, and titles you asked to be notified about once
                they're out.
              </p>
            ) : (
              <ul>
                {data.items.map((n) => (
                  <li key={n.key}>
                    <Link to={itemLink(n)} role="menuitem" className="flex items-center gap-3 px-3 py-2 hover:bg-white/5">
                      {n.poster ? (
                        <img src={n.poster} alt="" className="h-14 w-10 shrink-0 rounded object-cover" />
                      ) : (
                        <span className="h-14 w-10 shrink-0 rounded bg-white/5" />
                      )}
                      <span className="min-w-0 flex-1">
                        <span className="block truncate font-medium text-white">{n.title}</span>
                        <span className="block text-xs text-neutral-400">
                          {itemLabel(n)} · {ago(n.air_at)}
                        </span>
                      </span>
                      {n.unread && <span className="h-2 w-2 shrink-0 rounded-full bg-accent" aria-label="new" />}
                    </Link>
                  </li>
                ))}
              </ul>
            )}
            {data.waiting?.length > 0 && (
              <>
                <div className="border-y border-white/5 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">
                  Coming up
                </div>
                <ul>
                  {data.waiting.map((w) => (
                    <li key={`${w.type}:${w.id}`}>
                      <Link to={`/title/${w.type}/${w.id}`} role="menuitem" className="flex items-center gap-3 px-3 py-2 hover:bg-white/5">
                        {w.poster ? (
                          <img src={w.poster} alt="" className="h-10 w-7 shrink-0 rounded object-cover" />
                        ) : (
                          <span className="h-10 w-7 shrink-0 rounded bg-white/5" />
                        )}
                        <span className="min-w-0 flex-1">
                          <span className="block truncate text-neutral-200">{w.title}</span>
                          <span className="block text-xs text-neutral-500">{releaseLabel(w)}</span>
                        </span>
                      </Link>
                    </li>
                  ))}
                </ul>
              </>
            )}
          </div>
          <div className="flex items-center justify-between gap-2 border-t border-white/5 px-3 py-2 text-xs text-neutral-500">
            {!systemAvailable() ? (
              <span>Pop-up alerts need https or this PC's own address.</span>
            ) : system ? (
              <>
                <span>Pop-up alerts are on while Watchtower is open.</span>
                <button onClick={disableSystem} className="shrink-0 text-neutral-300 hover:text-white">
                  Turn off
                </button>
              </>
            ) : (
              <>
                <span>Get a pop-up when an episode or reminder comes out.</span>
                <button onClick={enableSystem} className="shrink-0 text-neutral-300 hover:text-white">
                  Turn on
                </button>
              </>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
