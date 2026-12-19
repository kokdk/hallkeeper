-- v7: Hidden permissions per module. Only records that differ from the default are kept;
-- without a row the current behaviour applies. Existing data is not touched, safe to run again.
CREATE TABLE IF NOT EXISTS user_permissions (
  user_id INT UNSIGNED NOT NULL,
  perm VARCHAR(40) NOT NULL,
  allowed TINYINT(1) NOT NULL,
  PRIMARY KEY (user_id, perm),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
