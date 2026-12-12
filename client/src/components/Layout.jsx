import { Link, NavLink, Outlet } from 'react-router';
import UserMenu from './UserMenu.jsx';
import NotificationBell from './NotificationBell.jsx';
import { useRef } from 'react';
import HeaderSearch from './HeaderSearch.jsx';
import { useHotkeys } from '../lib/useHotkeys.js';

const TABS = [
  { to: '/', label: 'Home', end: true },
  { to: '/movies', label: 'Movies' },
  { to: '/tv', label: 'TV' },
  { to: '/anime', label: 'Anime' },
  { to: '/asian', label: 'Asian' },
  { to: '/search', label: 'Search' },
];

function Tabs() {
  return TABS.map((t) => (
    <NavLink
      key={t.to}
      to={t.to}
      end={t.end}
      className={({ isActive }) =>
        `shrink-0 rounded-md px-2.5 py-1.5 transition-colors duration-150 ${isActive ? 'bg-white/[0.07] text-neutral-100' : 'hover:text-neutral-100'}`
      }
    >
      {t.label}
    </NavLink>
  ));
}

export default function Layout() {
  const searchRef = useRef(null);
  useHotkeys({ '/': () => searchRef.current?.focus() });

  return (
    <div className="flex min-h-screen flex-col">
      <header className="sticky top-0 z-30 border-b border-white/[0.06] bg-neutral-950/90 backdrop-blur">
        <div className="page relative flex h-16 items-center gap-6">
          <Link to="/" className="shrink-0">
            <img src="/logo.png" alt="Watchtower" className="h-6 w-auto sm:h-7" />
          </Link>
          <nav className="hidden gap-1 text-sm text-neutral-400 md:flex">
            <Tabs />
          </nav>
          <HeaderSearch ref={searchRef} />
          <div className="flex shrink-0 items-center gap-1">
            <NotificationBell />
            <UserMenu />
          </div>
        </div>
        <nav className="scrollbar-none flex gap-1 overflow-x-auto px-2 pb-2 text-sm text-neutral-400 md:hidden">
          <Tabs />
        </nav>
      </header>

      <main className="flex-1">
        <Outlet />
      </main>

      <footer className="border-t border-white/[0.06] py-8 text-xs leading-5 text-neutral-500">
        <div className="page flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
          <div>
            <p>Watchtower does not store any files on its server. All contents are provided by non-affiliated third parties.</p>
            <p>This product uses the TMDB API but is not endorsed or certified by TMDB. Anime data from AniList.</p>
          </div>
          <p className="shrink-0 tabular-nums text-neutral-600">v{__APP_VERSION__}</p>
        </div>
      </footer>
    </div>
  );
}
