-- 20261228090000_junior_church_class_details.sql
-- Junior Church (owner, 13 Dec 2026): a class can be edited and carries a
-- memory verse, the Bible passage, a note for parents (shown in the parent
-- portal) and its helpers; a clock-in records its time and the teacher who
-- pressed it. Code: includes/junior_church.php, which reads every column
-- below through a readiness check, so the pages work before this file runs.
--
-- The junior_church_* tables predate db/migrations/. Each column is added
-- only when its table exists and the column does not (information_schema
-- check, run through PREPARE: plain ;-terminated SQL, no DELIMITER block), so
-- a missing table is a no-op rather than a failed deploy, and re-running the
-- file changes nothing.

SET @db := DATABASE();

-- junior_church_services.memory_verse
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = @db AND table_name = 'junior_church_services') = 1
    AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = @db AND table_name = 'junior_church_services' AND column_name = 'memory_verse') = 0,
    'ALTER TABLE junior_church_services ADD COLUMN memory_verse VARCHAR(255) NULL DEFAULT NULL',
    'DO 0'
);
PREPARE jc_mv FROM @sql;
EXECUTE jc_mv;
DEALLOCATE PREPARE jc_mv;

-- junior_church_services.bible_passage
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = @db AND table_name = 'junior_church_services') = 1
    AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = @db AND table_name = 'junior_church_services' AND column_name = 'bible_passage') = 0,
    'ALTER TABLE junior_church_services ADD COLUMN bible_passage VARCHAR(120) NULL DEFAULT NULL',
    'DO 0'
);
PREPARE jc_bp FROM @sql;
EXECUTE jc_bp;
DEALLOCATE PREPARE jc_bp;

-- junior_church_services.parent_note
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = @db AND table_name = 'junior_church_services') = 1
    AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = @db AND table_name = 'junior_church_services' AND column_name = 'parent_note') = 0,
    'ALTER TABLE junior_church_services ADD COLUMN parent_note TEXT NULL',
    'DO 0'
);
PREPARE jc_pn FROM @sql;
EXECUTE jc_pn;
DEALLOCATE PREPARE jc_pn;

-- junior_church_attendance.checked_in_at
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = @db AND table_name = 'junior_church_attendance') = 1
    AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = @db AND table_name = 'junior_church_attendance' AND column_name = 'checked_in_at') = 0,
    'ALTER TABLE junior_church_attendance ADD COLUMN checked_in_at DATETIME NULL DEFAULT NULL',
    'DO 0'
);
PREPARE jc_ci FROM @sql;
EXECUTE jc_ci;
DEALLOCATE PREPARE jc_ci;

-- junior_church_attendance.checked_in_by (users.id of the teacher who pressed Clock in)
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = @db AND table_name = 'junior_church_attendance') = 1
    AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = @db AND table_name = 'junior_church_attendance' AND column_name = 'checked_in_by') = 0,
    'ALTER TABLE junior_church_attendance ADD COLUMN checked_in_by INT NULL DEFAULT NULL',
    'DO 0'
);
PREPARE jc_cb FROM @sql;
EXECUTE jc_cb;
DEALLOCATE PREPARE jc_cb;

-- A class's helpers (assistant teachers), besides its lead teacher.
CREATE TABLE IF NOT EXISTS junior_church_service_helpers (
    service_id INT NOT NULL,
    user_id    INT NOT NULL,
    PRIMARY KEY (service_id, user_id),
    KEY idx_jc_helper_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
