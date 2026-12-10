-- Skip intro / skip recap: times set once per show, per user (seconds into an episode).
CREATE TABLE skip_times (
  user_id    INT UNSIGNED NOT NULL,
  media_id   INT UNSIGNED NOT NULL,
  kind       ENUM('intro','recap') NOT NULL,
  start_sec  SMALLINT UNSIGNED NOT NULL,
  end_sec    SMALLINT UNSIGNED NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, media_id, kind),
  FOREIGN KEY (user_id)  REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
