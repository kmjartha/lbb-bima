-- Root-cause fix for: SQLSTATE[01000]: Warning: 1265 Data truncated for
-- column 'kategori' at row 1
--
-- Cause: public/admin/subject_topics.php already lets users choose the
-- kategori "Teori" (in the validation list AND the dropdown), but the
-- `subject_topics`.`kategori` column in the database is an ENUM that never
-- included 'teori'. MySQL truncates the invalid enum value and raises this
-- warning, which becomes a hard error under PDO::ERRMODE_EXCEPTION.
--
-- Fix: add 'teori' to the ENUM's allowed values. This is purely additive --
-- it does not touch, rename, or remove any existing value, so it is safe
-- to run on production at any time and requires no downtime or data
-- migration for existing rows.
--
-- After running this once, "Kategori: Teori" will actually save instead of
-- failing with the truncation error described above.

ALTER TABLE `subject_topics`
  MODIFY COLUMN `kategori` ENUM('tugas','ulangan','proyek','praktek','portofolio','produk','teori','lainnya')
  NOT NULL DEFAULT 'tugas';
