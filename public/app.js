(() => {
    'use strict';

    const dialog = document.getElementById('confirm-dialog');
    const optionsDialog = document.getElementById('ticket-options-dialog');
    const ticket = document.querySelector('[data-ticket-poll]');
    const deadlineTimer = ticket?.querySelector('[data-deadline]');
    const deadlineNotice = ticket?.querySelector('[data-deadline-notice]');
    const arrivalHeading = ticket?.querySelector('[data-arrival-heading]');
    const board = document.querySelector('[data-staff-poll]');
    const cancellations = document.querySelector('[data-staff-cancellations]');
    const indicator = document.getElementById('refresh-state');
    const formState = document.getElementById('form-state');
    const terminal = ticket?.dataset.terminal === 'true';
    const registration = document.querySelector('[data-queue-registration]');
    const registrationPoll = registration?.dataset.registrationPoll;
    const registrationPreview = registration?.querySelector('[data-queue-preview]');
    const registrationAvailability = registration?.querySelector('[data-registration-availability]');
    const registrationFeedback = registration?.querySelector('[data-registration-feedback]');
    const registrationDetail = registration?.querySelector('[data-registration-detail]');
    const registrationAlternative = registration?.querySelector('[data-registration-alternative]');
    const registrationStates = Array.from(registration?.querySelectorAll('[data-registration-state]') ?? []);
    let pendingForm = null;
    let pendingSubmitter = null;
    let returnFocus = null;
    let busyForm = null;
    let busyControls = [];
    let recoveryTimer = null;
    let fetching = false;
    let optionsTrigger = null;
    const I18N = window.PBL_I18N || {};
    const t = (key, fallback) => (typeof I18N[key] === 'string' ? I18N[key] : fallback);
    const copyTimers = new WeakMap();
    const SIDEBAR_STATE_KEY = 'pbl_sidebar_collapsed';

    document.querySelectorAll('[data-copy-link][hidden], [data-print-page][hidden]').forEach(button => { button.hidden = false; });

    async function copyText(text) {
        if (navigator.clipboard?.writeText) {
            try {
                await navigator.clipboard.writeText(text);
                return true;
            } catch {
                // Fall back to execCommand when clipboard permission or secure context is unavailable.
            }
        }
        const prevFocus = document.activeElement;
        const area = document.createElement('textarea');
        try {
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.left = '-9999px';
            area.style.top = '0';
            document.body.appendChild(area);
            area.select();
            area.setSelectionRange(0, text.length);
            return document.execCommand('copy');
        } catch {
            return false;
        } finally {
            if (area.parentNode) area.parentNode.removeChild(area);
            if (prevFocus && prevFocus.isConnected && typeof prevFocus.focus === 'function') {
                prevFocus.focus({ preventScroll: true });
            }
        }
    }

    (function setupSidebarToggle() {
        const staffApp = document.querySelector('.staff-app');
        const toggle = document.querySelector('[data-sidebar-toggle]');
        if (!staffApp || !toggle) return;

        const collapsed = () => staffApp.classList.contains('is-sidebar-collapsed');
        const syncToggle = () => {
            const isCollapsed = collapsed();
            const label = isCollapsed
                ? t('sidebar_toggle_show', 'Tampilkan menu navigasi')
                : t('sidebar_toggle_hide', 'Sembunyikan menu navigasi');
            toggle.setAttribute('aria-expanded', String(!isCollapsed));
            toggle.setAttribute('aria-label', label);
            toggle.title = label;
        };

        try {
            if (localStorage.getItem(SIDEBAR_STATE_KEY) === '1') staffApp.classList.add('is-sidebar-collapsed');
        } catch {
            // Storage can be unavailable (private mode, quota); the default state still applies.
        }
        syncToggle();
        requestAnimationFrame(() => staffApp.classList.remove('is-sidebar-init'));

        toggle.addEventListener('click', () => {
            staffApp.classList.toggle('is-sidebar-collapsed');
            try {
                localStorage.setItem(SIDEBAR_STATE_KEY, collapsed() ? '1' : '0');
            } catch {
                // Persisting the state is optional.
            }
            syncToggle();
        });
    })();

    function formatEstimate(snapshot, short = true) {
        if (snapshot.estimate_min === null || snapshot.estimate_max === null) {
            return t('estimate_unavailable', 'Belum tersedia');
        }
        const unit = short ? t('unit_short', 'mnt') : t('unit_long', 'menit');
        if (snapshot.estimate_min === 0 && snapshot.estimate_max === 0) {
            return '0 ' + unit;
        }
        if (snapshot.estimate_min === snapshot.estimate_max) {
            return '± ' + snapshot.estimate_min + ' ' + unit;
        }
        return snapshot.estimate_min + '–' + snapshot.estimate_max + ' ' + unit;
    }

    function setIndicator(message, stale = false) {
        if (!indicator) return;
        indicator.textContent = message;
        indicator.classList.toggle('stale', stale);
    }

    function syncStepper(stepper) {
        const input = stepper.querySelector('input');
        const value = input.valueAsNumber;
        stepper.querySelectorAll('[data-step]').forEach(button => {
            button.disabled = Number.isFinite(value) && (Number(button.dataset.step) < 0
                ? value <= Number(input.min)
                : value >= Number(input.max));
        });
    }

    function restoreSubmission() {
        clearTimeout(recoveryTimer);
        busyControls.forEach(({ button, disabled, text }) => {
            button.disabled = disabled;
            if (text !== null) button.textContent = text;
        });
        busyForm?.removeAttribute('aria-busy');
        busyForm = null;
        busyControls = [];
        document.querySelectorAll('.stepper').forEach(syncStepper);
    }

    document.querySelectorAll('.stepper').forEach(syncStepper);
    document.querySelector('[data-error-summary]')?.focus();

    function syncQueueSelection() {
        if (!registration || registration === busyForm) return;
        const selected = registration.querySelector('[name="queue_type"]:checked')?.value || '';
        if (registrationPreview) registrationPreview.hidden = !selected;
        registration.querySelectorAll('[data-queue-snapshot]').forEach(panel => {
            panel.hidden = panel.dataset.queueSnapshot !== selected;
        });
        const selectedState = registrationStates.find(state => state.dataset.registrationState === selected);
        const blocked = selectedState?.dataset.blocked === 'true';
        const alternative = blocked && registrationStates.find(state => state.dataset.blocked === 'false');
        const status = selectedState?.dataset.status;
        const reason = {
            full: t('reason_full', 'Antrean layanan ini penuh.'),
            eta_limit: t('reason_eta_limit', 'Perkiraan tunggu melebihi batas layanan ini.')
        }[status];
        const message = reason
            ? reason + (alternative ? t('alt_keep_input', ' Isian Anda tetap ada jika beralih layanan.') : t('alt_try_again', ' Coba lagi saat pendaftaran tersedia.'))
            : selectedState?.dataset.message || '';
        let detail = '';
        if (status === 'paused' || status === 'closed') {
            const opReason = selectedState?.dataset.operationReason || '';
            const opNote = selectedState?.dataset.operationNote || '';
            if (opReason) detail = t('reason_prefix', 'Alasan: ') + opReason + '.';
            if (opNote) detail = detail ? detail + ' ' + opNote : opNote;
        } else if (status === 'full' || status === 'eta_limit') {
            detail = selectedState?.dataset.reopenSummary || '';
        }
        if (registrationAvailability) registrationAvailability.hidden = !message;
        if (registrationFeedback && registrationFeedback.textContent.trim() !== message) registrationFeedback.textContent = message;
        if (registrationDetail) {
            registrationDetail.hidden = !detail;
            if (registrationDetail.textContent.trim() !== detail) registrationDetail.textContent = detail;
        }
        if (registrationAlternative) {
            registrationAlternative.hidden = !alternative;
            if (alternative) {
                registrationAlternative.dataset.target = alternative.dataset.registrationState;
                registrationAlternative.textContent = t('choose_service', 'Pilih ') + alternative.dataset.serviceLabel;
            }
        }
        const submit = registration.querySelector('[data-queue-submit]');
        if (!submit) return;
        const blockedLabels = {
            full: t('btn_full', 'Antrean penuh'),
            eta_limit: t('btn_eta_limit', 'Batas perkiraan tunggu terlampaui'),
            paused: t('btn_paused', 'Pendaftaran dijeda')
        };
        submit.disabled = !selected || blocked;
        const label = blocked
            ? (blockedLabels[status] || t('btn_closed', 'Pendaftaran ditutup'))
            : (selected ? submit.dataset.queueSubmit : t('btn_select_first', 'Pilih layanan terlebih dahulu'));
        if (submit.textContent !== label) submit.textContent = label;
    }

    function updateRegistrationStates(services) {
        registrationStates.forEach(label => {
            const state = services?.[label.dataset.registrationState];
            if (typeof state?.blocked !== 'boolean') return;
            label.dataset.blocked = String(state.blocked);
            label.dataset.status = state.status;
            label.dataset.message = state.message;
            label.dataset.operationReason = state.operation_reason || '';
            label.dataset.operationNote = state.operation_note || '';
            label.dataset.reopenSummary = state.reopen_estimate?.summary || '';
            const text = state.label.replace(/^(Pendaftaran|Registration) /, '');
            if (label.textContent !== text) label.textContent = text;
        });
        registration.querySelectorAll('[data-queue-snapshot]').forEach(panel => {
            const estimate = panel.querySelector('[data-registration-estimate]');
            const status = services?.[panel.dataset.queueSnapshot]?.status;
            if (!estimate || !status) return;
            const text = status === 'paused' ? t('paused', 'Dijeda') : status === 'closed' ? t('unavailable', 'Belum tersedia') : estimate.dataset.openEstimate;
            if (estimate.textContent !== text) estimate.textContent = text;
        });
        syncQueueSelection();
    }

    function enableConfirmationButtons() {
        if (!dialog?.showModal) return;
        board?.querySelectorAll('[data-enable-confirmation]').forEach(button => { button.disabled = false; });
    }

    enableConfirmationButtons();
    syncQueueSelection();
    registration?.addEventListener('change', syncQueueSelection);
    registrationAlternative?.addEventListener('click', () => {
        const target = Array.from(registration.querySelectorAll('[name="queue_type"]'))
            .find(radio => radio.value === registrationAlternative.dataset.target);
        if (target) {
            target.focus();
            target.click();
        }
    });

    document.addEventListener('input', event => {
        if (event.target.closest('.stepper')) syncStepper(event.target.closest('.stepper'));
    });

    document.addEventListener('click', event => {
        if (event.target.closest('[data-reset-staff-tab]')) {
            try { sessionStorage.removeItem('staffTab'); } catch {}
        }
        const openOptions = event.target.closest('[data-open-options]');
        if (openOptions && optionsDialog?.showModal) {
            event.preventDefault();
            optionsTrigger = openOptions;
            optionsDialog.showModal();
        }
        if (event.target.closest('[data-close-options]') && optionsDialog?.open) {
            event.preventDefault();
            optionsDialog.close();
        }
        const step = event.target.closest('[data-step]');
        if (step) {
            const input = step.parentElement.querySelector('input');
            const value = Number.parseInt(input.value, 10) || Number(input.min);
            input.value = Math.min(Number(input.max), Math.max(Number(input.min), value + Number(step.dataset.step)));
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }

        const reveal = event.target.closest('[data-password-toggle]');
        if (reveal) {
            const input = document.getElementById(reveal.dataset.passwordToggle);
            const visible = input.type === 'password';
            input.type = visible ? 'text' : 'password';
            reveal.textContent = visible ? 'Sembunyi' : 'Lihat';
            reveal.setAttribute('aria-pressed', String(visible));
            reveal.setAttribute('aria-label', visible ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi');
        }

        if (event.target.closest('[data-close-dialog]')) dialog.close();
        if (event.target.closest('#confirm-submit') && pendingForm) {
            const form = pendingForm;
            const submitter = pendingSubmitter;
            form.dataset.confirmed = 'true';
            dialog.close();
            if (submitter) form.requestSubmit(submitter);
            else form.requestSubmit();
        }
        if (event.target.closest('[data-refresh]')) poll(true);

        if (event.target.closest('[data-print-page]')) {
            window.print();
            return;
        }

        const copyInput = event.target.closest('[data-copy-input]');
        if (copyInput && typeof copyInput.select === 'function') {
            copyInput.select();
        }

        const copyButton = event.target.closest('[data-copy-link]');
        if (copyButton) {
            const target = copyButton.dataset.copyLink === 'current'
                ? location.origin + location.pathname
                : copyButton.dataset.copyLink;
            const container = copyButton.closest('.ticket-copy, .ticket-link-banner, .qr-copy-box');
            const status = container?.querySelector('[data-copy-status]');
            const successText = copyButton.dataset.copyStatusText || t('link_copied_status', 'Tautan tiket berhasil disalin.');
            copyText(target).then(ok => {
                if (ok) {
                    if (!copyButton.dataset.copyDefault) copyButton.dataset.copyDefault = copyButton.textContent;
                    copyButton.textContent = t('link_copied', 'Tautan disalin');
                    clearTimeout(copyTimers.get(copyButton));
                    copyTimers.set(copyButton, setTimeout(() => {
                        if (copyButton.dataset.copyDefault) copyButton.textContent = copyButton.dataset.copyDefault;
                    }, 2500));
                    if (status) {
                        status.classList.remove('is-error');
                        status.textContent = '';
                        status.textContent = successText;
                    }
                } else {
                    const input = container?.querySelector('[data-copy-input]');
                    if (input) {
                        input.focus();
                        input.select();
                    }
                    if (status) {
                        status.classList.add('is-error');
                        status.textContent = '';
                        status.textContent = copyButton.dataset.copyErrorText
                            || (input
                                ? t('link_copy_failed_input', 'Tidak dapat menyalin otomatis. Tautan sudah dipilih; salin dari kolom di atas.')
                                : t('link_copy_failed', 'Tidak dapat menyalin otomatis. Salin tautan dari bilah alamat browser.'));
                    }
                }
            });
        }
    });

    dialog?.addEventListener('close', () => {
        pendingForm = null;
        pendingSubmitter = null;
        if (returnFocus?.isConnected && !returnFocus.disabled) returnFocus.focus();
        returnFocus = null;
    });

    optionsDialog?.addEventListener('close', () => {
        if (optionsTrigger?.isConnected) optionsTrigger.focus();
        optionsTrigger = null;
    });

    document.addEventListener('submit', event => {
        const form = event.target;
        if (form.method.toLowerCase() !== 'post') return;
        if (busyForm) {
            event.preventDefault();
            return;
        }
        if (form.dataset.confirm && !form.dataset.confirmed && typeof dialog?.showModal === 'function') {
            event.preventDefault();
            pendingForm = form;
            pendingSubmitter = event.submitter;
            returnFocus = event.submitter || document.activeElement;
            document.getElementById('confirm-title').textContent = form.dataset.confirm;
            document.getElementById('confirm-copy').textContent = form.dataset.confirmCopy || t('confirm_copy_default', 'Nomor akan keluar dari antrean. Untuk kembali, pelanggan perlu mengambil nomor baru.');
            const confirmation = {
                change: t('confirm_eyebrow_change', 'KONFIRMASI PERUBAHAN'),
                skip: t('confirm_eyebrow_skip', 'KONFIRMASI LEWATI ANTREAN'),
                close: t('confirm_eyebrow_close', 'KONFIRMASI TUTUP LAYANAN'),
                logout: t('confirm_eyebrow_logout', 'KONFIRMASI KELUAR')
            };
            dialog.querySelector('.dialog-eyebrow').textContent = confirmation[form.dataset.confirmKind] || t('confirm_eyebrow_cancel', 'KONFIRMASI PEMBATALAN');
            const confirmButton = document.getElementById('confirm-submit');
            confirmButton.textContent = form.dataset.confirmLabel || t('confirm_btn_default', 'Ya, batalkan');
            confirmButton.classList.toggle('danger', form.dataset.confirmKind !== 'change');
            const reason = form.querySelector('[name="reason"]');
            const note = form.querySelector('[name="note"]');
            const reasonCopy = document.getElementById('confirm-reason');
            reasonCopy.hidden = !reason;
            if (reason) {
                const noteText = note && note.value.trim() ? ' — ' + note.value.trim() : '';
                reasonCopy.textContent = t('confirm_reason_prefix', 'Alasan: ') + reason.selectedOptions[0].textContent + noteText;
            } else {
                reasonCopy.textContent = '';
            }
            dialog.querySelector('[data-close-dialog]').textContent = form.dataset.confirmKind === 'logout'
                ? t('confirm_stay_signed_in', 'Batal')
                : (form.classList.contains('cancel-ticket') ? t('confirm_keep_waiting', 'Tetap menunggu') : t('confirm_back', 'Kembali'));
            dialog.showModal();
            return;
        }

        delete form.dataset.confirmed;
        busyForm = form;
        form.setAttribute('aria-busy', 'true');
        busyControls = Array.from(form.querySelectorAll('button')).map(button => {
            const text = button === event.submitter && button.dataset.loadingLabel ? button.textContent : null;
            const state = { button, disabled: button.disabled, text };
            if (text !== null) button.textContent = button.dataset.loadingLabel;
            button.disabled = true;
            return state;
        });
        if (formState) {
            formState.hidden = false;
            formState.textContent = t('form_processing', 'Permintaan sedang diproses…');
        }
        recoveryTimer = setTimeout(() => {
            restoreSubmission();
            if (formState) formState.textContent = t('form_timeout', 'Respons belum diterima. Periksa koneksi, lalu coba lagi jika halaman belum berpindah.');
        }, 15000);
    });

    function filtersDirty() {
        const filters = board?.querySelector('.filters');
        if (!filters) return false;
        return Array.from(filters.elements).some(input => {
            if (input.tagName === 'INPUT') return input.value !== input.defaultValue;
            if (input.tagName === 'SELECT') {
                const initial = Array.from(input.options).find(option => option.defaultSelected) || input.options[0];
                return input.value !== initial.value;
            }
            return false;
        });
    }

    async function poll(manual = false) {
        const pollingUrl = ticket?.dataset.ticketPoll || board?.dataset.staffPoll || registrationPoll;
        if (!pollingUrl || terminal || busyForm || fetching || document.hidden || dialog?.open || optionsDialog?.open) return;
        if (!navigator.onLine) {
            setIndicator(t('offline', 'Anda sedang offline. Status akan diperbarui setelah tersambung kembali.'), true);
            return;
        }
        fetching = true;
        const refreshButtons = document.querySelectorAll('[data-refresh]');
        refreshButtons.forEach(button => { button.disabled = true; });
        if (manual) setIndicator(t('refreshing', 'Memperbarui status…'));
        try {
            const response = await fetch(pollingUrl, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                cache: 'no-store',
                signal: AbortSignal.timeout(8000)
            });
            if (response.redirected || response.status === 401 || response.status === 419) {
                setIndicator(t('session_expired', 'Sesi berakhir. Muat ulang halaman untuk masuk kembali.'), true);
                return;
            }
            if (!response.ok) throw new Error('Refresh failed');
            const data = await response.json();
            // A pending response must not replace controls opened or edited since fetch began.
            if (busyForm || dialog?.open || optionsDialog?.open) return;
            if (registrationPoll) {
                updateRegistrationStates(data.services);
                return;
            }
            if (data.queue_type !== (ticket || board).dataset.queueType) throw new Error('Queue changed');
            if (ticket) {
                if (data.status !== ticket.dataset.status
                    || data.operation_mode !== ticket.dataset.operationMode
                    || (data.operation_reason_code || '') !== (ticket.dataset.operationReason || '')
                    || (data.operation_note || '') !== (ticket.dataset.operationNote || '')
                    || (data.paused_at || '') !== ticket.dataset.pausedAt) {
                    location.reload();
                    return;
                }
                if (data.status === 'called' && data.operation_mode !== 'paused' && data.deadline !== (deadlineTimer?.dataset.deadline ?? null)) {
                    location.reload();
                    return;
                }
                const write = (selector, value) => {
                    const node = ticket.querySelector(selector);
                    if (node) node.textContent = value;
                };
                write('[data-ahead]', data.snapshot.ahead);
                write('[data-people-ahead]', data.snapshot.people_ahead);
                write('[data-estimate]', data.operation_mode === 'paused' ? t('paused', 'Dijeda') : formatEstimate(data.snapshot, true));
                write('[data-latest-called]', data.snapshot.latest_called || '—');
                write('#near-title', data.snapshot.near_turn ? t('near_turn_title', 'Giliran hampir tiba') : t('watch_title', 'Pantau halaman ini'));
                write('#near-copy', data.snapshot.ahead === 0 ? t('next_copy', 'Anda berikutnya. Tunggu sampai staf memanggil nomor Anda.') : t('watch_copy', 'Biarkan halaman ini terbuka untuk mengetahui kapan nomor Anda dipanggil.'));
            } else {
                const latestCancellation = String(data.latest_cancellation_id ?? '');
                if (cancellations && latestCancellation !== cancellations.dataset.latestId) {
                    cancellations.innerHTML = data.cancellations_html;
                    cancellations.dataset.latestId = latestCancellation;
                }
                if (filtersDirty() || board.contains(document.activeElement)) {
                    if (manual) setIndicator('Pemberitahuan diperbarui. Selesaikan tindakan atau terapkan filter untuk memperbarui daftar.');
                    return;
                }
                const openDetails = new Set(Array.from(board.querySelectorAll('[data-detail-id][open]')).map(detail => detail.dataset.detailId));
                const reasons = new Map(Array.from(board.querySelectorAll('select[name="reason"]')).map(select => [select.id, select.value]));
                const notes = new Map(Array.from(board.querySelectorAll('input[name="note"]')).map(input => [input.id, input.value]));
                board.innerHTML = data.html;
                enableConfirmationButtons();
                board.querySelectorAll('[data-detail-id]').forEach(detail => { detail.open = openDetails.has(detail.dataset.detailId); });
                board.querySelectorAll('select[name="reason"]').forEach(select => {
                    const value = reasons.get(select.id);
                    if (Array.from(select.options).some(option => option.value === value)) select.value = value;
                });
                board.querySelectorAll('input[name="note"]').forEach(input => {
                    if (notes.has(input.id)) input.value = notes.get(input.id);
                });
            }
            setIndicator(t('updated_prefix', '● Diperbarui ') + new Date().toLocaleTimeString(t('locale', 'id-ID'), {
                timeZone: 'Asia/Makassar', hour: '2-digit', minute: '2-digit', second: '2-digit'
            }) + ' WITA');
        } catch {
            setIndicator(t('refresh_failed', 'Pembaruan terputus. Mencoba lagi otomatis; gunakan Perbarui untuk mencoba sekarang.'), true);
        } finally {
            fetching = false;
            refreshButtons.forEach(button => { button.disabled = false; });
        }
    }

    function updateDeadlines() {
        if (!deadlineTimer || !deadlineNotice) return;
        const seconds = Math.ceil((Date.parse(deadlineTimer.dataset.deadline) - Date.now()) / 1000);
        deadlineTimer.textContent = seconds > 0
            ? t('remaining_prefix', 'Sisa waktu ') + Math.floor(seconds / 60) + t('minutes_word', ' menit ') + seconds % 60 + t('seconds_word', ' detik')
            : '';
        let notice = '';
        if (seconds <= 0) notice = t('deadline_expired', 'Waktu habis. Hubungi staf untuk konfirmasi kedatangan.');
        else if (seconds <= 300) notice = t('deadline_warning', 'Sisa waktu 5 menit atau kurang. Segera datang.');
        if (notice !== deadlineNotice.textContent) deadlineNotice.textContent = notice;
        if (arrivalHeading && seconds <= 0 && arrivalHeading.textContent !== t('called_expired_heading', 'Hubungi staf di lokasi')) {
            arrivalHeading.textContent = t('called_expired_heading', 'Hubungi staf di lokasi');
        }
    }

    function setupStaffTabs() {
        const root = document.querySelector('[data-staff-tabs]');
        const tabs = Array.from(document.querySelectorAll('[data-staff-tab]'));
        const panels = root ? Array.from(root.querySelectorAll('[data-tab-panel]')) : [];
        if (!root || tabs.length === 0 || panels.length === 0) return;

        const panelFor = name => panels.find(panel => panel.dataset.tabPanel === name);
        const tabFor = name => tabs.find(tab => tab.dataset.staffTab === name);
        const settingsTabs = tabs.filter(tab => tab.getAttribute('role') === 'tab');

        function activate(name, options = {}) {
            const target = panelFor(name) || panelFor('queue');
            if (!target) return;
            const current = target.dataset.tabPanel;
            const hasActiveSettingsTab = settingsTabs.some(tab => tab.dataset.staffTab === current);
            tabs.forEach(tab => {
                const selected = tab.dataset.staffTab === current;
                if (tab.classList.contains('sidebar-link')) {
                    tab.classList.toggle('nav-active', selected);
                    if (selected) tab.setAttribute('aria-current', 'page');
                    else tab.removeAttribute('aria-current');
                } else {
                    tab.classList.toggle('is-active', selected);
                    tab.setAttribute('aria-selected', String(selected));
                    tab.tabIndex = selected || (!hasActiveSettingsTab && tab === settingsTabs[0]) ? 0 : -1;
                }
            });
            panels.forEach(panel => {
                const active = panel === target;
                panel.hidden = !active;
                if (active && !panel.dataset.revealed) {
                    panel.dataset.revealed = 'true';
                    panel.querySelectorAll('details.settings-panel').forEach(details => { details.open = true; });
                }
            });
            try { sessionStorage.setItem('staffTab', current); } catch {}
            if (options.updateHash !== false) history.replaceState(null, '', '#' + current);
            if (options.focus) tabFor(current)?.focus();
        }

        tabs.forEach((tab, index) => {
            tab.addEventListener('click', event => {
                if (tab.tagName === 'A') {
                    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return;
                    event.preventDefault();
                }
                activate(tab.dataset.staffTab);
            });
            tab.addEventListener('keydown', event => {
                let next = null;
                if (event.key === 'ArrowDown' || event.key === 'ArrowRight') next = (index + 1) % tabs.length;
                else if (event.key === 'ArrowUp' || event.key === 'ArrowLeft') next = (index - 1 + tabs.length) % tabs.length;
                else if (event.key === 'Home') next = 0;
                else if (event.key === 'End') next = tabs.length - 1;
                if (next === null) return;
                event.preventDefault();
                activate(tabs[next].dataset.staffTab, { focus: true });
            });
        });

        const hash = location.hash.replace(/^#/, '');
        const serverTab = root.dataset.initialTab;
        let stored = '';
        try { stored = sessionStorage.getItem('staffTab') || ''; } catch {}
        const initial = (serverTab && serverTab !== 'queue' && panelFor(serverTab))
            ? serverTab
            : (panelFor(hash) ? hash
                : (panelFor(stored) ? stored : 'queue'));
        activate(initial, { updateHash: false });
    }

    setupStaffTabs();

    if (deadlineTimer) {
        updateDeadlines();
        setInterval(updateDeadlines, 1000);
    }
    if ((ticket || board || registrationPoll) && !terminal) {
        setInterval(poll, registrationPoll ? 10000 : 5000);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
        window.addEventListener('online', () => poll(true));
        window.addEventListener('offline', () => setIndicator(t('offline', 'Anda sedang offline. Status akan diperbarui setelah tersambung kembali.'), true));
    }
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        restoreSubmission();
        syncQueueSelection();
        if (formState) formState.hidden = true;
        poll();
    });
})();
