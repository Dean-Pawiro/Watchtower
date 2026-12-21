# Changelog

All notable changes to Watchtower. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow
[Semantic Versioning](https://semver.org/). Commit messages follow
[Conventional Commits](https://www.conventionalcommits.org/): `feat:` bumps MINOR,
`fix:` bumps PATCH, `feat!:` or a `BREAKING CHANGE:` footer bumps MAJOR, and `chore:`,
`docs:`, `refactor:`, `style:` and `test:` don't change the version.

## [1.9.0] - 2026-12-21

### Added
- An Auto-skip credits switch next to Auto-skip intro and recap, on series and
  anime episodes with known end credits times. When a scene follows the credits it
  jumps there; when the credits run to the end it opens the next episode right
  away. Off by default and remembered per browser.
- Another player source for movies and series. Skips on sources that can jump to a
  time no longer reload the player, so playback keeps going.

### Changed
- The source picker on the watch page is a dropdown: Auto by default, or the source
  you picked for that title.

## [1.8.0] - 2026-12-18

### Added
- Skip intro and recap for TV series, from TheIntroDB's community times, next to
  AniSkip for anime. The Auto-skip intro and Auto-skip recap switches now show on
  every episode with known times, series included.
- Home, TV, Anime and Asian: an "Up next" row with the next episode of each show
  you're watching, once you finished the one before it. When that episode is also
  new it is marked New here instead of showing twice.

### Changed
- Auto-play next counts down when the closing credits start, when that is known
  (10 seconds before the end otherwise, or when a scene follows the credits). The
  episode counts as watched from then too.

### Removed
- Setting skip times by hand. Skip times now only come from AniSkip and TheIntroDB.
  Times saved earlier are no longer used, exported or imported.

### Fixed
- Going to the next episode right away could briefly show it as watched.
- The database always runs in strict mode, so a value that doesn't fit gives an
  error instead of being saved wrong without notice.

## [1.7.0] - 2026-12-18

### Added
- MyAnimeList sync for anime, next to AniList: connect it on the Sync page, and
  episode progress, status and score are sent to your MAL list. Your MAL list is
  imported on connect and pulled daily (highest progress wins).
- With both AniList and MyAnimeList linked, changes imported from one are passed
  on to the other, and each gets a "Send whole anime list" button on the Sync
  page to fill in what it is missing.

## [1.6.0] - 2026-12-17

### Added
- Anime: Auto-skip intro and Auto-skip recap switches next to Sub/Dub, shown on
  episodes with known skip times. Off by default and remembered per browser.

### Fixed
- Pressing Skip a second time after rewinding into the same intro works again.

## [1.5.0] - 2026-12-12

### Added
- Settings → Users: a Watched button on each person (admins only) with a small
  overview: how many movies, series and anime they watched, and per title the
  last episode, whether they finished it or where they stopped, and when.
- On phones, search is a magnifier icon in the header that opens a full-width
  search bar; on computers the `/` key still jumps to the search box.

### Changed
- New fonts, bundled with the app: Oswald for titles and Inter for text.
- Pages line up with the logo's edge on wide screens; Home rows, the title page,
  the episode list, the Calendar and Settings got a cleaner layout.
- My list, History, Sync and Settings share one centred width.
- Calmer details: sentence-case labels, lighter headings, the same rounded
  corners everywhere, and only the top genre in red on Stats.

### Fixed
- On phones, the Home banner's arrows and dots no longer cover its buttons.

## [1.4.0] - 2026-12-11

### Added
- Watchtower's own subtitles: a Subtitles button under the player finds subtitle
  files in ten languages (people-made first, machine translations last) and shows
  the chosen one over the player, kept in step with the player's position between
  its reports, with a Sooner/Later adjuster per title. They show in Watchtower's
  Fullscreen, not in a player's own fullscreen. Needs `WYZIE_API_KEY` and/or
  `SUBDL_API_KEY` in `.env`.
- A Download button for the same subtitle files, to load into a player's own
  subtitle menu.

## [1.3.0] - 2026-12-11

### Added
- English subtitles switch on by themselves for titles that aren't in English
  (not for a dub), in players that support it. Your own choice in the player,
  including Off, still wins.

### Fixed
- Fullscreen on iPhone: Safari there can't fullscreen part of a page, so the
  Fullscreen button now fills the screen instead (and stays filled across
  episodes), and the players' own fullscreen buttons give the phone's video
  fullscreen again.

## [1.2.0] - 2026-12-11

### Added
- Automatic skip intro, recap and outro for anime, from AniSkip's community times.
  The Skip button marks them "(AniSkip)"; your own skip times still win, per kind,
  and the skip editor shows which AniSkip time is in use until you save your own.
- Episode groups: shows that a streaming service numbers differently from TMDB
  (starting with Money Heist in its five Netflix parts) use that numbering on the
  title page, the watch page, progress, resume and next episode. Players and Trakt
  still get TMDB's numbering; when TMDB can't be reached the normal numbering is used.
- The player source that last played a title is remembered per user on the server,
  so Auto tries it first on any device. Picking a source by hand also remembers it.
  If it fails, Auto moves on and remembers the next source that plays.

## [1.1.0] - 2026-12-11

### Added
- Search by type with paging and a More results button.
- Search suggestions in the header while typing, with keyboard navigation.
- Active devices show which ones are online; admins get a warning when one account
  is online on several devices or networks at once.
- Users list sort: date added, name, last active or last sign-in.
- The season bar on a title page scrolls with arrows, the mouse wheel and dragging.
- Players can hand their own fullscreen button to Watchtower, so fullscreen
  survives the next episode.
- Show-password button on every password field.

### Changed
- Auto-next counts down from 10 seconds before the end of an episode.
- An anime shows once in search, not from both TMDB and AniList.

### Fixed
- Fullscreen no longer drops when the next episode starts.
- A browser that drops the sign-in cookie now gets an explanation instead of a
  black page.
- Search dropdown and user rows on small screens.

### Security
- Visitors without an account only receive the login screen's code; the rest of
  the app is served after sign-in.

## [1.0.0] - 2026-12-10

### Added
- First release: a personal, self-hosted watch library for movies, TV and anime,
  on plain PHP and MySQL with a React client.
- Library, watch progress in seconds and episode numbers, resume, history,
  reminders and stats, with metadata from TMDB and AniList.
- Two-way sync with AniList and Trakt through a background worker.
- Profiles ("Who's watching?"), PIN and password sign-in, admin user management.

[1.4.0]: https://github.com/example/watchtower/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/example/watchtower/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/example/watchtower/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/example/watchtower/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/example/watchtower/releases/tag/v1.0.0
