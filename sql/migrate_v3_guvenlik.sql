-- v3 güvenlik yaması: eski rapor şifreleri veritabanında düz metin duruyordu.
-- Yeni sürümü yükledikten HEMEN SONRA ve yeni bir rapor onaylamadan ÖNCE bir kez çalıştırın.
-- Not: Eski raporların şifreleri panelde artık görünmez; gerekirse raporu yeniden talep edin.
UPDATE reports SET file_password = NULL;
