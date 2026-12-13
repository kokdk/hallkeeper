-- v6: Derslik notları ve zimmet (anahtar vb. teslim) kayıtları.
-- Yalnız yeni tablo ekler; mevcut verilere dokunmaz, tekrar çalıştırılabilir.
CREATE TABLE IF NOT EXISTS room_notes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  room_id TINYINT UNSIGNED NOT NULL,
  note VARCHAR(500) NOT NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_room (room_id),
  FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE,
  FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS handovers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  room_id TINYINT UNSIGNED NOT NULL,
  teacher VARCHAR(100) NOT NULL,
  item VARCHAR(100) NOT NULL,
  given_on DATE NOT NULL,
  returned_on DATE NULL,
  note VARCHAR(300) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_room_open (room_id, returned_on),
  KEY idx_teacher (teacher),
  FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
