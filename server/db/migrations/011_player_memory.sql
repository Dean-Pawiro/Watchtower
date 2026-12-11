-- The player source that last played a title for a user, so Auto tries it first
-- (on any device). source_id is the client's opaque source id; the server never
-- interprets it.
CREATE TABLE player_memory (
  user_id    INT UNSIGNED NOT NULL,
  media_id   INT UNSIGNED NOT NULL,
  source_id  VARCHAR(32) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, media_id),
  FOREIGN KEY (user_id)  REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
