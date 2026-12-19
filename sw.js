// Service worker: only shows phone notifications. It stores no pages and touches no requests.
const tr = new URL(self.location.href).searchParams.get('lang') === 'tr';

self.addEventListener('push', function (e) {
    e.waitUntil(self.registration.showNotification('HallKeeper', {
        body: tr ? 'Yeni rapor talebi var' : 'New report request',
        icon: 'icon-192.png', badge: 'icon-192.png', tag: 'report-request', renotify: true
    }));
});

self.addEventListener('notificationclick', function (e) {
    e.notification.close();
    e.waitUntil(clients.openWindow('reports.php'));
});
