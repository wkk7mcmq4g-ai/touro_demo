-- Εργασίες: members of each project (who may see the project and create / change its tasks).
-- Run once in phpMyAdmin on kwi14599_myat, after 2026-10-26_tasks.sql. Only creates a new table and
-- fills it; nothing existing is touched. Admins always see every project and need no rows here.
-- The INSERT keeps today's behaviour: every active Entry user becomes a member of every existing
-- project. Remove people per project afterwards in the app (Έργο → Ρυθμίσεις έργου → Μέλη).

CREATE TABLE IF NOT EXISTS `myat_project_members` (
  `ProjectID` int(11) NOT NULL,
  `Username` varchar(255) NOT NULL COMMENT 'MyAthensTransfersAPP_users.username (office or driver)',
  PRIMARY KEY (`ProjectID`, `Username`),
  KEY `Username` (`Username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `myat_project_members` (`ProjectID`, `Username`)
SELECT p.`ID`, CONVERT(u.`username` USING utf8mb4)
FROM `myat_projects` p
JOIN `MyAthensTransfersAPP_users` u ON u.`groupid` = 'Entry' AND u.`active` = 1 AND IFNULL(u.`username`, '') <> '';
