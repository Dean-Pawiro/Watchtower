// When the closing credits start: auto-next counts down and the episode counts as watched.

// More than this after the credits means a scene or epilogue still follows them
// (an anime's next-episode preview is about 30 s).
const SCENE_AFTER_SEC = 45;

/**
 * Seconds at which the closing credits start, or null when unknown. Community times are
 * sometimes wrong, so credits only count in the second half of the episode; and when the
 * episode goes on after them, null too, so auto-next doesn't cut off that scene.
 */
export function creditsStart(skips, duration) {
  if (!(duration > 0)) return null;
  const outro = skips.find((s) => s.kind === 'outro');
  if (!outro || outro.start <= duration / 2 || outro.start >= duration) return null;
  if (outro.end !== null && duration - outro.end > SCENE_AFTER_SEC) return null;
  return outro.start;
}

/**
 * What auto-skip does with the closing credits: { start, to } jumps from `start` to `to`
 * (a scene follows them), { start, to: null } opens the next episode at `start` (they run
 * to the end). null without usable credits times.
 */
export function creditsSkip(skips, duration) {
  const start = creditsStart(skips, duration);
  if (start !== null) return { start, to: null };
  const outro = skips.find((s) => s.kind === 'outro');
  if (!outro || outro.end === null || outro.start <= duration / 2 || outro.end >= duration - 2) return null;
  return { start: outro.start, to: outro.end };
}
