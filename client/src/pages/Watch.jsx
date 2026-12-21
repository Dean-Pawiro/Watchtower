import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useLocation, useNavigate, useParams } from 'react-router';
import { ArrowLeft, ArrowRight, ChevronDown, AudioLines, Check, ListVideo, ChevronLeft, ChevronRight, Info, Captions, Keyboard, Maximize, RotateCcw, SkipForward, X } from 'lucide-react';
import { canFullscreen, exitFullscreen, fullscreenElement, onFullscreenChange, requestFullscreen } from '../lib/fullscreen.js';
import { api } from '../lib/api.js';
import { useTracking } from '../lib/useTracking.js';
import { creditsSkip, creditsStart } from '../lib/credits.js';
import { playersFor, playerById, fallbackPlayer } from '../players/index.js';
import NextUpCard from '../components/NextUpCard.jsx';
import { SubtitleOverlay, SubtitlePanel, useOwnSubtitles } from '../components/Subtitles.jsx';
import { createPlaybackClock } from '../lib/subtitles.js';
import { useHotkeys } from '../lib/useHotkeys.js';
import EpisodePanel, { AnimeSeasons } from '../components/EpisodePanel.jsx';
import { MediaInfo, EpisodeInfo, Related, MoreLikeThis } from '../components/WatchInfo.jsx';

const epLabel = (type, s, e) => (type === 'tv' ? `S${s} · E${e}` : type === 'anime' ? `Episode ${e}` : '');

// Auto-next starts its 10 s countdown when the closing credits start (Dean, 18 Dec 2026), or
// this long before the end when that isn't known (Dean, 10 Dec 2026).
const NEXT_LEAD_SEC = 10;
const NO_SKIPS = [];

/** An on/off switch in the controls row. */
function Toggle({ icon: Icon, label, on, onToggle, title }) {
  return (
    <button onClick={onToggle} role="switch" aria-checked={on} title={title} className="inline-flex items-center gap-1.5 text-neutral-400 hover:text-white">
      <Icon size={14} /> {label}
      <span className={`relative h-4 w-7 rounded-full transition-colors duration-150 ${on ? 'bg-accent' : 'bg-white/20'}`}>
        <span className={`absolute top-0.5 h-3 w-3 left-0.5 rounded-full bg-white transition-transform duration-150 ease-out ${on ? 'translate-x-3' : ''}`} />
      </span>
    </button>
  );
}

export default function Watch() {
  const { type, id, season, episode } = useParams();
  const navigate = useNavigate();
  const location = useLocation();
  // Opened by auto-play or the Next button: start the player right away
  const autoStart = location.state?.autoplay === true;
  const [state, setState] = useState({ loading: true, error: '', data: null });
  // Source choice per title: 'auto' (try players in order) or a player id, kept in
  // localStorage. Auto also remembers which player last played this title.
  const titleKey = `${type}:${id}`;
  const [choice, setChoice] = useState('auto');
  const [autoIndex, setAutoIndex] = useState(0);
  const [notice, setNotice] = useState('');
  const [moved, setMoved] = useState(false); // the position changed: something is playing
  const [stuckHint, setStuckHint] = useState(false);
  const [next, setNext] = useState(null); // { season, episode } once watched
  const [ended, setEnded] = useState(false); // the episode reached its end
  const [nearEnd, setNearEnd] = useState(false); // in the credits, or within NEXT_LEAD_SEC of the end: auto-next counts down
  const [nextDismissed, setNextDismissed] = useState(false);
  const [autoNext, setAutoNext] = useState(() => localStorage.getItem('wt.autoplay') !== 'off');
  // Skip the intro / recap / end credits without pressing the button (off until switched on)
  const [autoSkip, setAutoSkip] = useState(() => ({
    intro: localStorage.getItem('wt.autoskip.intro') === 'on',
    recap: localStorage.getItem('wt.autoskip.recap') === 'on',
    outro: localStorage.getItem('wt.autoskip.outro') === 'on',
  }));
  const [watchedNow, setWatchedNow] = useState(false);
  const [position, setPosition] = useState(0); // seconds, from the player's timeupdate
  const [duration, setDuration] = useState(0); // the episode's length, once the player reports it
  const [jumpTo, setJumpTo] = useState(null); // a skip reloads the player at this second
  const seekedTo = useRef(0); // the furthest skip done without a reload (players with seek())
  const [jumps, setJumps] = useState(0); // skips so far: skipping to the same second again still reloads
  const [filled, setFilled] = useState(false);
  const [editSubs, setEditSubs] = useState(false);
  const clock = useRef(null);
  clock.current ??= createPlaybackClock(); // the player's position between its reports
  const [restarts, setRestarts] = useState(0); // "Start over" presses on this episode
  // Anime audio per title: 'sub' (default) or 'dub'; dub limits the sources to players that have it
  const [audio, setAudio] = useState('sub');
  const frameBox = useRef(null);
  const frameRef = useRef(null);
  const loadedTitle = useRef(null); // `${type}/${id}` of the data on screen
  const countedBeforeEnd = useRef(false); // the auto-next countdown was running before the end

  const ep = season !== undefined ? { season, episode } : null;

  useEffect(() => {
    const ctrl = new AbortController();
    // Another episode of the same title keeps the page (and the player box) on screen
    // while it loads, so fullscreen survives auto-next.
    const sameTitle = loadedTitle.current === `${type}/${id}`;
    setState((s) => ({ loading: true, error: '', data: sameTitle ? s.data : null }));
    setNext(null);
    setEnded(false);
    setNearEnd(false);
    countedBeforeEnd.current = false;
    setNextDismissed(false);
    setWatchedNow(false);
    setPosition(0);
    setDuration(0);
    seekedTo.current = 0;
    setJumpTo(null);
    setRestarts(0);
    api.watch(type, id, ep, { signal: ctrl.signal }).then(
      (data) => {
        loadedTitle.current = `${type}/${id}`;
        setState({ loading: false, error: '', data });
      },
      (err) => err.name !== 'AbortError' && setState({ loading: false, error: err.message, data: null }),
    );
    return () => ctrl.abort();
  }, [type, id, season, episode]); // eslint-disable-line react-hooks/exhaustive-deps

  const data = state.data;
  const media = data?.media;
  const target = data?.target;
  // Watchtower's own subtitles (over the player); while on, the player's own stay off
  const subs = useOwnSubtitles({ type, id, season: target?.season, episode: target?.episode, titleKey });
  const startAt = restarts ? 0 : target?.start_at || 0;

  useEffect(() => {
    setAudio(localStorage.getItem(`wt.audio.${titleKey}`) === 'dub' ? 'dub' : 'sub');
  }, [titleKey]);
  const dub = media?.type === 'anime' && audio === 'dub';

  const candidates = useMemo(() => (media ? playersFor(media).filter((p) => !dub || p.dub) : []), [media, dub]);

  // The source that last played this title for this user (saved on the server, so it
  // follows you across devices). Auto starts there, then follows the usual order.
  const rememberedSource = useRef(null);
  const rememberedFrom = useRef(null);
  if (rememberedFrom.current !== data) {
    rememberedFrom.current = data;
    rememberedSource.current = data?.source_id ?? null;
  }
  const rememberSource = useCallback(
    (sourceId) => {
      if (!sourceId || sourceId === rememberedSource.current) return;
      rememberedSource.current = sourceId;
      api.rememberSource(type, id, sourceId).catch(() => {});
    },
    [type, id],
  );

  // New title: restore its saved choice, and start Auto at the player that worked last time
  useEffect(() => {
    if (!candidates.length) return;
    setChoice(localStorage.getItem(`wt.player.${titleKey}`) || 'auto');
    const ok = rememberedSource.current;
    setAutoIndex(Math.max(0, candidates.findIndex((p) => p.id === ok)));
    setNotice('');
  }, [titleKey, candidates]);

  const player = useMemo(() => {
    if (!media) return null;
    if (choice === 'external') return fallbackPlayer;
    if (choice !== 'auto') {
      const p = playerById(choice);
      if (p?.supports(media) && candidates.includes(p)) return p;
    }
    return candidates[autoIndex] || candidates[0] || fallbackPlayer;
  }, [media, choice, candidates, autoIndex]);

  // Not playing after a while? Offer the next player. Detecting a stuck player
  // automatically needs the browser to report taps into the frame, which phones
  // often don't, so this button is the dependable way out.
  const nextCandidate = candidates[candidates.indexOf(player) + 1] || null;
  const tryNext = () => {
    if (!nextCandidate) return;
    setNotice('');
    if (choice === 'auto') setAutoIndex(candidates.indexOf(nextCandidate));
    else pickSource(nextCandidate.id);
  };

  const pickSource = (value) => {
    setNotice('');
    setJumpTo(null);
    if (value === 'auto' || value === 'external') localStorage.removeItem(`wt.player.${titleKey}`);
    else {
      localStorage.setItem(`wt.player.${titleKey}`, value);
      rememberSource(value); // picking a source counts as remembering it
    }
    if (value === 'auto') setAutoIndex(0);
    setChoice(value);
  };
  const source = useMemo(
    () =>
      player && target
        ? player.getSource({
            media,
            // TMDB's numbering for the players (differs for shows with an episode group)
            season: data.play?.season ?? target.season,
            episode: data.play?.episode ?? target.episode,
            startAt: jumpTo ?? startAt,
            autoplay: jumpTo !== null || autoStart || restarts > 0,
            audio: dub ? 'dub' : 'sub',
            // English subtitles for titles that aren't in English (not for a dub)
            subtitles: !subs.on && !dub && media.original_language && media.original_language !== 'en' ? 'en' : null,
          })
        : null,
    // subs.on is left out on purpose: switching it must not reload a playing player;
    // the player's own subtitles follow it from the next load
    [player, media, target, data?.play, jumpTo, autoStart, startAt, restarts, dub],
  );
  useEffect(() => {
    setStuckHint(false);
    if (!source?.src || source.kind !== 'iframe') return undefined;
    const t = setTimeout(() => setStuckHint(true), 12000);
    return () => clearTimeout(t);
  }, [source?.src, source?.kind]);

  const setUserState = useCallback(
    (u) => setState((st) => (st.data ? { ...st, data: { ...st.data, state: { ...st.data.state, ...u } } } : st)),
    [],
  );

  const route = `${type}/${id}/${season}/${episode}`;
  const routeRef = useRef(route);
  routeRef.current = route;
  const onWatched = useCallback((r) => {
    if (routeRef.current !== route) return; // already on the next episode: this answer is about the last one
    setWatchedNow(true);
    if (r.progress || r.library) setUserState({ ...(r.progress && { progress: r.progress }), ...(r.library !== undefined && { library: r.library }) });
    if (r.next) setNext(r.next);
  }, [setUserState, route]);

  const trackTarget = useMemo(() => (target && restarts ? { ...target, start_at: 0, restart: restarts } : target), [target, restarts]);

  // Community skip times: AniSkip for anime, TheIntroDB for TV
  const skips = data?.skip || NO_SKIPS;
  const skipsRef = useRef(skips); // for the player listener, which must not restart when they load
  skipsRef.current = skips;

  const markWatched = useTracking({ player, media, target: trackTarget, threshold: data?.threshold ?? 0.9, onWatched });
  // The credits can start before the watched threshold, and auto-next leaves there
  useEffect(() => {
    if (nearEnd) markWatched();
  }, [nearEnd, markWatched]);

  // Our own copy of the position (skip buttons); remembers a
  // player that really plays; on a player error, Auto moves to the next one.
  useEffect(() => {
    if (!player?.tracksProgress) return undefined;
    let remembered = false;
    let first = null; // a player's first report can be stored history, not playback
    let leadTimer = null; // some players report every 10 s: time the countdown in between
    const clearLead = () => { clearTimeout(leadTimer); leadTimer = null; };
    setMoved(false);
    clock.current.reset();
    const stop = player.listen({
      onProgress: (pos, dur) => {
        setPosition(pos);
        if (dur > 0) setDuration(dur);
        clock.current.report(pos);
        // not every player sends "ended"; the last 2 s count as the end too
        if (dur > 0 && pos >= dur - 2) setEnded(true);
        if (first === null) first = pos;
        else if (pos !== first) setMoved(true);
        const credits = pos !== first ? creditsStart(skipsRef.current, dur) : null;
        const lead = Math.min(dur - NEXT_LEAD_SEC, credits ?? Infinity);
        setNearEnd(dur > 0 && pos >= lead);
        clearLead();
        const untilLead = lead - pos;
        if (dur > 0 && untilLead > 0 && untilLead <= 15) leadTimer = setTimeout(() => setNearEnd(true), untilLead * 1000);
        if (pos > 1 && !remembered) {
          remembered = true;
          rememberSource(player.id);
        }
      },
      onEnded: () => setEnded(true),
      // players that hand fullscreen to the page: fullscreen our box, inside their click
      onFullscreen: (on) => {
        if (!canFullscreen()) setFilled(on);
        else if (on && !fullscreenElement()) requestFullscreen(frameBox.current);
        else if (!on && fullscreenElement()) exitFullscreen();
      },
      onError: (reason) => {
        clock.current.reset();
        const i = candidates.indexOf(player);
        const nextPlayer = choice === 'auto' && i >= 0 ? candidates[i + 1] : null;
        if (nextPlayer) {
          setNotice(`${player.name} couldn't play this (${reason}). Switched to ${nextPlayer.name}.`);
          setAutoIndex(i + 1);
        } else {
          setNotice(`${player.name} couldn't play this (${reason}). Try another source.`);
        }
      },
      onPlay: () => clock.current.play(),
      onPause: () => {
        clearLead();
        clock.current.pause();
      },
    });
    return () => {
      clearLead();
      stop();
    };
  }, [player, candidates, choice, titleKey, rememberSource]);

  // Credits that run to the end have no end to skip to: the Up next card covers those
  const activeSkip = media?.type !== 'movie' && player?.resumes !== false ? skips.find((s) => s.end !== null && position >= s.start && position < s.end - 1) : null;
  // Players that can jump on a message move there; the rest reload at that second
  const doSkip = useCallback((s) => {
    setPosition(s.end);
    clock.current.seek(s.end);
    if (player?.seek?.(s.end)) {
      seekedTo.current = Math.max(seekedTo.current, s.end);
      return;
    }
    setJumpTo(s.end);
    setJumps((n) => n + 1);
  }, [player]);

  // Auto-skip. Only while the position really moves forward, and only for a part
  // that ends after the spot this player was started at: so it never throws away a resume
  // position, and rewinding into a skipped intro plays it (the button is still there).
  // End credits: to the scene after them, or, when they run to the end, the next episode now.
  const lastPosition = useRef(0);
  const leftAt = useRef(null); // the episode auto-skip already left, so it navigates once
  useEffect(() => {
    const step = position - lastPosition.current;
    lastPosition.current = position;
    const playing = step > 0 && step < 15; // some players report every 10 s
    const from = Math.max(jumpTo ?? startAt, seekedTo.current);
    if (state.loading || !playing) return;
    const credits = autoSkip.outro && media?.type !== 'movie' && player?.resumes !== false ? creditsSkip(skips, duration) : null;
    if (credits && credits.start > from && position >= credits.start && position < (credits.to ?? duration) - 2) {
      if (credits.to !== null) return doSkip({ end: credits.to });
      const n = next || target?.next;
      const here = `${type}/${id}/${season}/${episode}`;
      if (!n || nextDismissed || leftAt.current === here) return;
      leftAt.current = here;
      markWatched();
      return goTo(n);
    }
    const wanted = (s) => s.kind !== 'outro' && autoSkip[s.kind] && s.end > from;
    if (!activeSkip || !wanted(activeSkip)) return;
    // A recap running straight into the intro (or the reverse) is one jump, not two reloads
    let { end } = activeSkip;
    for (let s; (s = skips.find((x) => wanted(x) && x.start <= end + 2 && x.end > end)); ) end = s.end;
    doSkip({ ...activeSkip, end });
  }, [position]); // eslint-disable-line react-hooks/exhaustive-deps

  // Embedded players can't be sandboxed, and their ads may try to redirect the
  // whole tab. Ask before the page unloads while a player frame is showing.
  // In-app navigation (React Router) is not affected.
  useEffect(() => {
    if (source?.kind !== 'iframe') return undefined;
    const guard = (e) => {
      e.preventDefault();
      e.returnValue = '';
    };
    window.addEventListener('beforeunload', guard);
    return () => window.removeEventListener('beforeunload', guard);
  }, [source?.kind]);

  const goTo = useCallback(
    (n) => navigate(`/watch/${type}/${id}/${n.season}/${n.episode}`, { state: { autoplay: true } }),
    [navigate, type, id],
  );

  // Fullscreen is our player box, not the player's own frame: the frame is replaced
  // for every episode, which would drop out of fullscreen. When the player's own
  // fullscreen button is used, the box takes over (the click inside the frame
  // counts as a user action for this page too, in Chrome and Edge).
  // iPhone Safari can't fullscreen page elements: there the box fills the window
  // instead (also kept across episodes), and a player's own button still gives the
  // phone's real video fullscreen.
  const toggleFullscreen = useCallback(() => {
    if (!canFullscreen()) setFilled((v) => !v);
    else if (fullscreenElement()) exitFullscreen();
    else requestFullscreen(frameBox.current);
  }, []);
  useEffect(
    () =>
      onFullscreenChange(() => {
        const fs = fullscreenElement();
        // Chrome may refuse this (the frame's own request used up the click); the
        // frame then stays fullscreen until the next episode replaces it
        if (fs && fs === frameRef.current && frameBox.current) requestFullscreen(frameBox.current);
      }),
    [],
  );
  useEffect(() => {
    if (!filled) return undefined;
    const onKey = (e) => e.key === 'Escape' && setFilled(false);
    const overflow = document.documentElement.style.overflow;
    document.documentElement.style.overflow = 'hidden';
    window.addEventListener('keydown', onKey);
    return () => {
      document.documentElement.style.overflow = overflow;
      window.removeEventListener('keydown', onKey);
    };
  }, [filled]);

  const upNextRef = target?.next;
  useHotkeys(
    {
      f: toggleFullscreen,
      n: () => (upNextRef ? goTo(upNextRef) : false),
      s: () => (activeSkip ? doSkip(activeSkip) : false),
    },
    source?.kind === 'iframe',
  );

  // The countdown started before the end and the episode has now ended: go now. Some
  // players jump to the next episode inside their own frame at the end, so
  // waiting out the rest of the countdown would let that run first.
  useEffect(() => {
    if (!ended || !countedBeforeEnd.current || !autoNext || nextDismissed) return;
    const n = next || target?.next;
    if (n && media?.type !== 'movie') goTo(n);
  }, [ended]); // eslint-disable-line react-hooks/exhaustive-deps

  if (state.loading && !state.data) return <div className="grid min-h-[70vh] place-items-center text-neutral-500">Loading…</div>;
  if (state.error) return <p className="p-8 text-red-400">{state.error}</p>;

  const title = media.title;
  const mediaId = media.type === 'anime' ? media.anilist_id : media.tmdb_id;
  const detailHref = `/title/${media.type}/${mediaId}`;
  const upNext = target.next;
  const series = media.type !== 'movie';
  const prev = series && target.episode > 1 ? { season: target.season, episode: target.episode - 1 } : null;
  const userState = data.state || { library: null, progress: [] };
  const watched = watchedNow || target.watched;
  // Up-next card: offered once the episode counts as watched (90%), counts down
  // to the next episode only when it has really ended and auto-play is on.
  const nextEp = series ? next || target.next : null;
  const nextUp = nextEp && !nextDismissed && (ended || nearEnd || next) ? nextEp : null;
  // The countdown starts NEXT_LEAD_SEC before the end, so the next episode opens as this one ends.
  const counting = Boolean(nextUp && (ended || nearEnd) && autoNext);
  if (counting && !ended) countedBeforeEnd.current = true;
  const nextUpTitle = nextUp && media.type === 'anime' ? media.episode_info?.[nextUp.episode]?.title : null;
  const toggleAutoNext = () => {
    const v = !autoNext;
    setAutoNext(v);
    localStorage.setItem('wt.autoplay', v ? 'on' : 'off');
  };
  const toggleAutoSkip = (kind) => {
    const v = !autoSkip[kind];
    setAutoSkip((a) => ({ ...a, [kind]: v }));
    localStorage.setItem(`wt.autoskip.${kind}`, v ? 'on' : 'off');
  };
  // Offered per kind on episodes with such a time, in a player that can skip
  const skipKinds = series && source?.kind === 'iframe' && player?.resumes !== false
    ? [...(skips.some((s) => s.kind === 'intro' || s.kind === 'recap') ? ['intro', 'recap'] : []), ...(skips.some((s) => s.kind === 'outro') ? ['outro'] : [])]
    : [];
  const canAutoSkip = skipKinds.length > 0;
  const startOver = () => {
    seekedTo.current = 0;
    setJumpTo(null);
    setPosition(0);
    setEnded(false);
    setNearEnd(false);
    countedBeforeEnd.current = false;
    setNextDismissed(false);
    setRestarts((n) => n + 1);
  };
  const pickAudio = (v) => {
    if (v === audio) return;
    setNotice('');
    setJumpTo(null);
    localStorage.setItem(`wt.audio.${titleKey}`, v);
    setAudio(v);
  };
  const canRestart = source?.kind === 'iframe' && (startAt > 0 || position > 10);

  const player_ = (
    <div className="relative">
      {!source && <p className="rounded-lg bg-neutral-900 p-8 text-neutral-400">No player can play this title.</p>}

      {source?.kind === 'iframe' && (
        <div
          ref={frameBox}
          className={
            filled
              ? 'fixed inset-0 z-50 h-[100dvh] w-screen overflow-hidden bg-black'
              : `relative aspect-video w-full overflow-hidden rounded-lg bg-black [&:fullscreen]:rounded-none ${series ? '' : 'mx-auto max-w-[calc((100vh-8rem)*16/9)]'}`
          }
        >
          {filled && (
            <button
              onClick={() => setFilled(false)}
              aria-label="Exit full screen"
              className="absolute left-1/2 top-2 z-20 grid h-8 w-8 -translate-x-1/2 place-items-center rounded-full bg-black/60 text-white ring-1 ring-white/20"
            >
              <X size={16} />
            </button>
          )}
          {state.loading ? (
            <div className="absolute inset-0 grid place-items-center text-neutral-500">Loading…</div>
          ) : (
          <iframe
            key={`${source.src}#${restarts}#${jumps}`}
            src={source.src}
            title={`${title} player`}
            className="absolute inset-0 h-full w-full"
            allow={source.allow}
            sandbox={source.sandbox}
            allowFullScreen
            referrerPolicy={source.referrerPolicy || 'no-referrer'}
            ref={frameRef}
            onLoad={() => frameRef.current && player?.attach?.(frameRef.current, { startAt: jumpTo ?? startAt })}
          />
          )}
          {nextUp && (
            <NextUpCard
              key={counting ? 'counting' : 'waiting'}
              label={epLabel(media.type, nextUp.season, nextUp.episode)}
              title={nextUpTitle}
              counting={counting}
              onPlay={() => goTo(nextUp)}
              onCancel={() => setNextDismissed(true)}
            />
          )}
          {subs.on && <SubtitleOverlay cues={subs.cues} clock={clock.current} offset={subs.offset} />}
          {activeSkip && !(nextUp && activeSkip.kind === 'outro') && (
            <button
              onClick={() => doSkip(activeSkip)}
              className="absolute bottom-16 right-4 z-10 inline-flex items-center gap-2 rounded-md bg-white/95 px-4 py-2 text-sm font-semibold text-black shadow-lg hover:bg-white"
            >
              <SkipForward size={16} /> Skip {activeSkip.kind}
              {activeSkip.by && <span className="font-normal text-neutral-600">({activeSkip.by})</span>}
            </button>
          )}
        </div>
      )}

      {source?.kind === 'link' && (
        <div className="rounded-lg bg-neutral-900 px-6 py-16 text-center">
          <p className="text-neutral-300">This title opens outside Watchtower.</p>
          <a
            href={source.src}
            target="_blank"
            rel="noopener noreferrer"
            className="mt-4 inline-block rounded-md bg-white px-5 py-2.5 font-semibold text-black hover:bg-neutral-200"
          >
            {source.label || 'Open'}
          </a>
          <p className="mt-4 text-sm text-neutral-500">Progress isn't tracked for external links.</p>
        </div>
      )}

    </div>
  );

  // Source picker: Auto (tries the players in order) or one player for this title
  const pill = (active) =>
    `rounded-md px-3 py-1 text-xs font-medium ring-1 transition-[box-shadow,color,background-color] duration-150 ${
      active ? 'bg-white text-black ring-white' : 'text-neutral-300 ring-white/15 hover:text-white hover:ring-white/40'
    }`;
  const sourceBar = (
    <div className="space-y-2 px-1">
      <div className="flex flex-wrap items-center gap-1.5">
        <span className="mr-1 inline-flex items-center gap-1.5 text-xs text-neutral-500">
          <Info size={12} /> Source
        </span>
        {/* Auto unless a source was picked for this title (kept per title in this browser) */}
        <label className="relative inline-flex items-center">
          <span className="sr-only">Source</span>
          <select
            value={choice === 'auto' || choice === 'external' || candidates.some((p) => p.id === choice) ? choice : 'auto'}
            onChange={(e) => pickSource(e.target.value)}
            className="cursor-pointer appearance-none rounded-md bg-neutral-900 py-1 pl-3 pr-8 text-xs font-medium text-white ring-1 ring-white/15 outline-none transition-[box-shadow] duration-150 hover:ring-white/40 focus-visible:ring-white/60"
          >
            {candidates.length > 0 && <option value="auto">Auto{choice === 'auto' && player && player !== fallbackPlayer ? ` · ${player.name}` : ''}</option>}
            {candidates.map((p) => (
              <option key={p.id} value={p.id}>
                {p.name}{p.resumes === false ? ' (starts at 0:00)' : ''}
              </option>
            ))}
            <option value="external">Where to watch</option>
          </select>
          <ChevronDown size={14} className="pointer-events-none absolute right-2.5 text-neutral-400" />
        </label>
        {choice === 'external' && <span className="text-xs text-neutral-500">Opens the title outside Watchtower</span>}
      </div>
      {(media.type === 'anime' || canAutoSkip) && (
        <div className="flex flex-wrap items-center gap-1.5">
          {media.type === 'anime' && (
            <>
              <span className="mr-1 inline-flex items-center gap-1.5 text-xs text-neutral-500">
                <AudioLines size={12} /> Audio
              </span>
              {['sub', 'dub'].map((v) => (
                <button key={v} onClick={() => pickAudio(v)} className={pill(audio === v)} aria-pressed={audio === v}>
                  {v === 'sub' ? 'Sub' : 'Dub'}
                </button>
              ))}
            </>
          )}
          {canAutoSkip && (
            <span className={`flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs ${media.type === 'anime' ? 'sm:ml-3' : ''}`}>
              {skipKinds.map((kind) => (
                <Toggle
                  key={kind}
                  icon={SkipForward}
                  label={`Auto-skip ${kind === 'outro' ? 'credits' : kind}`}
                  on={autoSkip[kind]}
                  onToggle={() => toggleAutoSkip(kind)}
                  title={
                    kind === 'outro'
                      ? 'Skip the end credits by themselves: to the scene after them, or straight to the next episode when they run to the end'
                      : `Skip the ${kind} by itself, on every episode with a known ${kind} time`
                  }
                />
              ))}
            </span>
          )}
          {dub && <span className="text-xs text-neutral-500">Not every show has a dub; Auto moves on if a source has none.</span>}
        </div>
      )}
      {notice && <p className="text-xs text-amber-400">{notice}</p>}
      {stuckHint && !moved && nextCandidate && (
        <button
          onClick={tryNext}
          className="inline-flex items-center gap-1.5 rounded-md bg-white/10 px-3 py-1.5 text-xs font-medium text-white ring-1 ring-white/15 hover:bg-white/15"
        >
          Not playing? Try {nextCandidate.name} <ArrowRight size={12} />
        </button>
      )}
      {player?.resumes === false && startAt > 0 && (
        <p className="text-xs text-neutral-500">
          {player.name} can't start at a position: skip to {Math.floor(target.start_at / 60)}:{String(target.start_at % 60).padStart(2, '0')} yourself.
        </p>
      )}
    </div>
  );

  // Player controls that belong with the episode: prev/next, watched, fallback
  const controls = (
    <div className="flex flex-wrap items-center gap-2 text-sm">
      {series && (
        <>
          <button
            disabled={!prev}
            onClick={() => prev && goTo(prev)}
            className="inline-flex items-center gap-1 rounded-md px-2.5 py-1.5 ring-1 ring-white/15 hover:ring-white/40 disabled:opacity-40"
          >
            <ChevronLeft size={14} /> Prev
          </button>
          <button
            disabled={!upNext}
            onClick={() => upNext && goTo(upNext)}
            className="inline-flex items-center gap-1 rounded-md px-2.5 py-1.5 ring-1 ring-white/15 hover:ring-white/40 disabled:opacity-40"
          >
            Next <ChevronRight size={14} />
          </button>
        </>
      )}
      {watched && (
        <span className="inline-flex items-center gap-1 px-1 text-emerald-400">
          <Check size={16} /> Watched
        </span>
      )}
      {source?.kind === 'iframe' && (
        <button
          onClick={toggleFullscreen}
          title="Fullscreen (F). Stays fullscreen when the next episode starts."
          className="inline-flex items-center gap-1 rounded-md px-2.5 py-1.5 ring-1 ring-white/15 hover:ring-white/40"
        >
          <Maximize size={14} /> Fullscreen
        </button>
      )}
      {canRestart && (
        <button onClick={startOver} className="inline-flex items-center gap-1 rounded-md px-2.5 py-1.5 ring-1 ring-white/15 hover:ring-white/40">
          <RotateCcw size={14} /> Start over
        </button>
      )}
      {startAt > 0 && !watched && (
        <span className="px-1 text-neutral-500">
          Resumed at {Math.floor(target.start_at / 60)}:{String(target.start_at % 60).padStart(2, '0')}
        </span>
      )}
      <span className="ml-auto" />
      {series && (
        <Toggle icon={ListVideo} label="Auto-play next" on={autoNext} onToggle={toggleAutoNext} title="Play the next episode when the credits start (or at the end, when that isn't known)" />
      )}
      {source?.kind === 'iframe' && (
        <button onClick={() => setEditSubs((v) => !v)} className="inline-flex items-center gap-1.5 text-neutral-400 hover:text-white">
          <Captions size={14} /> Subtitles{subs.on ? ` · ${subs.lang.toUpperCase()}` : ''}
        </button>
      )}
      {source?.kind === 'iframe' && (
        <span
          className="hidden items-center gap-1.5 text-neutral-500 md:inline-flex"
          title="Keys work after clicking outside the player: the player keeps its own keys while it has focus."
        >
          <Keyboard size={14} /> F{upNext ? ' · N' : ''}
          {skips.length ? ' · S' : ''}
        </span>
      )}
    </div>
  );

  return (
    <div className="mx-auto max-w-[1700px] px-3 pb-12 pt-3 sm:px-6">
      <div className="mb-3 flex items-center gap-3">
        <Link to={detailHref} className="inline-flex items-center gap-1.5 text-sm text-neutral-400 hover:text-white">
          <ArrowLeft size={16} /> Back
        </Link>
        <h1 className="min-w-0 truncate text-sm text-neutral-300">
          <span className="font-semibold text-white">{title}</span>
          {series && <span className="text-neutral-500"> · {epLabel(media.type, target.season, target.episode)}</span>}
        </h1>
      </div>

      <div className={series ? 'grid gap-4 lg:grid-cols-[minmax(0,1fr)_360px] xl:grid-cols-[minmax(0,1fr)_400px]' : 'space-y-4'}>
        {player_}
        {/* phones: sources right under the player, not below the episode list */}
        <div className="lg:hidden">{sourceBar}</div>

        {series && (
          <div className="relative h-[28rem] lg:h-auto">
            <div className="h-full lg:absolute lg:inset-0">
              <EpisodePanel media={media} target={target} progress={userState.progress} />
            </div>
          </div>
        )}

        <div className="min-w-0 space-y-4">
          <div className="hidden lg:block">{sourceBar}</div>
          <EpisodeInfo media={media} target={target} episode={data.episode} controls={controls} />
          {editSubs && (
            <SubtitlePanel
              subs={subs}
              fileName={(media.type === 'tv' ? `${title} S${target.season}E${target.episode}` : media.type === 'anime' && series ? `${title} ${target.episode}` : title).replace(/[\\/:*?"<>|]/g, '')}
              rareTimes={player?.timeReports === 'rare'}
              onClose={() => setEditSubs(false)}
            />
          )}
          <MediaInfo
            media={media}
            href={detailHref}
            library={userState.library}
            onLibrary={(library) => setUserState({ library })}
          />
          <MoreLikeThis items={media.type === 'tv' ? media.recommendations.slice(6) : media.recommendations} />
        </div>

        {series && (
          <aside className="min-w-0 space-y-6">
            {media.type === 'anime' && <AnimeSeasons anilistId={media.anilist_id} />}
            <Related media={media} />
          </aside>
        )}
      </div>
    </div>
  );
}
