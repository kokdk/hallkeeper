// Passkey (WebAuthn) client: registration on the profile page, sign-in on the sign-in page (button + suggestion above the keyboard).
(function () {
    if (!window.PublicKeyCredential) return;
    var T = window.T || function (s) { return s; };
    var csrf = (document.querySelector('input[name="csrf"]') || {}).value || '';
    var b2a = function (s) { s = s.replace(/-/g, '+').replace(/_/g, '/'); return Uint8Array.from(atob(s), function (c) { return c.charCodeAt(0); }).buffer; };
    var a2b = function (b) { return btoa(String.fromCharCode.apply(null, new Uint8Array(b))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); };
    function post(step, body) {
        return fetch('passkey.php?step=' + step, {method: 'POST', credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf}, body: JSON.stringify(body || {})})
            .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || r.status); return j; }); });
    }
    function show(el, msg) { if (el) { el.textContent = msg; el.hidden = !msg; } }
    function fail(el, e) {
        if (e && (e.name === 'NotAllowedError' || e.name === 'AbortError')) return show(el, '');
        show(el, e && e.message && !/^\d+$/.test(e.message) ? e.message : T('The passkey step could not be completed.'));
    }
    document.querySelectorAll('[data-passkey]').forEach(function (el) { el.hidden = false; });

    // ── Registration (profile) ──
    var add = document.getElementById('pkAddForm');
    if (add) add.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var msg = document.getElementById('pkMsg'), btn = add.querySelector('button');
        btn.disabled = true; show(msg, '');
        post('reg_options').then(function (o) {
            o.challenge = b2a(o.challenge); o.user.id = b2a(o.user.id);
            o.excludeCredentials.forEach(function (c) { c.id = b2a(c.id); });
            return navigator.credentials.create({publicKey: o});
        }).then(function (c) {
            return post('reg_finish', {name: add.elements.pk_name.value, clientDataJSON: a2b(c.response.clientDataJSON),
                attestationObject: a2b(c.response.attestationObject)});
        }).then(function () { location.reload(); })
          .catch(function (e) { fail(msg, e); btn.disabled = false; });
    });

    // ── Sign-in ──
    var btn = document.getElementById('pkLogin');
    if (!btn) return;
    var msg = document.getElementById('pkMsg'), ctl = null;
    function signIn(conditional) {
        if (ctl) ctl.abort();
        ctl = new AbortController();
        var my = ctl;
        return post('login_options').then(function (o) {
            o.challenge = b2a(o.challenge);
            var req = {publicKey: o, signal: my.signal};
            if (conditional) req.mediation = 'conditional';
            return navigator.credentials.get(req);
        }).then(function (c) {
            return post('login_finish', {id: c.id, clientDataJSON: a2b(c.response.clientDataJSON),
                authenticatorData: a2b(c.response.authenticatorData), signature: a2b(c.response.signature),
                userHandle: c.response.userHandle ? a2b(c.response.userHandle) : ''});
        }).then(function () { location.href = 'index.php'; })
          .catch(function (e) { if (my === ctl) fail(msg, e); });
    }
    btn.addEventListener('click', function () { show(msg, ''); signIn(false); });
    // iPhone/Android: tapping the username box suggests a passkey above the keyboard
    if (PublicKeyCredential.isConditionalMediationAvailable) {
        PublicKeyCredential.isConditionalMediationAvailable().then(function (ok) { if (ok) signIn(true); });
    }
})();
