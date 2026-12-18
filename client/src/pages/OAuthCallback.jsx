import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router';
import { LoaderCircle } from 'lucide-react';
import { api } from '../lib/api.js';

const NAMES = { anilist: 'AniList', trakt: 'Trakt', mal: 'MyAnimeList' };

/**
 * AniList/Trakt/MyAnimeList send the browser back here with ?code=&state= after the consent page.
 * We hand both to our server, which checks state and swaps the code for tokens.
 */
export default function OAuthCallback() {
  const { provider } = useParams();
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const [error, setError] = useState('');
  const sent = useRef(false); // a code works only once; StrictMode runs effects twice

  useEffect(() => {
    if (sent.current) return;
    sent.current = true;
    const code = params.get('code');
    const state = params.get('state');
    if (params.get('error') || !code) {
      setError(params.get('error_description') || params.get('error') || 'No code came back.');
      return;
    }
    api
      .syncCallback(provider, code, state || '')
      .then((r) => navigate(`/sync?connected=${encodeURIComponent(r.provider)}`, { replace: true }))
      .catch((e) => setError(e.message));
  }, [provider, params, navigate]);

  return (
    <div className="mx-auto max-w-md px-6 py-24 text-center">
      {error ? (
        <>
          <h1 className="text-xl font-semibold">Could not connect {NAMES[provider] ?? provider}</h1>
          <p className="mt-2 text-sm text-neutral-400">{error}</p>
          <Link to="/sync" className="mt-6 inline-block rounded-md bg-white px-4 py-2 text-sm font-semibold text-black hover:bg-neutral-200">
            Back to Sync
          </Link>
        </>
      ) : (
        <p className="inline-flex items-center gap-2 text-neutral-400">
          <LoaderCircle size={18} className="animate-spin" /> Connecting {NAMES[provider] ?? provider}…
        </p>
      )}
    </div>
  );
}
