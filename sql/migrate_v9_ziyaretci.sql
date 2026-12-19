-- v9: Modules a visitor who is not signed in can see (safe to run again)
CREATE TABLE IF NOT EXISTS guest_access (
  module VARCHAR(30) NOT NULL PRIMARY KEY
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- The calendar is open to everyone today and stays open after the update. To close it, untick it on the Permissions page.
INSERT IGNORE INTO guest_access (module) VALUES ('program');
