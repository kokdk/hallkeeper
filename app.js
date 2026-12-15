/**
 * Salon Yönetim Sistemi - İstemci Tarafı JavaScript
 */
// Dil: sayfa başında window.I18N/T gömülür (ui.php); yoksa metin olduğu gibi döner
var T = window.T || function (s) { return s; };
document.addEventListener('DOMContentLoaded', function () {
    // ── 0. Sayfa Kaydırma Konumunu Sekme Geçişlerinde Koruma (Scroll Position Persistence) ──
    try {
        const savedScrollY = sessionStorage.getItem('salon_panel_scroll_y');
        if (savedScrollY !== null) {
            sessionStorage.removeItem('salon_panel_scroll_y');
            const targetY = parseInt(savedScrollY, 10);
            if (!isNaN(targetY) && targetY > 50) {
                if ('scrollRestoration' in history) {
                    history.scrollRestoration = 'manual';
                }
                window.scrollTo({ top: targetY, behavior: 'instant' });
                requestAnimationFrame(function () {
                    window.scrollTo({ top: targetY, behavior: 'instant' });
                });
            }
        }
    } catch (e) {}

    document.addEventListener('click', function (e) {
        if (e.defaultPrevented) return; // handled in place, no reload
        const navLink = e.target.closest('.weekday-tabs a, .filter-tabs-wrapper a, .room-selector-scroll a, .btn-today');
        if (navLink) {
            try {
                sessionStorage.setItem('salon_panel_scroll_y', window.scrollY.toString());
            } catch (err) {}
        }
    });

    // ── 0b. Seçili salon/gün şeritte ortada; Salonlar görünümünde geçiş yenilemesiz ──
    function centerActive(scope, smooth) {
        scope.querySelectorAll('.room-selector-scroll, .weekday-tabs').forEach(function (strip) {
            const btn = strip.querySelector('.active');
            if (!btn) return;
            const s = strip.getBoundingClientRect(), b = btn.getBoundingClientRect();
            strip.scrollTo({ left: strip.scrollLeft + (b.left + b.width / 2) - (s.left + s.width / 2), behavior: smooth ? 'smooth' : 'auto' });
        });
    }
    centerActive(document, false);

    let roomsCtrl = null;
    function loadRooms(url, push, toTop) {
        const box = document.getElementById('roomsView');
        if (!box || !window.fetch || !window.DOMParser) { location.href = url; return; }
        if (roomsCtrl) roomsCtrl.abort();
        const ctrl = roomsCtrl = new AbortController();
        const oldStrip = box.querySelector('.room-selector-scroll');
        const oldLeft = oldStrip ? oldStrip.scrollLeft : 0;
        box.style.opacity = '.6';
        fetch(url, { credentials: 'same-origin', signal: ctrl.signal })
            .then(function (res) {
                // Login redirect, 404 (no permission) or error: let the browser load it normally
                if (!res.ok || res.redirected) throw new Error('fallback');
                return res.text();
            })
            .then(function (html) {
                const doc = new DOMParser().parseFromString(html, 'text/html');
                const fresh = doc.getElementById('roomsView');
                if (!fresh) throw new Error('fallback');
                box.innerHTML = fresh.innerHTML;
                box.style.opacity = '';
                if (doc.title) document.title = doc.title;
                const u = new URL(url, location.href);
                // Keep the domain-only address bar (clean_url_js): real address lives in history state
                if (push) history.pushState({ u: u.pathname + u.search }, '', '/');
                const strip = box.querySelector('.room-selector-scroll');
                if (strip) strip.scrollLeft = oldLeft;
                centerActive(box, true);
                if (toTop) box.scrollIntoView({ block: 'start' });
            })
            .catch(function (err) {
                if (err.name === 'AbortError') return;
                try { sessionStorage.setItem('salon_panel_scroll_y', String(window.scrollY)); } catch (_) {}
                location.href = url;
            });
    }

    document.addEventListener('click', function (e) {
        if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        // Before the load event, clean_url_js has not set history state yet: let it reload
        if (document.readyState !== 'complete') return;
        const a = e.target.closest('#roomsView a[href*="v=rooms"]');
        if (!a) return;
        e.preventDefault();
        loadRooms(a.href, true, !a.closest('.room-selector-scroll, .weekday-tabs'));
    }, true);

    window.addEventListener('popstate', function (e) {
        const u = e.state && e.state.u;
        if (typeof u === 'string' && u.indexOf('v=rooms') !== -1 && document.getElementById('roomsView')) loadRooms(u, false);
    });

    // ── 1. Tema Yönetimi (Açık / Koyu) ──
    const htmlEl = document.documentElement;
    const themeBtn = document.getElementById('themeToggle');

    if (themeBtn) {
        themeBtn.addEventListener('click', function () {
            const current = htmlEl.getAttribute('data-theme') || 'light';
            const next = (current === 'dark') ? 'light' : 'dark';

            htmlEl.classList.add('theme-transitioning');
            htmlEl.setAttribute('data-theme', next);
            try {
                localStorage.setItem('salon_panel_theme', next);
            } catch (e) {}

            setTimeout(function () {
                htmlEl.classList.remove('theme-transitioning');
            }, 420);
        });
    }

    // ── 2. Kullanıcı Avatar Dropdown Menüsü ──
    const avatarBtn = document.getElementById('avatarBtn');
    const userMenu = document.getElementById('userMenu');

    if (avatarBtn && userMenu) {
        avatarBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            userMenu.classList.toggle('show');
            avatarBtn.setAttribute('aria-expanded', userMenu.classList.contains('show'));
        });

        document.addEventListener('click', function (e) {
            if (!userMenu.contains(e.target) && !avatarBtn.contains(e.target)) {
                userMenu.classList.remove('show');
                avatarBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // ── 3. Etkinlik / Ders Kartı Detay Modalı ──
    const detailModal = document.getElementById('cardDetailModal');
    const closeDetailModal = document.getElementById('closeDetailModal');
    const btnDetailClose = document.getElementById('btnDetailClose');
    const mHeaderEdit = document.getElementById('mDetailHeaderEdit');
    const mBtnEdit = document.getElementById('mDetailBtnEdit');
    const mBtnTemp = document.getElementById('mDetailBtnTemp');

    function openCardDetail(card) {
        if (!detailModal) return;
        const d = card.dataset;
        document.getElementById('mDetailTitle').textContent = d.title || T('Etkinlik Detayı');
        document.getElementById('mDetailRoom').textContent = d.room || '-';
        document.getElementById('mDetailTime').textContent = d.time || '-';
        document.getElementById('mDetailInstructor').textContent = d.instructor || T('Belirtilmedi');
        document.getElementById('mDetailKind').textContent = d.kind || '-';
        document.getElementById('mDetailDates').textContent = d.dates || '-';
        document.getElementById('mDetailStatus').textContent = d.status || '-';
        
        // Arıza Uyarısı
        const issueRow = document.getElementById('mDetailIssueRow');
        const issueEl = document.getElementById('mDetailIssue');
        if (issueRow && issueEl) {
            if (d.issue && d.issue.trim() !== '') {
                issueEl.textContent = d.issue;
                issueRow.style.display = 'flex';
            } else {
                issueRow.style.display = 'none';
            }
        }

        // Açıklama / Not
        const noteEl = document.getElementById('mDetailNote');
        const noteRow = document.getElementById('mDetailNoteRow');
        if (d.note && d.note.trim() !== '') {
            noteEl.textContent = d.note;
            noteRow.style.display = 'flex';
        } else {
            noteRow.style.display = 'none';
        }

        // Düzenle ve Geçici Değişiklik Butonlarını Ayarla
        const cardId = d.id;
        if (cardId) {
            const editUrl = 'schedule_edit.php?edit=' + cardId;
            if (mHeaderEdit) {
                mHeaderEdit.href = editUrl;
                mHeaderEdit.style.display = 'inline-flex';
            }
            if (mBtnEdit) {
                mBtnEdit.href = editUrl;
                mBtnEdit.style.display = 'inline-flex';
            }
            if (mBtnTemp) {
                mBtnTemp.style.display = 'inline-flex';
                mBtnTemp.onclick = function () {
                    closeCardDetail();
                    window.openTempModal(
                        cardId,
                        d.title || '',
                        d.roomId || 1,
                        d.room || '',
                        d.startTime || '',
                        d.endTime || '',
                        d.hasOverride === '1',
                        d.overrideReason || '',
                        d.overrideAction || 'relocate',
                        d.viewDate || ''
                    );
                };
            }
        } else {
            if (mHeaderEdit) mHeaderEdit.style.display = 'none';
            if (mBtnEdit) mBtnEdit.style.display = 'none';
            if (mBtnTemp) mBtnTemp.style.display = 'none';
        }

        detailModal.classList.add('show');
        detailModal.setAttribute('aria-hidden', 'false');
    }

    function closeCardDetail() {
        if (!detailModal) return;
        detailModal.classList.remove('show');
        detailModal.setAttribute('aria-hidden', 'true');
    }

    // Kartlara tıklama ve klavye Enter dinleyicisi
    document.querySelectorAll('.event-card').forEach(function (card) {
        card.addEventListener('click', function () {
            openCardDetail(card);
        });
        card.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                openCardDetail(card);
            }
        });
    });

    if (closeDetailModal) closeDetailModal.addEventListener('click', closeCardDetail);
    if (btnDetailClose) btnDetailClose.addEventListener('click', closeCardDetail);

    // ── 4. Geçici Değişiklik Modalı (Temporary Relocation / Exception) ──
    const tempModal = document.getElementById('tempMoveModal');
    const closeTempModal = document.getElementById('closeTempModal');
    const closeTempModalBtn = document.getElementById('closeTempModalBtn');

    window.toggleTempActionFields = function () {
        const isCancel = document.getElementById('optCancel')?.checked;
        const relFields = document.getElementById('tempRelocateFields');
        if (relFields) {
            relFields.style.display = isCancel ? 'none' : 'block';
        }
    };

    window.openTempModal = function (schedId, title, roomId, roomName, startTime, endTime, hasOverride, overrideReason, overrideAction, viewDate) {
        if (!tempModal) return;
        // Değişiklik, bakılan günün tarihine uygulanır (eskiden hep bugünün tarihi kalıyordu)
        const dateInput = document.getElementById('tmpDate');
        if (dateInput) dateInput.value = viewDate || dateInput.defaultValue;
        document.getElementById('tmpScheduleId').value = schedId;
        document.getElementById('tmpPreviewTitle').textContent = title || '-';
        document.getElementById('tmpPreviewRoom').textContent = roomName || '-';
        document.getElementById('tmpPreviewTime').textContent = (startTime && endTime) ? (startTime + ' – ' + endTime) : T('Belirtilmemiş');

        const isCancel = (overrideAction === 'cancel');
        const optRel = document.getElementById('optRelocate');
        const optCan = document.getElementById('optCancel');
        if (isCancel && optCan) {
            optCan.checked = true;
        } else if (optRel) {
            optRel.checked = true;
        }
        window.toggleTempActionFields();

        const roomSelect = document.getElementById('tmpNewRoom');
        if (roomSelect && roomId) {
            roomSelect.value = roomId;
        }

        const sInput = document.getElementById('tmpStartTime');
        if (sInput) sInput.value = startTime || '';
        const eInput = document.getElementById('tmpEndTime');
        if (eInput) eInput.value = endTime || '';

        const reasonInput = document.getElementById('tmpReason');
        if (reasonInput) reasonInput.value = overrideReason || '';

        const actionInput = document.getElementById('tmpFormAction');
        if (actionInput) actionInput.value = 'save';

        const btnDelete = document.getElementById('btnDeleteOverride');
        if (btnDelete) {
            btnDelete.style.display = hasOverride ? 'inline-block' : 'none';
        }

        tempModal.classList.add('show');
        tempModal.setAttribute('aria-hidden', 'false');
    };

    window.closeTempModal = function () {
        if (!tempModal) return;
        tempModal.classList.remove('show');
        tempModal.setAttribute('aria-hidden', 'true');
    };

    window.deleteActiveOverride = function () {
        if (!confirm(T('Bu gün için yapılmış geçici değişikliği iptal edip orijinal haftalık programa dönmek istiyor musunuz?'))) return;
        const form = document.getElementById('tempMoveForm');
        const actionInput = document.getElementById('tmpFormAction');
        if (form && actionInput) {
            actionInput.value = 'delete';
            form.submit();
        }
    };

    if (closeTempModal) closeTempModal.addEventListener('click', window.closeTempModal);
    if (closeTempModalBtn) closeTempModalBtn.addEventListener('click', window.closeTempModal);

    // ── 5. Hızlı Salon & Saat Tahsis Formunu Doldurma ──
    window.quickFillAllocation = function (roomId, dateStr, startTime, endTime) {
        const formCard = document.getElementById('quickAllocCard');
        if (formCard) {
            formCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        const rEl = document.getElementById('qaRoomId');
        if (rEl && roomId) rEl.value = roomId;
        const dEl = document.getElementById('qaDate');
        if (dEl && dateStr) dEl.value = dateStr;
        const sEl = document.getElementById('qaStartTime');
        if (sEl && startTime) sEl.value = startTime;
        const eEl = document.getElementById('qaEndTime');
        if (eEl && endTime) eEl.value = endTime;

        const tEl = document.getElementById('qaTitle');
        if (tEl) {
            setTimeout(function () {
                tEl.focus();
            }, 300);
        }
    };

    // Dış alana tıklayınca pencereleri kapatma
    window.addEventListener('click', function (e) {
        if (e.target === detailModal) closeCardDetail();
        if (e.target === tempModal) window.closeTempModal();
        document.querySelectorAll('.modal-backdrop.show').forEach(function (m) {
            if (e.target === m) {
                m.classList.remove('show');
                m.setAttribute('aria-hidden', 'true');
            }
        });
    });

    // ESC tuşuyla pencereleri kapatma
    window.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeCardDetail();
            window.closeTempModal();
            document.querySelectorAll('.modal-backdrop.show').forEach(function (m) {
                m.classList.remove('show');
            });
        }
    });

    // ── 6. Apple Dock Hızlı Arama Butonu Odaklama ──
    const dockSearchBtn = document.getElementById('dockSearchBtn');
    const mainSearchInput = document.getElementById('mainSearchInput');
    if (dockSearchBtn && mainSearchInput) {
        dockSearchBtn.addEventListener('click', function (e) {
            e.preventDefault();
            mainSearchInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
            setTimeout(function () {
                mainSearchInput.focus();
            }, 300);
        });
    }
});

// Sayfa geçişi: tıklar tıklamaz üstte ince yükleme çubuğu + içerik hafifçe solar
(function () {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    var root = document.documentElement;
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        var a = e.target.closest('a[href]');
        if (!a || (a.target && a.target !== '_self') || a.hasAttribute('download')) return;
        var u = new URL(a.href, location.href);
        if (u.origin !== location.origin || (u.pathname === location.pathname && u.search === location.search)) return;
        if (/report_download|image_view|logout/.test(u.pathname) || /sablon=|indir=/.test(u.search)) return;
        if (!document.querySelector('.page-progress')) {
            var bar = document.createElement('div');
            bar.className = 'page-progress';
            document.body.appendChild(bar);
        }
        root.classList.add('is-leaving');
        try { sessionStorage.setItem('pp_arrive', '1'); } catch (_) {}
    });
    try {
        if (sessionStorage.getItem('pp_arrive')) {
            sessionStorage.removeItem('pp_arrive');
            var done = document.createElement('div');
            done.className = 'page-progress is-arriving';
            document.body.appendChild(done);
            done.addEventListener('animationend', function (ev) { if (ev.animationName === 'page-progress-fade') done.remove(); });
        }
    } catch (_) {}
    // Geri tuşuyla dönülünce (önbellekten) eski hali temizle
    window.addEventListener('pageshow', function () { root.classList.remove('is-leaving'); });
})();

// data-once formlar: ilk gönderimden sonra tekrar tıklama yeni istek açmasın (çift rapor talebi)
document.addEventListener('submit', function (e) {
    var f = e.target;
    if (e.defaultPrevented || !f.matches || !f.matches('form[data-once]')) return;
    if (f.dataset.sent) { e.preventDefault(); return; }
    f.dataset.sent = '1';
    // Butonu hemen değil bir sonraki adımda kapat: gönderilen verinin içinden düşmesin
    setTimeout(function () { f.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = true; }); });
});
window.addEventListener('pageshow', function () {
    document.querySelectorAll('form[data-once]').forEach(function (f) {
        delete f.dataset.sent;
        f.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = false; });
    });
});
