// All network calls go to our own PHP server under /api. Never call
// TMDB, AniList or Trakt from the browser.

export class ApiError extends Error {
  constructor(status, message) {
    super(message);
    this.status = status;
  }
}

let onUnauthorized = () => {};
export const setUnauthorizedHandler = (fn) => {
  onUnauthorized = fn;
};

async function request(method, path, body, { signal } = {}) {
  const res = await fetch(`/api${path}`, {
    method,
    credentials: 'same-origin',
    headers: body !== undefined ? { 'Content-Type': 'application/json' } : undefined,
    body: body !== undefined ? JSON.stringify(body) : undefined,
    signal,
  });
  if (res.status === 204) return null;
  const data = await res.json().catch(() => null);
  if (!res.ok) {
    if (res.status === 401 && path !== '/auth/login' && path !== '/auth/me') onUnauthorized();
    throw new ApiError(res.status, data?.error || `Request failed (${res.status})`);
  }
  return data;
}

/** A plain-text response (subtitle files). */
async function requestText(path) {
  const res = await fetch(`/api${path}`, { credentials: 'same-origin' });
  if (!res.ok) {
    const data = await res.json().catch(() => null);
    if (res.status === 401) onUnauthorized();
    throw new ApiError(res.status, data?.error || `Request failed (${res.status})`);
  }
  return res.text();
}

export const api = {
  me: () => request('GET', '/auth/me'),
  subtitles: (type, id, { season, episode, lang }, opts) => {
    const q = new URLSearchParams(Object.entries({ season, episode, lang }).filter(([, v]) => v !== null && v !== undefined));
    return request('GET', `/subtitles/${type}/${id}?${q}`, undefined, opts);
  },
  subtitleFile: (fileId) => requestText(`/subtitles/file/${fileId}`),
  notifications: () => request('GET', '/notifications'),
  notificationsSeen: () => request('POST', '/notifications/seen'),
  addReminder: (type, id) => request('POST', '/reminders', { type, id }),
  removeReminder: (type, id) => request('DELETE', `/reminders/${type}/${id}`),
  history: (type, offset, opts) => {
    const q = new URLSearchParams(Object.entries({ type, offset }).filter(([, v]) => v));
    return request('GET', `/history${q.size ? `?${q}` : ''}`, undefined, opts);
  },
  deleteHistory: (entry) => request('DELETE', `/history/${entry}`),
  login: (credentials) => request('POST', '/auth/login', credentials),
  logout: () => request('POST', '/auth/logout'),
  profiles: () => request('GET', '/auth/profiles'),
  updateProfile: (fields) => request('POST', '/me/profile', fields),
  setUnlock: (fields) => request('POST', '/me/unlock', fields),
  uploadAvatar: async (file) => {
    const res = await fetch('/api/me/avatar', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': file.type || 'image/jpeg' }, body: file });
    const data = await res.json().catch(() => null);
    if (!res.ok) throw new ApiError(res.status, data?.error || `Upload failed (${res.status})`);
    return data;
  },

  search: (q, { type = 'all', page = 1 } = {}, opts) =>
    request('GET', `/search?${new URLSearchParams({ q, type, page: String(page) })}`, undefined, opts),
  media: (type, id, opts) => request('GET', `/media/${type}/${id}`, undefined, opts),
  animeSeasons: (id, opts) => request('GET', `/media/anime/${id}/seasons`, undefined, opts),
  season: (tvId, season, opts) => request('GET', `/media/tv/${tvId}/season/${season}`, undefined, opts),

  setLibrary: (type, id, fields) => request('POST', '/library', { type, id, ...fields }),
  removeFromLibrary: (type, id) => request('DELETE', `/library/${type}/${id}`),

  watch: (type, id, ep, opts) =>
    request('GET', `/watch/${type}/${id}${ep ? `?season=${ep.season}&episode=${ep.episode}` : ''}`, undefined, opts),
  saveProgress: (body) => request('POST', '/progress', body),
  markWatched: (body) => request('POST', '/progress/watched', body),
  markEpisodes: (type, id, scope, season, episode) => request('POST', '/progress/mark', { type, id, scope, season, episode }),
  saveSkip: (type, id, kind, start, end) => request('POST', '/skip', { type, id, kind, start, end }),
  rememberSource: (type, id, source) => request('POST', '/player-source', { type, id, source }),
  deleteSkip: (type, id, kind) => request('DELETE', `/skip/${type}/${id}/${kind}`),
  unmark: (type, id, season, episode) => request('POST', '/progress/unmark', { type, id, season, episode }),
  continueWatching: (opts) => request('GET', '/progress/continue', undefined, opts),
  homeHero: (type, opts) => request('GET', `/home/hero${type ? `?type=${type}` : ''}`, undefined, opts),
  browse: (params, opts) => request('GET', `/browse?${new URLSearchParams(params)}`, undefined, opts),
  browseGenres: (opts) => request('GET', '/browse/genres', undefined, opts),
  home: (type, opts) => request('GET', `/home${type ? `?type=${type}` : ''}`, undefined, opts),
  library: (status, type, opts) => {
    const q = new URLSearchParams(Object.entries({ status, type }).filter(([, v]) => v));
    return request('GET', `/library${q.size ? `?${q}` : ''}`, undefined, opts);
  },
  settings: () => request('GET', '/settings'),
  saveSettings: (fields) => request('POST', '/settings', fields),
  changePassword: (current, password) => request('POST', '/auth/password', { current, password }),
  users: () => request('GET', '/users'),
  createUser: (fields) => request('POST', '/users', fields),
  deleteUser: (id) => request('DELETE', `/users/${id}`),
  updateUser: (id, fields) => request('POST', `/users/${id}`, fields),
  adminActivity: ({ user = '', result = '', before = '' } = {}) =>
    request('GET', `/admin/activity?user=${encodeURIComponent(user)}&result=${encodeURIComponent(result)}&before=${encodeURIComponent(before)}`),
  adminUserWatched: (id) => request('GET', `/admin/users/${id}/watched`),
  adminSessions: () => request('GET', '/admin/sessions'),
  adminSignOut: (id) => request('DELETE', `/admin/sessions/${id}`),
  adminBlocks: () => request('GET', '/admin/blocks'),
  adminUnblock: (body) => request('POST', '/admin/unblock', body),
  calendar: (from, to, opts) => request('GET', `/calendar?from=${from}&to=${to}`, undefined, opts),
  stats: (opts) => request('GET', '/stats', undefined, opts),
  exportData: () => request('GET', '/export'),
  importData: (data) => request('POST', '/import', data),
  syncStatus: (opts) => request('GET', '/sync', undefined, opts),
  syncConnect: (provider) => request('POST', `/sync/${provider}/connect`),
  syncCallback: (provider, code, state) => request('POST', `/sync/${provider}/callback`, { code, state }),
  syncDisconnect: (provider) => request('DELETE', `/sync/${provider}`),
  syncSendAll: (provider) => request('POST', `/sync/${provider}/send-all`),
  syncRun: () => request('POST', '/sync/run'),
  syncPull: () => request('POST', '/sync/pull'),
  syncRetry: (id) => request('POST', `/sync/queue/${id}/retry`),
  syncDrop: (id) => request('DELETE', `/sync/queue/${id}`),
  removeFromContinue: (type, id) => request('DELETE', `/progress/continue/${type}/${id}`),

  /** Last save when the page is closing; the browser sends it even after unload. */
  beaconProgress(body) {
    const blob = new Blob([JSON.stringify(body)], { type: 'application/json' });
    if (!navigator.sendBeacon?.('/api/progress', blob)) {
      fetch('/api/progress', {
        method: 'POST',
        body: blob,
        keepalive: true,
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
      }).catch(() => {});
    }
  },
};
