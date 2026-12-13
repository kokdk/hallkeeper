-- v9: Giriş yapmamış ziyaretçinin görebileceği modüller (tekrar çalıştırılabilir)
CREATE TABLE IF NOT EXISTS guest_access (
  module VARCHAR(30) NOT NULL PRIMARY KEY
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Takvim bugün herkese açık; yükleme sonrası da açık kalsın. Kapatmak için Yetkiler sayfasından işareti kaldırın.
INSERT IGNORE INTO guest_access (module) VALUES ('program');
