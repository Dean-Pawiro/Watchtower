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
      className={({ isActive }) => `shrink-0 ${isActive ? 'font-semibold text-white' : 'hover:text-white'}`}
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
      <header className="sticky top-0 z-30 border-b border-white/5 bg-neutral-950/85 backdrop-blur">
        <div className="relative mx-auto flex max-w-7xl items-center gap-6 px-4 py-3 sm:px-6">
          <Link to="/" className="shrink-0">
            <img src="/logo.png" alt="Watchtower" className="h-7 w-auto sm:h-8" />
          </Link>
          <nav className="hidden gap-5 text-sm text-neutral-400 md:flex">
            <Tabs />
          </nav>
          <HeaderSearch ref={searchRef} />
          <div className="flex shrink-0 items-center gap-1">
            <NotificationBell />
            <UserMenu />
          </div>
        </div>
        <nav className="scrollbar-none flex gap-5 overflow-x-auto px-4 pb-2.5 text-sm text-neutral-400 md:hidden">
          <Tabs />
        </nav>
      </header>

      <main className="flex-1">
        <Outlet />
      </main>

      <footer className="space-y-1.5 border-t border-white/5 px-6 py-6 text-center text-xs text-neutral-500">
        <p>Watchtower does not store any files on its server. All contents are provided by non-affiliated third parties.</p>
        <p>This product uses the TMDB API but is not endorsed or certified by TMDB. Anime data from AniList.</p>
        <p className="text-neutral-600">Watchtower v{__APP_VERSION__}</p>
      </footer>
    </div>
  );
}
