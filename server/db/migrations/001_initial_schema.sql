-- Initial schema from the build plan. Run with `npm run migrate`.
-- The database itself (watch_library, utf8mb4) is created once in phpMyAdmin.
-- Compatible with MySQL 5.7/8 and MariaDB 10.5+.

-- ===== Users and sessions =====

CREATE TABLE users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(64)  NOT NULL UNIQUE,
  display_name  VARCHAR(100) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,              -- argon2id, never plain text
  is_admin      TINYINT(1)   NOT NULL DEFAULT 0,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- PHP session store (see server/src/session.php)
CREATE TABLE sessions (
  session_id VARCHAR(128) NOT NULL PRIMARY KEY,
  expires    INT UNSIGNED NOT NULL,
  data       MEDIUMTEXT,
  KEY idx_expires (expires)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- AniList / Trakt tokens, per user
CREATE TABLE oauth_tokens (
  user_id       INT UNSIGNED NOT NULL,
  provider      ENUM('anilist','trakt') NOT NULL,
  access_token  TEXT NOT NULL,
  refresh_token TEXT,
  expires_at    DATETIME,
  external_user VARCHAR(100),
  PRIMARY KEY (user_id, provider),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Shared catalog (same for every user) =====

CREATE TABLE media (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  type           ENUM('movie','tv','anime') NOT NULL,
  tmdb_id        INT UNSIGNED NULL,
  anilist_id     INT UNSIGNED NULL,
  title          VARCHAR(255) NOT NULL,
  poster_path    VARCHAR(255),
  backdrop_path  VARCHAR(255),
  year           SMALLINT UNSIGNED,
  total_episodes SMALLINT UNSIGNED,                  -- null for movies
  UNIQUE KEY uq_tmdb (type, tmdb_id),
  UNIQUE KEY uq_anilist (anilist_id)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Maps library IDs to each player/provider's own IDs (Jellyfin, Plex...)
CREATE TABLE provider_ids (
  media_id    INT UNSIGNED NOT NULL,
  provider    VARCHAR(32)  NOT NULL,
  external_id VARCHAR(128) NOT NULL,
  PRIMARY KEY (media_id, provider),
  FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- TMDB/AniList response cache
CREATE TABLE api_cache (
  cache_key  VARCHAR(255) PRIMARY KEY,               -- e.g. 'tmdb:/movie/upcoming?region=SR'
  body       MEDIUMTEXT NOT NULL,
  expires_at DATETIME NOT NULL,
  KEY idx_expires (expires_at)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Per-user data =====

CREATE TABLE library (
  user_id       INT UNSIGNED NOT NULL,
  media_id      INT UNSIGNED NOT NULL,
  status        ENUM('watching','completed','plan_to_watch','dropped','on_hold')
                NOT NULL DEFAULT 'plan_to_watch',
  rating        TINYINT UNSIGNED,                    -- 1-10
  rewatch_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  started_at    DATETIME,
  finished_at   DATETIME,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, media_id),
  FOREIGN KEY (user_id)  REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per movie or episode, per user
CREATE TABLE progress (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id      INT UNSIGNED NOT NULL,
  media_id     INT UNSIGNED NOT NULL,
  season       SMALLINT UNSIGNED NOT NULL DEFAULT 0,  -- 0 for movies and anime
  episode      SMALLINT UNSIGNED NOT NULL DEFAULT 0,  -- 0 for movies
  position_sec INT UNSIGNED NOT NULL DEFAULT 0,
  duration_sec INT UNSIGNED,
  watched      TINYINT(1) NOT NULL DEFAULT 0,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_episode (user_id, media_id, season, episode),
  KEY idx_recent (user_id, updated_at),
  FOREIGN KEY (user_id)  REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every finished watch, for history and stats
CREATE TABLE history (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  media_id   INT UNSIGNED NOT NULL,
  season     SMALLINT UNSIGNED,
  episode    SMALLINT UNSIGNED,
  watched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  seconds    INT UNSIGNED,
  KEY idx_user_watched (user_id, watched_at),
  FOREIGN KEY (user_id)  REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pending pushes to AniList / Trakt
CREATE TABLE sync_queue (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  target     ENUM('anilist','trakt') NOT NULL,
  payload    JSON NOT NULL,
  attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_error TEXT,
  next_try   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_next_try (next_try),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
