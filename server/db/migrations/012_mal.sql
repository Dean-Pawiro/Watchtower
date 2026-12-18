-- MyAnimeList as a third sync target (anime, next to AniList).

ALTER TABLE oauth_tokens
  MODIFY provider ENUM('anilist','trakt','mal') NOT NULL;

ALTER TABLE sync_queue
  MODIFY target ENUM('anilist','trakt','mal') NOT NULL;
