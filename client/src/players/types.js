// The player adapter contract. Every player implements this; nothing outside
// players/ may reference a specific player. The rest of the app only hears
// these handler calls.

/**
 * @typedef {Object} PlayerMedia
 * @property {'movie'|'tv'|'anime'} type
 * @property {number|null} tmdb_id
 * @property {number|null} anilist_id
 * @property {string|null} [original_language]  ISO 639-1, e.g. 'en', 'ko', 'ja'
 * @property {string|null} [format]  AniList format ('MOVIE' for anime films)
 * @property {Object|null} [providers]  TMDB watch providers ({ link, ... })
 * @property {Array<{site:string,url:string}>} [links]  AniList streaming links
 */

/**
 * @typedef {Object} PlayerSource
 * @property {'iframe'|'video'|'link'} kind
 * @property {string} src
 * @property {string} [label]    link text for kind 'link'
 * @property {string} [allow]    iframe allow attribute
 * @property {string} [sandbox]  iframe sandbox attribute
 * @property {string} [referrerPolicy]  iframe referrerpolicy; default no-referrer.
 *   Some players refuse to play without knowing they are framed.
 */

/**
 * @typedef {Object} PlayerHandlers
 * @property {(position:number, duration:number) => void} onProgress  seconds
 * @property {() => void} [onPlay]
 * @property {() => void} [onPause]
 * @property {() => void} [onEnded]
 * @property {(on: boolean) => void} [onFullscreen]  the player's own fullscreen button was
 *   pressed, for players that hand fullscreen to the page; call requestFullscreen right
 *   away (still inside the viewer's click)
 * @property {(reason: string) => void} [onError]  the player says it can't play this;
 *   Auto then moves on to the next player
 */

/**
 * @typedef {Object} PlayerAdapter
 * @property {string} id                                    'external', or a source's own id
 * @property {string} name                                  shown in the UI
 * @property {(media: PlayerMedia) => boolean} supports      can this adapter play this title?
 * @property {(opts: {media: PlayerMedia, season: number, episode: number, startAt: number, autoplay?: boolean, audio?: 'sub'|'dub', subtitles?: string|null}) => PlayerSource} getSource
 *   autoplay: start playing right away (used after a skip reloads the player); adapters may ignore it
 *   audio: anime only, 'sub' (default) or 'dub'; only adapters with `dub: true` get 'dub'
 *   subtitles: a language code (ISO 639-1) to switch subtitles on in, for titles not in
 *     English; null otherwise. A viewer's own choice in the player should still win;
 *     adapters without such an option ignore it
 * @property {(handlers: PlayerHandlers) => () => void} listen  returns an unsubscribe function
 * @property {(frame: HTMLIFrameElement, opts: {startAt: number}) => void} [attach]
 *   called on every iframe load, for players that need a message from the page
 *   (a resume position, a channel handshake)
 * @property {(seconds: number) => boolean} [seek]  jump the playing frame to a time
 *   without reloading it (skip buttons); returns false when it can't right now, and the
 *   page then reloads the player at that time instead
 * @property {boolean} [resumes]  false when the player can't start at a position
 * @property {'rare'} [timeReports]  'rare' when the player seldom reports its position
 *   (Watchtower's own subtitles then warn that their timing can drift)
 * @property {boolean} [dub]      true when the player can play anime dubbed
 * @property {boolean} tracksProgress                       false for adapters that only open a link
 */

export {};
