<?php
declare(strict_types=1);

// Veritabanı, WebDAV ve Sistem Ayarları
return [
    'db' => [
        'host' => 'localhost',
        'name' => 'VERITABANI_ADI',
        'user' => 'VERITABANI_KULLANICISI',
        'pass' => 'VERITABANI_SIFRESI',
    ],
    'https'     => true,
    // Passkey alan adı (isteğe bağlı; boşsa sitenin açıldığı alan adı). Bu alan adı ve tüm alt alan adları
    // (*.alanadi) aynı passkey'i kullanır. Passkey yalnız HTTPS'te çalışır; Yetkiler sayfasından kapatılabilir.
    // 'passkey_rp_id' => 'ornek.alanadi.com',
    // GitHub webhook (webhook.php) sırrı: en az 20 karakter, GitHub'daki webhook ile aynı. Boşsa webhook kapalı, cron yeter.
    // 'deploy_webhook_secret' => 'GITHUB_WEBHOOK_SIRRI',
    'setup_key' => 'EN_AZ_32_KARAKTERLIK_RASTGELE_BIR_DEGER',

    // Salon ekleme / düzenleme / silme yetkisi olan TEK yönetici hesabının kullanıcı adı.
    // Boş bırakılırsa tüm yöneticiler salon yönetebilir.
    'room_manager' => '',

    // WebDAV Sunucu Entegrasyonu
    // Görseller, Excel raporları ve GeneralLog.txt dosyalarının arka planda aktarılacağı uzak sunucu
    'webdav' => [
        'enabled'  => false, // WebDAV bağlantısını açmak için true yapın
        'base_url' => 'https://dav.ornek.com/remote.php/webdav/', // Uzak WebDAV erişim URL'si
        'username' => 'kullanici_adi', // WebDAV kullanıcı adı
        'password' => 'webdav_sifresi', // WebDAV şifresi
        'root_dir' => 'logs', // Uzak sunucudaki ana klasör adı (/logs/)
    ],
];
