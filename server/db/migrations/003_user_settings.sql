-- Per-user settings, e.g. watched_threshold (default 0.9 in src/settings.php).
CREATE TABLE user_settings (
  user_id     INT UNSIGNED NOT NULL,
  setting_key VARCHAR(64)  NOT NULL,
  value       VARCHAR(255) NOT NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, setting_key),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
