import { Route, Routes } from 'react-router';
import { useAuth } from './lib/auth.jsx';
import Layout from './components/Layout.jsx';
import Login from './pages/Login.jsx';
import UsersAdmin from './pages/UsersAdmin.jsx';
import Search from './pages/Search.jsx';
import Detail from './pages/Detail.jsx';
import Home from './pages/Home.jsx';
import Browse from './pages/Browse.jsx';
import Watch from './pages/Watch.jsx';
import Sync from './pages/Sync.jsx';
import Settings from './pages/Settings.jsx';
import MyList from './pages/MyList.jsx';
import Calendar from './pages/Calendar.jsx';
import Stats from './pages/Stats.jsx';
import History from './pages/History.jsx';
import OAuthCallback from './pages/OAuthCallback.jsx';

export default function App() {
  const { user } = useAuth();

  if (user === undefined) {
    return <div className="grid min-h-screen place-items-center text-neutral-500">Loading…</div>;
  }
  if (!user) return <Login />;

  return (
    <Routes>
      <Route element={<Layout />}>
        <Route index element={<Home />} />
        <Route path="movies" element={<Home key="movie" type="movie" />} />
        <Route path="tv" element={<Home key="tv" type="tv" />} />
        <Route path="anime" element={<Home key="anime" type="anime" />} />
        <Route path="asian" element={<Home key="asian" type="asian" />} />
        <Route path="asian/browse" element={<Browse key="asian" source="asian" />} />
        <Route path="asian/vivamax" element={<Browse key="vivamax" source="vivamax" />} />
        <Route path="search" element={<Search />} />
        <Route path="title/:type/:id" element={<Detail />} />
        <Route path="watch/:type/:id" element={<Watch />} />
        <Route path="watch/:type/:id/:season/:episode" element={<Watch />} />
        <Route path="sync" element={<Sync />} />
        <Route path="settings" element={<Settings />} />
        <Route path="settings/users" element={<UsersAdmin />} />
        <Route path="list" element={<MyList />} />
        <Route path="calendar" element={<Calendar />} />
        <Route path="stats" element={<Stats />} />
        <Route path="history" element={<History />} />
        <Route path="auth/:provider/callback" element={<OAuthCallback />} />
        <Route path="*" element={<p className="p-8 text-neutral-400">Page not found.</p>} />
      </Route>
    </Routes>
  );
}
