-- 20261230090000_junior_church_child_left.sql
-- A child who no longer comes to Junior Church can be marked as left (owner,
-- 25 Dec 2026): the date they left, NULL while they attend. They come off new
-- attendance sheets and off "All present"; their past attendance stays. Code:
-- includes/junior_church.php, which reads the column through a readiness
-- check, so the pages work before this file runs.
--
-- junior_church_roster predates db/migrations/: the column is added only when
-- the table exists and the column does not (as in 20261229090000).

SET @db := DATABASE();

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = @db AND table_name = 'junior_church_roster') = 1
    AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = @db AND table_name = 'junior_church_roster' AND column_name = 'left_on') = 0,
    'ALTER TABLE junior_church_roster ADD COLUMN left_on DATE NULL DEFAULT NULL',
    'DO 0'
);
PREPARE jc_left FROM @sql;
EXECUTE jc_left;
DEALLOCATE PREPARE jc_left;
