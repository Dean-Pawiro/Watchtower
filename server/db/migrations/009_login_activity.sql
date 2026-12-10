-- Users tab in Settings (Dean, 9 Dec 2026): a log of every sign-in attempt,
-- which device each session is, and an offline IP-to-country table.

-- Every sign-in attempt, good or failed. Kept 90 days (src/activity.php).
CREATE TABLE login_events (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id      INT UNSIGNED NULL,               -- NULL: unknown user (the typed name is not stored)
  method       VARCHAR(10) NOT NULL,            -- 'pin', 'password' (a tile) or 'username' (the form)
  success      TINYINT(1) NOT NULL,
  reason       VARCHAR(20) NULL,                -- why it failed: wrong_pin, wrong_password, unknown_user, ip_blocked, pin_locked, captcha
  ip           VARCHAR(45) NOT NULL,
  country      CHAR(2) NULL,                    -- from ip_country at the time
  user_agent   VARCHAR(400) NULL,
  browser_tz   VARCHAR(64) NULL,                -- what the browser says: time zone and language
  browser_lang VARCHAR(35) NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_time (created_at),
  KEY idx_user_time (user_id, created_at),
  KEY idx_ip_time (ip, created_at),
  CONSTRAINT fk_login_events_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which device a session is, for "Active devices"
ALTER TABLE sessions
  ADD COLUMN ip         VARCHAR(45)  NULL AFTER user_id,
  ADD COLUMN user_agent VARCHAR(400) NULL AFTER ip,
  ADD COLUMN created_at DATETIME     NULL AFTER user_agent,
  ADD COLUMN last_seen  DATETIME     NULL AFTER created_at;

-- DB-IP "IP to Country Lite" (CC BY 4.0), loaded by bin/geoip-update.php.
-- Addresses are inet_pton() bytes: 4 for IPv4, 16 for IPv6.
CREATE TABLE ip_country (
  v6       TINYINT(1)    NOT NULL,
  ip_start VARBINARY(16) NOT NULL,
  ip_end   VARBINARY(16) NOT NULL,
  country  CHAR(2)       NOT NULL,
  PRIMARY KEY (v6, ip_start)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=ascii COLLATE=ascii_bin;
