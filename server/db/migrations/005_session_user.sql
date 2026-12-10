-- Lets a password change log out a user's other devices, and removing a user end their logins.
ALTER TABLE sessions
  ADD COLUMN user_id INT UNSIGNED NULL AFTER session_id,
  ADD KEY idx_user (user_id),
  ADD CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;
