-- 20261229090000_junior_church_visitors_reminders.sql
-- Consolidated attendance (owner, 25 Dec 2026): Junior Church joins the main
-- church figures. A class gets a count of visiting children who are not
-- registered (NULL = not entered, 0 = entered, none came), and each Sunday's
-- "take attendance" reminder is recorded so it is sent once. Code:
-- includes/junior_church.php, which reads the column through a readiness
-- check, so the pages work before this file runs.
--
-- junior_church_services predates db/migrations/: the column is added only
-- when the table exists and the column does not (as in 20261228090000).

SET @db := DATABASE();

-- junior_church_services.visitor_count
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = @db AND table_name = 'junior_church_services') = 1
    AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = @db AND table_name = 'junior_church_services' AND column_name = 'visitor_count') = 0,
    'ALTER TABLE junior_church_services ADD COLUMN visitor_count SMALLINT UNSIGNED NULL DEFAULT NULL',
    'DO 0'
);
PREPARE jc_vc FROM @sql;
EXECUTE jc_vc;
DEALLOCATE PREPARE jc_vc;

-- One row per reminder sent: 'morning' (09:00) and 'noon' (12:00, only when attendance is not taken).
CREATE TABLE IF NOT EXISTS junior_church_reminders (
    remind_on DATE        NOT NULL,
    kind      VARCHAR(16) NOT NULL,
    people    INT         NOT NULL DEFAULT 0,
    sent_at   DATETIME    NOT NULL,
    PRIMARY KEY (remind_on, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
