# Changelog

All notable changes to Watchtower. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow
[Semantic Versioning](https://semver.org/). Commit messages follow
[Conventional Commits](https://www.conventionalcommits.org/): `feat:` bumps MINOR,
`fix:` bumps PATCH, `feat!:` or a `BREAKING CHANGE:` footer bumps MAJOR, and `chore:`,
`docs:`, `refactor:`, `style:` and `test:` don't change the version.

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
