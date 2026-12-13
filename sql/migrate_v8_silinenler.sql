-- v8: Silinenler (çöp kutusu)
-- Silinen etkinlik, arıza, derslik notu ve zimmet kayıtları burada saklanır.
-- data: silinen satırın ve bağlı satırlarının (erteleme, fotoğraf kaydı) JSON kopyası.
CREATE TABLE IF NOT EXISTS trash (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  kind ENUM('schedule','incident','room_note','handover') NOT NULL,
  row_id INT UNSIGNED NOT NULL,
  title VARCHAR(255) NOT NULL,
  data LONGTEXT NOT NULL,
  deleted_by INT UNSIGNED NULL,
  deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_kind (kind, deleted_at),
  CONSTRAINT trash_user_fk FOREIGN KEY (deleted_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
