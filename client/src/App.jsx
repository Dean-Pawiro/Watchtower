import { lazy, Suspense } from 'react';
import { useAuth } from './lib/auth.jsx';
import Login from './pages/Login.jsx';

// The signed-in app loads only after sign-in (see AppRoutes.jsx).
const AppRoutes = lazy(() => import('./AppRoutes.jsx'));

const loading = <div className="grid min-h-screen place-items-center text-neutral-500">Loading…</div>;

export default function App() {
  const { user } = useAuth();

  if (user === undefined) return loading;
  if (!user) return <Login />;

  return (
    <Suspense fallback={loading}>
      <AppRoutes />
    </Suspense>
  );
}
