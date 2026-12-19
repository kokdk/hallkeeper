// Phone notifications: the "turn on" bar (every page) and the card on the profile page.
(function () {
    var me = document.currentScript, csrf = me.dataset.csrf;
    var bar = document.getElementById('pushBar'), card = document.getElementById('pushCard');
    var ok = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

    function call(what, data) {
        return fetch('push.php?do=' + what, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(data || {})
        }).then(function (r) { if (!r.ok) throw new Error(what + ' ' + r.status); return r.json(); });
    }
    function say(text, bad) {
        var m = document.getElementById('pushMsg');
        if (m) { m.hidden = false; m.className = 'alert ' + (bad ? 'alert-error' : 'alert-success'); m.textContent = T(text); }
        else if (bad) alert(T(text));
    }
    function show(id, on) { var el = document.getElementById(id); if (el) el.hidden = !on; }
    function worker() { return navigator.serviceWorker.register('sw.js?lang=' + me.dataset.lang).then(function () { return navigator.serviceWorker.ready; }); }
    function bytes(b64) {
        var s = atob(b64.replace(/-/g, '+').replace(/_/g, '/')), a = new Uint8Array(s.length);
        for (var i = 0; i < s.length; i++) a[i] = s.charCodeAt(i);
        return a;
    }
    function state(sub, on) {
        show('pushOn', !on); show('pushOff', on); show('pushTest', on);
        if (bar) bar.hidden = on || Notification.permission === 'denied' || dismissed();
    }
    function dismissed() { try { return localStorage.getItem('hallkeeper_push_later') === '1'; } catch (_) { return false; } }

    function turnOn() {
        // iPhone shows the question only when it is asked directly from the tap
        Notification.requestPermission().then(function (p) {
            if (p !== 'granted') { if (bar) bar.hidden = true; say('Notifications are blocked for this site in the phone settings.', true); return; }
            return Promise.all([worker(), call('key')]).then(function (r) {
                var opt = { userVisibleOnly: true, applicationServerKey: bytes(r[1].key) };
                // An old subscription made with another key cannot be reused
                return r[0].pushManager.subscribe(opt).catch(function () {
                    return r[0].pushManager.getSubscription().then(function (s) { return s && s.unsubscribe(); }).then(function () { return r[0].pushManager.subscribe(opt); });
                });
            }).then(function (sub) {
                return call('on', { endpoint: sub.endpoint }).then(function () { state(sub, true); say('Notifications are on for this device.'); });
            });
        }).catch(function () { say('Notifications could not be turned on. Try again later.', true); });
    }
    function turnOff() {
        navigator.serviceWorker.ready.then(function (w) { return w.pushManager.getSubscription(); }).then(function (sub) {
            if (!sub) return;
            return call('off', { endpoint: sub.endpoint }).then(function () { return sub.unsubscribe(); });
        }).then(function () { state(null, false); say('Notifications are off for this device.'); })
          .catch(function () { say('Something went wrong. Try again later.', true); });
    }
    function test() {
        call('test').then(function (r) { r.sent ? say('Test notification sent.') : say('The test notification could not be sent.', true); })
            .catch(function () { say('The test notification could not be sent.', true); });
    }
    function on(id, fn) { var el = document.getElementById(id); if (el) el.addEventListener('click', fn); }
    on('pushBarOn', turnOn); on('pushOn', turnOn); on('pushOff', turnOff); on('pushTest', test);
    on('pushBarLater', function () { try { localStorage.setItem('hallkeeper_push_later', '1'); } catch (_) {} bar.hidden = true; });

    if (!ok) { show('pushNo', true); return; }
    // Already allowed: renew the worker (language) and ask the server whether this device is still listed
    if (Notification.permission !== 'granted') { state(null, false); return; }
    worker().then(function (w) { return w.pushManager.getSubscription(); }).then(function (sub) {
        if (!sub) return state(null, false);
        return call('state', { endpoint: sub.endpoint }).then(function (r) { state(sub, r.on); });
    }).catch(function () { state(null, false); });
})();
