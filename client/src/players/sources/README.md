# Player sources

This folder holds one file per embedded player source, plus `order.js`. Only this
README is in git: the source files stay on the development PC (keep a copy somewhere
safe, they are not on GitHub).

Each source file exports one adapter that follows the contract in `../types.js`
(id, name, supports, getSource, listen, ...). `../index.js` picks up every adapter
in this folder by itself.

`order.js` sets the order Auto tries them in, per media type:

```js
export const order = {
  movie: ['source-a', 'source-b'],
  tv: ['source-a', 'source-b'],
  anime: ['source-c', 'source-a'],
};
```

Without `order.js`, Auto tries every source in file-name order. With no sources at
all, the app offers only "Where to watch".

Check `e.origin` on every postMessage from a player iframe.

## Checklist for a new source

Test every candidate against this list before writing its adapter, and again in the
watch page once the adapter exists. Use the testing page (`lab.html` in this folder,
kept out of git: open `http://127.0.0.1:5173/src/players/sources/lab.html` while
`npm run dev` runs). It loads the embed, logs every message the frame sends, can send
it commands, and keeps the results per source (Copy as Markdown puts them in the
results file next to it). Test at least two movies, two series episodes and two anime
episodes, and not the same titles as last time.

**Basics**
- [ ] Plays a movie (TMDB id)
- [ ] Plays a TV episode (TMDB id, season, episode); TMDB's numbering or its own?
- [ ] Plays an anime episode (AniList id? MAL? TMDB?), sub
- [ ] Dub for anime (URL option?)
- [ ] A title it doesn't have: error message, a message to the page, or silence?

**Safety**
- [ ] Plays in a sandboxed frame (`allow-scripts allow-same-origin allow-presentation`)
- [ ] Clicks open pop-ups or new tabs?
- [ ] Tries to redirect the whole page?
- [ ] Ads over the video?

**Tracking (Continue watching, Watched)**
- [ ] Sends messages to the page? From which origin (fixed, so `e.origin` can be checked)?
- [ ] Format: object or JSON string; field names for position and length
- [ ] Position and length in seconds
- [ ] How often the position comes (every second, every 10 s?)
- [ ] play, pause and ended events
- [ ] Is the first message stored history rather than playback?

**Resume and skipping**
- [ ] Starts at a time from the URL (`?start=`, `?t=`, `?progress=`…)
- [ ] Jumps to a time on a message from the page, without reloading
- [ ] Its own resume: does it override the time we give it?
- [ ] So: skip intro, recap and credits, and auto-skip, possible?

**Playback and controls**
- [ ] Autoplay option; does it start muted? Sound after auto-next?
- [ ] Can its own next / auto-next / episode list be turned off (they change the episode without us knowing)
- [ ] Accent colour option (`e50914`)
- [ ] Subtitles: language option; does it show its own over ours?
- [ ] Fullscreen: its own button, does it tell the page?
- [ ] Works on a phone (touch, fullscreen)

**In Watchtower, once the adapter exists**
- [ ] Continue watching row gets the episode, at the right time
- [ ] Resume opens at the saved time
- [ ] Marked watched at 90 % and at the credits
- [ ] Auto-next opens the next episode; fullscreen stays on
- [ ] Skip intro / recap / credits buttons and the three auto-skip switches
- [ ] Start over
- [ ] Watchtower's own subtitles stay in time
- [ ] Auto moves on to the next source when this one can't play
- [ ] Phone size and 1920 px
