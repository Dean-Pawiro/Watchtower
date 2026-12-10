-- "Who's watching?" profiles: every user is a tile with a picture, and unlocks
-- with a PIN or the password. Failed unlocks are counted per account so a short
-- PIN can't be guessed (see src/profiles.php).
ALTER TABLE users
  ADD COLUMN avatar        VARCHAR(80) NULL AFTER display_name,        -- 'icon:cat' or 'upload:<file>.jpg'
  ADD COLUMN avatar_color  VARCHAR(7)  NULL AFTER avatar,              -- '#rrggbb' behind an icon
  ADD COLUMN pin_hash      VARCHAR(255) NULL AFTER password_hash,      -- argon2id, never plain text
  ADD COLUMN unlock_method VARCHAR(8)  NOT NULL DEFAULT 'password' AFTER pin_hash, -- 'password' or 'pin'
  ADD COLUMN failed_unlocks SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER unlock_method,
  ADD COLUMN locked_until  DATETIME NULL AFTER failed_unlocks;
