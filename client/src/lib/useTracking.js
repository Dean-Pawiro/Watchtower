import { useCallback, useEffect, useRef } from 'react';
import { api } from './api.js';

const SAVE_EVERY_MS = 15_000;

/**
 * Turns a player's events into the three backend calls from the plan:
 * save on first play, every 15 s and on pause; sendBeacon when the tab is
 * hidden or closed; mark watched once at the threshold or on ended.
 * Works with any adapter through the contract's listen().
 * Returns markWatched(), for when the page knows sooner (the closing credits started).
 */
export function useTracking({ player, media, target, threshold, onWatched }) {
  const onWatchedRef = useRef(onWatched);
  onWatchedRef.current = onWatched;
  const markRef = useRef(null);

  // target.restart: bumped by "Start over", so tracking starts again from 0:00
  const key = player && media && target ? `${player.id}:${media.type}:${target.season}:${target.episode}:${target.restart || 0}` : null;

  useEffect(() => {
    if (!key || !player.tracksProgress) return undefined;

    const id = media.type === 'anime' ? media.anilist_id : media.tmdb_id;
    const st = {
      pos: target.start_at || 0, // never overwrite a saved position with 0 before the first timeupdate
      dur: 0,
      lastSave: 0,
      started: false,
      watched: target.watched,
    };
    // A player that can't start at a position (resumes: false) plays from 0:00.
    // Until it passes the saved spot, its positions are earlier than where you were
    // and must not replace it (seen with one of the sources, 2026-12-09).
    let holdBelow = player.resumes === false ? target.start_at || 0 : 0;

    const body = () => ({
      type: media.type,
      id,
      season: target.season,
      episode: target.episode,
      position: Math.floor(st.pos),
      duration: st.dur > 0 ? Math.round(st.dur) : null,
    });

    const save = () => {
      if (!st.started) return;
      st.lastSave = Date.now();
      api.saveProgress(body()).catch((err) => console.warn('[tracking] save failed', err.message));
    };
    const beacon = () => {
      if (st.started) api.beaconProgress(body());
    };
    const start = () => {
      if (st.started) return;
      st.started = true;
      save();
    };
    const markWatched = () => {
      if (st.watched) return;
      st.watched = true;
      const notify = onWatchedRef.current; // this episode's: the answer can come after the page moved on
      api.markWatched(body()).then(
        (r) => notify?.(r),
        (err) => {
          st.watched = false; // retry on the next timeupdate
          console.warn('[tracking] mark watched failed', err.message);
        },
      );
    };

    markRef.current = markWatched;

    const unsubscribe = player.listen({
      onProgress(pos, dur) {
        if (dur > 0) st.dur = dur;
        // A 0 s report mid-session (player reload, stream switch, ad) must not wipe the
        // real position; a deliberate restart moves past 0 within a second anyway.
        if (pos < 1) return;
        if (pos < holdBelow) return;
        holdBelow = 0;
        st.pos = pos;
        if (!st.started) {
          if (pos > 0) start();
        } else if (Date.now() - st.lastSave >= SAVE_EVERY_MS) {
          save();
        }
        if (st.dur > 0 && pos / st.dur >= threshold) markWatched();
      },
      onPlay: start,
      onPause: save,
      onEnded() {
        if (st.dur > 0) st.pos = st.dur;
        start();
        save();
        markWatched();
      },
    });

    const onVisibility = () => {
      if (document.visibilityState === 'hidden') beacon();
    };
    document.addEventListener('visibilitychange', onVisibility);
    window.addEventListener('pagehide', beacon);

    return () => {
      markRef.current = null;
      unsubscribe();
      document.removeEventListener('visibilitychange', onVisibility);
      window.removeEventListener('pagehide', beacon);
      beacon(); // leaving the watch page or switching episode
    };
  }, [key]); // eslint-disable-line react-hooks/exhaustive-deps

  return useCallback(() => markRef.current?.(), []);
}
