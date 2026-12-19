<?php
declare(strict_types=1);

// Part of the Turkish language option: words that mark sections in Turkish weekly reports (see weekly_report.php).
return [
    'words' => [
        'done'    => ['olumlu', 'yapılan', 'tamamlan', 'gerçekleş', 'başarı'],
        'partial' => ['yarım', 'devam eden', 'süren', 'kısmen'],
        'notdone' => ['yapılma', 'yapılama', 'ertelen', 'iptal', 'gerçekleşme'],
        'issues'  => ['aksaklık', 'sorun', 'arıza', 'olumsuz'],
    ],
    // regular expression parts
    'heading' => 'başlık|konu ?başlığı',
    'period'  => 'rapor\s*dönemi',
    'plan'    => 'haftalık\s+plan|bu\s+hafta\s+yapılacak',
];
