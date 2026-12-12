import { useEffect, useRef, useState } from 'react';
import { NavLink, useLocation } from 'react-router';
import { BarChart3, CalendarDays, ChevronDown, History, ListVideo, RefreshCw, Settings, Users } from 'lucide-react';
import { useAuth } from '../lib/auth.jsx';
import Avatar from './Avatar.jsx';

const ITEMS = [
  { to: '/list', label: 'My list', icon: ListVideo },
  { to: '/history', label: 'History', icon: History },
  { to: '/calendar', label: 'Calendar', icon: CalendarDays },
  { to: '/stats', label: 'Stats', icon: BarChart3 },
  { to: '/settings', label: 'Settings', icon: Settings },
  { to: '/sync', label: 'Sync', icon: RefreshCw },
];

/** The name in the header opens My list, Settings, Sync and Switch profile (logs out to "Who's watching?"). */
export default function UserMenu() {
  const { user, logout } = useAuth();
  const [open, setOpen] = useState(false);
  const ref = useRef(null);
  const location = useLocation();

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

  return (
    <div ref={ref} className="relative">
      <button
        onClick={() => setOpen((o) => !o)}
        aria-haspopup="menu"
        aria-expanded={open}
        className="inline-flex items-center gap-1.5 rounded-md px-2 py-1.5 text-sm text-neutral-300 hover:bg-white/5 hover:text-white"
      >
        <Avatar avatar={user.avatar} name={user.display_name} id={user.id} className="h-7 w-7" rounded="rounded" text="text-sm" />
        <span className="hidden max-w-32 truncate md:inline">{user.display_name}</span>
        <ChevronDown size={14} className={`transition-transform duration-150 ${open ? 'rotate-180' : ''}`} />
      </button>

      {open && (
        <div role="menu" className="absolute right-0 mt-2 w-52 overflow-hidden rounded-md bg-neutral-900 py-1 text-sm shadow-xl ring-1 ring-white/10">
          <div className="border-b border-white/5 px-3 py-2 text-xs text-neutral-500">
            Signed in as <span className="text-neutral-300">{user.username}</span>
          </div>
          {ITEMS.map(({ to, label, icon: Icon }) => (
            <NavLink
              key={to}
              to={to}
              role="menuitem"
              className={({ isActive }) =>
                `flex items-center gap-2.5 px-3 py-2 hover:bg-white/5 ${isActive ? 'text-white' : 'text-neutral-300'}`
              }
            >
              <Icon size={16} /> {label}
            </NavLink>
          ))}
          <button
            role="menuitem"
            onClick={logout}
            className="flex w-full items-center gap-2.5 border-t border-white/5 px-3 py-2 text-left text-neutral-300 hover:bg-white/5"
          >
            <Users size={16} /> Switch profile
          </button>
        </div>
      )}
    </div>
  );
}
