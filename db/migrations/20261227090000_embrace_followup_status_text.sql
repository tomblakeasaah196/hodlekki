-- 20261227090000_embrace_followup_status_text.sql
-- Embrace "Log the call" offers three outcomes: Completed, Unreachable and
-- In_Progress ("Spoke briefly, needs a second call"). The live
-- embrace_followups.status column (created before db/migrations existed) only
-- held Pending and Completed, so the other two failed with "1265 Data
-- truncated for column 'status'" (monitor problem #136, 13 Dec 2026).
--
-- The list of outcomes lives in code (EMBRACE_LOG_OUTCOMES in
-- includes/embrace_helpers.php), so the column becomes VARCHAR(32), as
-- events.event_category did (20261221090000). Every existing value is kept as
-- text, and the column keeps its NULL / NOT NULL setting. Only an ENUM, or a
-- text column shorter than 32, is changed; anything else, or a missing table,
-- is a no-op rather than a failed deploy.
--
-- Guarded by an information_schema check and run through PREPARE (plain
-- ;-terminated SQL, no DELIMITER block). Re-running the file is a no-op.

SET @db := DATABASE();

SET @sql := (
    SELECT IF(
        COUNT(*) = 1,
        CONCAT('ALTER TABLE embrace_followups MODIFY status VARCHAR(32) ',
               IF(MAX(is_nullable) = 'YES', 'NULL', 'NOT NULL'), ' DEFAULT ''Pending'''),
        'DO 0'
    )
    FROM information_schema.columns
    WHERE table_schema = @db AND table_name = 'embrace_followups' AND column_name = 'status'
      AND (data_type = 'enum' OR (data_type IN ('varchar', 'char') AND character_maximum_length < 32))
);
PREPARE embrace_fu_status FROM @sql;
EXECUTE embrace_fu_status;
DEALLOCATE PREPARE embrace_fu_status;
