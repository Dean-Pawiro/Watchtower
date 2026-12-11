// Fullscreen helpers that also cover Safari's prefixed API (older iPad Safari).
// iPhone Safari can't fullscreen page elements at all (only a bare <video>), so
// canFullscreen() is false there and the watch page fills the window instead.

export const canFullscreen = () =>
  typeof document !== 'undefined' && !!(document.fullscreenEnabled || document.webkitFullscreenEnabled);

export const fullscreenElement = () => document.fullscreenElement || document.webkitFullscreenElement || null;

export function requestFullscreen(el) {
  if (!el) return Promise.resolve();
  if (el.requestFullscreen) return el.requestFullscreen().catch(() => {});
  el.webkitRequestFullscreen?.();
  return Promise.resolve();
}

export function exitFullscreen() {
  if (document.exitFullscreen) return document.exitFullscreen().catch(() => {});
  document.webkitExitFullscreen?.();
  return Promise.resolve();
}

/** Calls fn on every fullscreen change; returns the unsubscribe function. */
export function onFullscreenChange(fn) {
  document.addEventListener('fullscreenchange', fn);
  document.addEventListener('webkitfullscreenchange', fn);
  return () => {
    document.removeEventListener('fullscreenchange', fn);
    document.removeEventListener('webkitfullscreenchange', fn);
  };
}
