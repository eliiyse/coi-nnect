-- Retire the former demo accounts on an EXISTING database (run once, in phpMyAdmin > SQL).
--
-- BEFORE running this:
--   1. Sign in and create your own administrator account (Users > Add user, role Administrator).
--   2. Sign out, sign in with that new account and confirm you can open System > Roles.
--
-- What it does:
--   * Targets only the six old demo usernames AND only while they still carry the original
--     demo password hash. An account whose password was changed is left untouched.
--   * Sets them Inactive, replaces the password with an unusable value and removes the
--     security answer. Rows are kept (not deleted) so audit history and created_by /
--     recorded_by references keep their attribution.
--   * Does nothing at all unless a different, Active administrator already exists, so it
--     cannot lock you out.

UPDATE `users`
SET `status`     = 'Inactive',
    `password`   = '!DISABLED',
    `sec_answer` = NULL
WHERE `username` IN ('admin', 'compliance', 'attendance', 'finance', 'audit', 'student')
  AND `password` = '$2y$10$OvtZHNK4e2BdaGpyM7KRMemBEMHwkOStHXny5DTTCT0M8B9Ony8q.'
  AND EXISTS (
        SELECT 1 FROM (
            SELECT u.`id`
            FROM `users` u
            JOIN `roles` r ON r.`id` = u.`role_id`
            WHERE r.`name` = 'admin'
              AND u.`status` = 'Active'
              AND u.`password` <> '$2y$10$OvtZHNK4e2BdaGpyM7KRMemBEMHwkOStHXny5DTTCT0M8B9Ony8q.'
            LIMIT 1
        ) AS real_admin
  );

-- Check the result: the six demo rows should now be Inactive, and your admin Active.
SELECT `id`, `username`, `status`, (`password` = '!DISABLED') AS `disabled`
FROM `users`
ORDER BY `id`;
