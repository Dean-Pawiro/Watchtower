-- Original language of a title (ISO 639-1, from TMDB; 'ja' for AniList anime),
-- so personal rows can be limited to the Asian tab. Filled on the next upsert
-- and backfilled by the sync worker for titles already stored.
ALTER TABLE media ADD COLUMN original_language VARCHAR(8) NULL AFTER year;
