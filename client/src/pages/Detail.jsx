import { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router';
import { Clapperboard, CloudOff, Play } from 'lucide-react';
import Meta, { AgeRating, Rating } from '../components/Meta.jsx';
import { api } from '../lib/api.js';
import { TYPE_LABELS } from '../lib/labels.js';
import LibraryControl from '../components/LibraryControl.jsx';
import EpisodeList from '../components/EpisodeList.jsx';
import MovieWatched from '../components/MovieWatched.jsx';
import PosterCard from '../components/PosterCard.jsx';
import RemindButton from '../components/RemindButton.jsx';
import TblShowtimes from '../components/TblShowtimes.jsx';

function Providers({ providers }) {
  if (!providers) return null;
  const groups = [
    ['Stream', providers.flatrate],
    ['Rent', providers.rent],
    ['Buy', providers.buy],
  ].filter(([, list]) => list?.length);
  if (!groups.length) return null;
  return (
    <section>
      <h3 className="mb-2 text-sm font-medium text-neutral-400">
        Where to watch <span className="font-normal text-neutral-500">({providers.region}, via JustWatch)</span>
      </h3>
      <div className="space-y-2">
        {groups.map(([label, list]) => (
          <div key={label} className="flex flex-wrap items-center gap-2">
            <span className="w-14 text-xs text-neutral-500">{label}</span>
            {list.map((p) => (
              <img key={p.name} src={p.logo} alt={p.name} title={p.name} className="h-8 w-8 rounded" />
            ))}
          </div>
        ))}
      </div>
    </section>
  );
}

export default function Detail() {
  const { type, id } = useParams();
  const [state, setState] = useState({ loading: true, error: '', data: null });

  useEffect(() => {
    const ctrl = new AbortController();
    setState({ loading: true, error: '', data: null });
    window.scrollTo(0, 0);
    api.media(type, id, { signal: ctrl.signal }).then(
      (data) => setState({ loading: false, error: '', data }),
      (err) => err.name !== 'AbortError' && setState({ loading: false, error: err.message, data: null }),
    );
    return () => ctrl.abort();
  }, [type, id]);

  if (state.loading) return <p className="p-8 text-neutral-500">Loading…</p>;
  if (state.error) return <p className="p-8 text-red-400">{state.error}</p>;

  const { media: m, library, progress, reminder } = state.data;
  const setReminder = (on) => setState((s) => ({ ...s, data: { ...s.data, reminder: on } }));
  const setLibrary = (lib) => setState((s) => ({ ...s, data: { ...s.data, library: lib } }));
  const setUserState = (u) => setState((s) => ({ ...s, data: { ...s.data, library: u.library, progress: u.progress } }));

  const facts = [
    TYPE_LABELS[m.type],
    m.format && m.type === 'anime' ? m.format.replace('_', ' ') : null,
    m.year,
    m.certification ? <AgeRating key="a" cert={m.certification} /> : null,
    m.runtime ? `${m.runtime} min` : null,
    <Rating key="r" value={m.rating} />,
    m.status,
  ];

  return (
    <div>
      <div className="relative">
        <div className="absolute inset-0 h-[70vh] overflow-hidden">
          {m.backdrop && <img src={m.backdrop} alt="" className="h-full w-full object-cover opacity-45" />}
          <div className="absolute inset-0 bg-gradient-to-t from-neutral-950 via-neutral-950/70 to-neutral-950/20" />
          <div className="absolute inset-0 bg-gradient-to-r from-neutral-950/90 to-transparent" />
        </div>

        <div className="page relative flex flex-col gap-8 pt-16 md:flex-row md:gap-12 md:pt-32">
          <div className="w-44 shrink-0 md:w-64">
            {m.poster && <img src={m.poster} alt="" className="w-full rounded-xl shadow-[0_24px_48px_rgba(0,0,0,0.5)] ring-1 ring-white/10" />}
          </div>
          <div className="max-w-3xl space-y-5">
            <div>
              <h1 className="font-display text-5xl leading-[1.02] md:text-7xl">{m.title}</h1>
              {m.original_title && m.original_title !== m.title && (
                <p className="mt-2 text-neutral-400">{m.original_title}</p>
              )}
            </div>
            <Meta className="text-sm text-neutral-300" items={facts} />
            {m.fallback === 'trakt' && (
              <p className="inline-flex items-center gap-2 rounded-md bg-amber-500/10 px-3 py-1.5 text-xs text-amber-200 ring-1 ring-amber-400/20">
                <CloudOff size={14} className="shrink-0" />
                TMDB can't be reached right now, so this page comes from Trakt. Cast, recommendations and where to watch are missing until it's back.
              </p>
            )}
            {m.genres.length > 0 && (
              <div className="flex flex-wrap gap-2">
                {m.genres.map((g) => (
                  <span key={g} className="rounded-md px-2 py-0.5 text-xs text-neutral-300 ring-1 ring-white/10">{g}</span>
                ))}
              </div>
            )}
            {m.tagline && <p className="font-display text-2xl font-light leading-tight text-neutral-300">{m.tagline}</p>}
            <p className="max-w-2xl whitespace-pre-line leading-relaxed text-neutral-300">{m.overview || 'No overview available.'}</p>
            {m.studios?.length > 0 && <p className="text-sm text-neutral-400">Studio: {m.studios.join(', ')}</p>}

            <div className="flex flex-wrap items-start gap-x-3 gap-y-7 pt-2">
              <Link
                to={`/watch/${m.type}/${m.type === 'anime' ? m.anilist_id : m.tmdb_id}`}
                className="inline-flex items-center gap-2 rounded-md bg-accent px-5 py-2 text-sm font-medium transition-[filter] duration-150 hover:brightness-110"
              >
                <Play size={16} className="fill-current" /> {progress.length ? 'Continue' : 'Play'}
              </Link>
              {m.type === 'movie' && <MovieWatched id={m.tmdb_id} progress={progress} onChange={setUserState} />}
              <LibraryControl type={m.type} id={m.type === 'anime' ? m.anilist_id : m.tmdb_id} library={library} onChange={setLibrary} />
              <RemindButton type={m.type} id={m.type === 'anime' ? m.anilist_id : m.tmdb_id} upcoming={m.upcoming} on={reminder} onChange={setReminder} />
              {m.trailer_youtube && (
                <a
                  href={`https://www.youtube.com/watch?v=${encodeURIComponent(m.trailer_youtube)}`}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="inline-flex items-center gap-2 rounded-md px-4 py-2 text-sm text-neutral-300 ring-1 ring-white/15 transition-[box-shadow,color] duration-150 hover:text-white hover:ring-white/40"
                >
                  <Clapperboard size={16} /> Trailer
                </a>
              )}
            </div>
          </div>
        </div>
      </div>

      <div className="page relative space-y-14 py-14">
        <TblShowtimes tbl={state.data.tbl} />
        <Providers providers={m.providers} />

        {m.links?.length > 0 && (
          <section>
            <h3 className="mb-2 text-sm font-medium text-neutral-400">Official streams</h3>
            <div className="flex flex-wrap gap-2">
              {m.links.map((l) => (
                <a key={l.url} href={l.url} target="_blank" rel="noopener noreferrer" className="rounded-md bg-white/10 px-3 py-1 text-sm transition-colors duration-150 hover:bg-white/20">
                  {l.site}
                </a>
              ))}
            </div>
          </section>
        )}

        {m.type !== 'movie' && (
          <section>
            <h2 className="mb-4 text-xl font-medium">Episodes</h2>
            <EpisodeList media={m} progress={progress} onChange={setUserState} />
          </section>
        )}

        {m.cast.length > 0 && (
          <section>
            <h2 className="mb-4 text-xl font-medium">{m.type === 'anime' ? 'Characters' : 'Cast'}</h2>
            <div className="scrollbar-none flex gap-4 overflow-x-auto pb-2">
              {m.cast.map((c, i) => (
                <div key={`${c.name}-${i}`} className="w-24 shrink-0 text-center">
                  <div className="mx-auto h-24 w-24 overflow-hidden rounded-full bg-neutral-800">
                    {c.photo && <img src={c.photo} alt="" loading="lazy" className="h-full w-full object-cover" />}
                  </div>
                  <div className="mt-2 text-sm leading-tight">{c.name}</div>
                  <div className="text-xs text-neutral-500">{c.role}</div>
                </div>
              ))}
            </div>
          </section>
        )}

        {m.recommendations.length > 0 && (
          <section>
            <h2 className="mb-4 text-xl font-medium">More like this</h2>
            <div className="grid grid-cols-2 gap-x-4 gap-y-6 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6">
              {m.recommendations.map((r) => (
                <PosterCard key={`${r.type}-${r.id}`} item={r} />
              ))}
            </div>
          </section>
        )}
      </div>
    </div>
  );
}
