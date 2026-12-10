-- Release reminders (Dean, 9 Dec 2026): "Notify me" on titles that aren't out yet.
-- The bell shows the title once it's out (src/reminders.php).
CREATE TABLE reminders (
  user_id      INT UNSIGNED NOT NULL,
  media_id     INT UNSIGNED NOT NULL,
  kind         VARCHAR(10)  NOT NULL,           -- 'release', 'digital', 'premiere' or 'season'
  season       SMALLINT UNSIGNED NULL,          -- for 'season': the season that starts
  release_date DATE NULL,                       -- last known date; NULL while there is none
  released_at  DATETIME NULL,                   -- when we saw it was out; NULL while waiting
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, media_id),
  KEY idx_user_released (user_id, released_at),
  CONSTRAINT fk_reminders_user  FOREIGN KEY (user_id)  REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_reminders_media FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
