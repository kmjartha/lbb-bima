-- OPTIONAL one-time cleanup for the root cause of:
-- SQLSTATE[01000]: Warning: 1265 Data truncated for column 'kategori' at row 1
--
-- Investigation found 1,444 existing rows in `subject_topics` whose
-- `kategori` is an empty string ('') -- not a valid ENUM member
-- ('tugas','ulangan','proyek','praktek','portofolio','produk','lainnya').
-- This is legacy data (from before this ENUM's validation was in place, or
-- from a bulk import) that MySQL silently truncated to '' at the time.
--
-- The application code has already been patched to sanitize this on the
-- fly (any topic with an invalid kategori is copied forward as 'lainnya'
-- instead of crashing), so running this script is NOT required for the
-- error to stop -- but it cleans up the underlying data so these rows also
-- display a normal, valid category in the UI instead of a blank one.
--
-- Safe to run at any time: it only touches rows that are already invalid
-- and does not affect any row with a valid kategori.

UPDATE `subject_topics`
SET `kategori` = 'lainnya'
WHERE `kategori` NOT IN ('tugas','ulangan','proyek','praktek','portofolio','produk','lainnya');
