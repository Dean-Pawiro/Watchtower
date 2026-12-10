// Opens the title somewhere else (TMDB "where to watch" / JustWatch, or the
// official streams AniList lists). Proves the contract and is the fallback
// when a player fails. It cannot report progress.

/** @type {import('./types.js').PlayerAdapter} */
export const external = {
  id: 'external',
  name: 'Where to watch',
  tracksProgress: false,

  supports: (m) => Boolean(m.tmdb_id || m.anilist_id),

  getSource({ media }) {
    if (media.providers?.link) {
      return { kind: 'link', src: media.providers.link, label: `Where to watch (${media.providers.region})` };
    }
    if (media.links?.length) {
      return { kind: 'link', src: media.links[0].url, label: `Watch on ${media.links[0].site}` };
    }
    if (media.type === 'anime') {
      return { kind: 'link', src: `https://anilist.co/anime/${media.anilist_id}`, label: 'Open on AniList' };
    }
    return {
      kind: 'link',
      src: `https://www.themoviedb.org/${media.type}/${media.tmdb_id}/watch`,
      label: 'Where to watch on TMDB',
    };
  },

  listen() {
    return () => {};
  },
};
