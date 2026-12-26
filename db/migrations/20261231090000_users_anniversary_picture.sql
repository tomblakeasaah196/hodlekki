-- /db/migrations/20261231090000_users_anniversary_picture.sql
--
-- The Charis monthly recap kept ONE uploaded portrait per person
-- (users.celebration_picture), so a photo uploaded on a wedding anniversary
-- card also became that person's birthday photo. The anniversary gets its own
-- column; celebration_picture is the birthday portrait from here on.
--
-- Portraits already uploaded are sorted by the month they were uploaded: the
-- recap only ever shows the current month, and the file name carries the
-- upload time (uniqid: celeb_<8 hex digits of Unix time>...).
--   uploaded in the anniversary month   -> the anniversary only, also when the
--                                          birthday is the same month (owner,
--                                          26 Dec 2026)
--   uploaded in the birthday month only -> stays the birthday's
--   neither, or an unreadable name      -> kept on both, as shown today
--   no birthday on file                 -> the anniversary only
--
-- Guarded by information_schema checks and run through PREPARE (plain
-- ;-terminated SQL, no DELIMITER block).

SET @db := DATABASE();

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.columns
      WHERE table_schema = @db AND table_name = 'users' AND column_name = 'celebration_picture') = 1
    AND (SELECT COUNT(*) FROM information_schema.columns
          WHERE table_schema = @db AND table_name = 'users' AND column_name = 'anniversary_picture') = 0,
    'ALTER TABLE users ADD COLUMN anniversary_picture VARCHAR(255) NULL DEFAULT NULL AFTER celebration_picture',
    'DO 0'
);
PREPARE users_anniv_pic FROM @sql;
EXECUTE users_anniv_pic;
DEALLOCATE PREPARE users_anniv_pic;

SET @has := (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = @db AND table_name = 'users' AND column_name = 'anniversary_picture');

-- 1. Everyone with an anniversary and an uploaded portrait: copy it across,
--    unless it was uploaded in their birthday month and not their anniversary's.
SET @sql := IF(@has = 1,
    'UPDATE users
        SET anniversary_picture = celebration_picture
      WHERE anniversary_picture IS NULL
        AND celebration_picture <> ''''
        AND wedding_anniversary IS NOT NULL
        AND NOT (
            dob IS NOT NULL
            AND celebration_picture REGEXP ''/celeb_[0-9a-f]{13}''
            AND MONTH(FROM_UNIXTIME(CONV(LEFT(SUBSTRING_INDEX(celebration_picture, ''/celeb_'', -1), 8), 16, 10))) = MONTH(dob)
            AND MONTH(dob) <> MONTH(wedding_anniversary)
        )',
    'DO 0'
);
PREPARE users_anniv_copy FROM @sql;
EXECUTE users_anniv_copy;
DEALLOCATE PREPARE users_anniv_copy;

-- 2. Uploaded in the anniversary month (or no birthday on file): it was the
--    anniversary's, so take it off the birthday.
--    (Compared as bytes: the two columns may not share a collation.)
SET @sql := IF(@has = 1,
    'UPDATE users
        SET celebration_picture = NULL
      WHERE CAST(anniversary_picture AS BINARY) = CAST(celebration_picture AS BINARY)
        AND wedding_anniversary IS NOT NULL
        AND (
            dob IS NULL
            OR (
                celebration_picture REGEXP ''/celeb_[0-9a-f]{13}''
                AND MONTH(FROM_UNIXTIME(CONV(LEFT(SUBSTRING_INDEX(celebration_picture, ''/celeb_'', -1), 8), 16, 10))) = MONTH(wedding_anniversary)
            )
        )',
    'DO 0'
);
PREPARE users_anniv_clear FROM @sql;
EXECUTE users_anniv_clear;
DEALLOCATE PREPARE users_anniv_clear;
