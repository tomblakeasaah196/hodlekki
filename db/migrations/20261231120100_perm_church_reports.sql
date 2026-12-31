-- /db/migrations/20261231120100_perm_church_reports.sql
--
-- Church Reports in the permission matrix (module key 'church_reports'). On
-- day one the Resident Pastor and Assoc. Pastor roles have everything,
-- church-wide; Super Admins pass every check already. Nobody else: give a
-- secretary or the data team access in Roles & permissions.
-- Levels: View = read; Create = start a report; Edit = the worksheet and the
-- AI's words; Delete = remove one; Export = download the PDF.
-- Safe to run twice, portable to MySQL, MariaDB and SQLite.
-- Levels: 1 view, 2 create, 3 edit, 4 delete.

INSERT INTO perm_grants (role_id, seat_key, module_key, level, can_approve, can_export, can_manage, scope, view_scope)
SELECT r.id, '', 'church_reports', 4, 0, 1, 0, 'church', NULL
  FROM roles r
 WHERE r.role_name IN ('Resident_Pastor', 'Assoc_Pastor')
   AND NOT EXISTS (SELECT 1 FROM perm_grants g
                    WHERE g.role_id = r.id AND g.seat_key = '' AND g.module_key = 'church_reports');
