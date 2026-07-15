-- FCMS module: WCPX — optional post-install SQL
--
-- Run these AFTER running install.sql, but ONLY if you copied the module
-- into /application/modules/wcpx/ by hand (docker cp, rsync, ...) instead
-- of installing it through Admin -> Modules -> Upload.
--
-- Why: the admin-upload flow reads manifest.json and populates FCMS ACL
-- + menu tables automatically. Manual copies skip that flow, so users end
-- up with permission="view" checks failing (menu invisible for everyone)
-- and no UCP / top-nav entries.
--
-- These statements are idempotent — safe to re-run.


-- ---- 1. UCP menu entries (User Control Panel sidebar) --------------------
INSERT IGNORE INTO `menu_ucp` (`name`, `description`, `link`, `icon`, `order`, `group`, `permission`, `permissionModule`)
VALUES
  ('{"english":"Character portability"}',    '{"english":"Import a .wcpx file to create a character on this server."}', 'wcpx/import', 'user-plus',  50, 'account', 'view', 'wcpx'),
  ('{"english":"Character export (.wcpx)"}', '{"english":"Export a character as a signed .wcpx file (portable to other WCPX servers)."}', 'wcpx/export', 'download',   51, 'account', 'view', 'wcpx');


-- ---- 2. Top-nav menu entry (marketing / info page linking to /wcpx/*) ----
-- Adjust parent_id if you don't have a "Get Started" (or similar) dropdown.
-- Set parent_id=NULL to make it a standalone top-nav slot.
INSERT INTO `menu` (`name`, `link`, `type`, `rank`, `specific_rank`, `order`, `permission`, `side`, `dropdown`, `parent_id`)
SELECT * FROM (SELECT
  '{"english":"Character portability"}' AS name,
  'page/portability'                    AS link,
  'top'                                 AS type,
  1                                     AS `rank`,
  0                                     AS specific_rank,
  99                                    AS `order`,
  NULL                                  AS permission,
  'L'                                   AS side,
  0                                     AS dropdown,
  NULL                                  AS parent_id
) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM `menu` WHERE `link`='page/portability');


-- ---- 3. ACL roles (manual-copy only) -------------------------------------
-- The manifest.json defines a "user" role with view/export/import perms.
-- Admin-upload flow inserts these; manual copies must do it here.
-- group_id 2 = Player, 8 = Owner (default FCMS group_ids). Adjust if you
-- renamed / renumbered groups on your instance.
INSERT IGNORE INTO `acl_group_roles` (`group_id`, `role_name`, `module`) VALUES
  (2, 'user', 'wcpx'),
  (8, 'user', 'wcpx');


-- ---- Cleanup ---------------------------------------------------------------
-- After running: FLUSH the FCMS data cache so getUcpMenu + permission
-- lookups pick up the new rows. From the container:
--   rm -rf /var/www/html/writable/cache/data /var/www/html/writable/cache/templates
