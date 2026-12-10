import { Component, lazy, Suspense } from 'react';
import { useAuth } from './lib/auth.jsx';
import Login from './pages/Login.jsx';

// The signed-in app loads only after sign-in (see AppRoutes.jsx).
const AppRoutes = lazy(() => import('./AppRoutes.jsx'));

const loading = <div className="grid min-h-screen place-items-center text-neutral-500">Loading…</div>;

/** Shows a message instead of a black page when the app can't load or crashes. */
class LoadError extends Component {
  state = { error: null };

  static getDerivedStateFromError(error) {
    return { error };
  }

  render() {
    if (!this.state.error) return this.props.children;
    return (
      <div className="grid min-h-screen place-items-center px-6 text-center">
        <div className="max-w-md space-y-3">
          <p className="text-lg text-neutral-100">Watchtower couldn't load.</p>
          <p className="text-sm text-neutral-400">
            Reload the page. If this keeps happening, allow cookies for this site and turn off ad or privacy
            blockers for it.
          </p>
          <p className="break-words text-xs text-neutral-600">{String(this.state.error?.message || this.state.error)}</p>
          <button
            onClick={() => window.location.reload()}
            className="rounded-md bg-white px-4 py-2 text-sm font-medium text-neutral-950 hover:bg-neutral-200"
          >
            Reload
          </button>
        </div>
      </div>
    );
  }
}

export default function App() {
  const { user } = useAuth();

  if (user === undefined) return loading;
  if (!user) return <Login />;

  return (
    <LoadError>
      <Suspense fallback={loading}>
        <AppRoutes />
      </Suspense>
    </LoadError>
  );
}
