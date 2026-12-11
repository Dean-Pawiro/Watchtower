// Subtitle parsing and a playback clock for Watchtower's own subtitles.

const toSec = (h, m, s, ms) => Number(h || 0) * 3600 + Number(m) * 60 + Number(s) + Number(ms.padEnd(3, '0')) / 1000;
const TIME = /(?:(\d+):)?(\d{1,2}):(\d{2})[,.](\d{1,3})\s*-->\s*(?:(\d+):)?(\d{1,2}):(\d{2})[,.](\d{1,3})/;

/** SRT or WebVTT text -> [{ start, end, text }] in seconds, sorted by start. */
export function parseSubtitles(raw) {
  const cues = [];
  for (const block of String(raw).replace(/\r/g, '').split(/\n{2,}/)) {
    const lines = block.split('\n');
    const i = lines.findIndex((l) => TIME.test(l));
    if (i < 0) continue;
    const m = lines[i].match(TIME);
    const text = lines
      .slice(i + 1)
      .join('\n')
      .replace(/<[^>]+>/g, '') // <i>, <b>, <font>, VTT voice tags
      .replace(/\{\\[^}]*\}/g, '') // {\an8} and other ASS overrides
      .replace(/[‪-‮]/g, '') // stray direction marks
      .trim();
    if (text) cues.push({ start: toSec(m[1], m[2], m[3], m[4]), end: toSec(m[5], m[6], m[7], m[8]), text });
  }
  return cues.sort((a, b) => a.start - b.start);
}

/** The cue showing at second t (cues sorted by start), or null. */
export function cueAt(cues, t) {
  let lo = 0;
  let hi = cues.length - 1;
  let found = -1;
  while (lo <= hi) {
    const mid = (lo + hi) >> 1;
    if (cues[mid].start <= t) {
      found = mid;
      lo = mid + 1;
    } else hi = mid - 1;
  }
  // overlapping cues: look back a few for one that still runs
  for (let i = found; i >= 0 && i > found - 4; i--) if (cues[i].end > t) return cues[i];
  return null;
}

/**
 * Playback position between a player's reports. Players report every few seconds;
 * the clock runs on in real time between reports while playing, each report sets it
 * straight, and play/pause/seek start, stop and move it. Without a report for a while
 * it stops (a player paused without saying so).
 */
export function createPlaybackClock() {
  let pos = 0; // seconds at `at`
  let at = performance.now();
  let playing = false;
  let lastReport = 0;
  let gaps = []; // recent gaps between reports, to tell when they've stopped coming
  const elapsed = () => (performance.now() - at) / 1000;
  const staleAfter = () => {
    const avg = gaps.length ? gaps.reduce((a, b) => a + b, 0) / gaps.length : 10;
    return Math.max(15, avg * 2.5);
  };
  // running time stops after staleAfter() without news (a pause that wasn't reported)
  const now = () => (playing ? pos + Math.min(elapsed(), staleAfter()) : pos);
  return {
    now,
    /** True once the player has reported a position since the last reset. */
    started: () => lastReport > 0,
    report(p) {
      const t = performance.now();
      const gap = lastReport ? (t - lastReport) / 1000 : 0;
      if (lastReport) gaps = [...gaps.slice(-4), gap];
      // moved on since the last report: playing; stood still for a while: paused
      if (!lastReport || p > pos + 0.5) playing = true;
      else if (Math.abs(p - pos) < 0.5 && gap > 2) playing = false;
      pos = p;
      at = t;
      lastReport = t;
    },
    play() {
      pos = now();
      at = performance.now();
      playing = true;
    },
    pause() {
      pos = now();
      at = performance.now();
      playing = false;
    },
    seek(p) {
      pos = p;
      at = performance.now();
    },
    reset() {
      pos = 0;
      at = performance.now();
      playing = false;
      lastReport = 0;
      gaps = [];
    },
  };
}
