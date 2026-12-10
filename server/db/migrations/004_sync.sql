-- Phase 4: sync bookkeeping for linked accounts and the push queue.

ALTER TABLE oauth_tokens
  ADD COLUMN external_id  VARCHAR(50) NULL AFTER external_user,   -- AniList user id
  ADD COLUMN connected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ADD COLUMN imported_at  DATETIME NULL,                          -- first import done
  ADD COLUMN pulled_at    DATETIME NULL,                          -- last daily pull
  ADD COLUMN pushed_at    DATETIME NULL,                          -- last successful push
  ADD COLUMN last_error   TEXT NULL;                              -- token/pull problem, shown on the Sync page

-- stuck = the provider rejected the item for good (e.g. unknown title); no more retries.
ALTER TABLE sync_queue
  ADD COLUMN stuck TINYINT(1) NOT NULL DEFAULT 0 AFTER attempts,
  ADD KEY idx_user_target (user_id, target);
