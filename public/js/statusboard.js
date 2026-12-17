/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12 — Frontend Controller
 *
 * Features:
 * 1. Global critical banner across GLPI
 * 2. Self-Service / Central home widget fallback
 * 3. Live category alert detection on:
 *    - Standard Ticket form (front/ticket.form.php)
 *    - Simplified / Self-Service Ticket form (front/helpdesk.public.php)
 *    - Native GLPI 12 Forms ([data-glpi-form-renderer], /Form/Render/{id})
 * 4. Configurable behavior per notice: informative / confirm / block
 * 5. One-click "Me avise quando normalizar" subscription handler
 * -------------------------------------------------------------------------
 */

(function () {
    'use strict';

    if (window.GlpiStatusboardLoaded) {
        return;
    }
    window.GlpiStatusboardLoaded = true;

    const pluginBaseUrl = detectPluginBaseUrl();
    if (!pluginBaseUrl) {
        return;
    }

    const activeAlertsByForm = new WeakMap();
    const confirmedByForm = new WeakMap();
    const fieldDebounceTimers = new WeakMap();
    const lastAlertKeyByField = new WeakMap();
    const formCategoryQuestionIds = new Set();
    const formCategoryQuestionUuids = new Set();
    let activeModalEl = null;
    const i18n = {
        statusboard: 'Statusboard',
        view_full_board: 'View full board',
        view_alert: 'View alert',
        active_notice: 'Active notice:',
        active_notices: 'active notices:',
        creation_blocked: 'Creation blocked:',
        confirm_pending: 'Confirmation required:',
        confirmed_label: 'Acknowledged:',
        modal_title_single: 'Active notice for the selected category',
        modal_title_multi: 'Active notices for this category',
        modal_subtitle: 'Please review the information below before creating your ticket.',
        pre_notice_badge: 'Scheduled maintenance starting soon',
        latest_update: 'Latest update',
        severity: 'Severity',
        start: 'Start',
        eta: 'ETA',
        ref: 'Ref.',
        notify_me: 'Notify me when resolved',
        subscribed: 'Subscribed',
        block_title: 'Ticket creation is blocked for this category',
        block_desc: 'Our team is already working on this incident/maintenance. Click "Notify me when resolved" above to be notified automatically once service is restored.',
        block_close: 'Understood (close alert)',
        bypass_title: 'Technician Mode (Bypass):',
        bypass_desc: 'this category is blocked for end users due to an active notice, but your profile is allowed to proceed.',
        bypass_continue: 'Proceed (Technician Mode)',
        confirm_checkbox: 'I acknowledge the active notice above and still need to open this ticket.',
        confirm_continue: 'Acknowledge and continue',
        close: 'Close',
        continue_opening: 'Understood, continue',
        view_board_btn: 'Open Statusboard',
        submit_blocked_tip: 'Ticket creation is blocked due to an active notice for this category.',
        submit_confirm_tip: 'Open the alert and acknowledge it before submitting the ticket.'
    };

    function mergeI18n(dict) {
        if (dict && typeof dict === 'object') {
            Object.assign(i18n, dict);
        }
    }

    function detectPluginBaseUrl() {
        const script = document.currentScript || document.querySelector('script[src*="statusboard/js/statusboard.js"]');
        if (script && script.src) {
            try {
                const url = new URL(script.src, window.location.origin);
                const path = url.pathname.replace(/\/js\/statusboard\.js.*$/, '');
                if (path) {
                    return path;
                }
            } catch (e) {
                // fallback below
            }
        }
        const root = (window.CFG_GLPI && window.CFG_GLPI.root_doc) ? window.CFG_GLPI.root_doc : '';
        return root + '/plugins/statusboard';
    }

    function getCsrfToken() {
        const meta = document.querySelector('meta[property="glpi:csrf_token"]');
        if (meta && meta.getAttribute('content')) {
            return meta.getAttribute('content');
        }
        const input = document.querySelector('input[name="_glpi_csrf_token"]');
        return input ? input.value : '';
    }

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str == null ? '' : String(str);
        return div.innerHTML;
    }

    async function apiGet(path) {
        const res = await fetch(pluginBaseUrl + path, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        });
        if (!res.ok) {
            throw new Error('HTTP ' + res.status);
        }
        return res.json();
    }

    async function apiPost(path, body) {
        const headers = {
            'Accept': 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
        };
        const csrf = getCsrfToken();
        if (csrf) {
            headers['X-Glpi-Csrf-Token'] = csrf;
        }
        const res = await fetch(pluginBaseUrl + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers,
            body: body ? JSON.stringify(body) : '{}'
        });
        return res.json();
    }

    /* =====================================================================
     * 1. SELF-SERVICE TOP NAVBAR ENTRY & HOME WIDGET
     * ===================================================================== */
    async function enhanceSelfServiceNavbar() {
        const navList = document.querySelector('ul.navbar-nav[id^="menu_"], header .navbar-nav, nav.navbar .navbar-nav');
        if (!navList) {
            return;
        }

        // Only apply on Self-Service topbar (contains Helpdesk / ServiceCatalog / FAQ links, not central sidebar)
        const isSelfServiceNav = Boolean(
            navList.querySelector('a[href*="/Helpdesk"], a[href*="/ServiceCatalog"], a[href*="helpdesk.public.php"], a[href*="helpdesk.faq.php"]')
        );
        if (!isSelfServiceNav) {
            return;
        }

        const boardHref = pluginBaseUrl + '/board';
        let boardLink = navList.querySelector('a[href*="/statusboard/board"]');

        if (!boardLink) {
            const sampleLink = navList.querySelector('a.nav-link');
            const li = document.createElement('li');
            li.className = 'nav-item';

            boardLink = document.createElement('a');
            boardLink.className = sampleLink ? sampleLink.className.replace(/\bactive\b/g, '').trim() : 'nav-link';
            boardLink.href = boardHref;
            if (window.location.pathname.includes('/statusboard/board')) {
                boardLink.classList.add('active');
            }
            boardLink.innerHTML = `
                <i class="ti ti-broadcast me-1"></i>
                <span class="nav-link-title">${escapeHtml(i18n.statusboard)}</span>
            `;

            li.appendChild(boardLink);
            navList.appendChild(li);
        }

        // Add subtle active-notices badge on the navbar link if there are active notices
        try {
            const data = await apiGet('/api/central-widget');
            mergeI18n(data && data.i18n);
            const activeCount = (data && Array.isArray(data.notices))
                ? data.notices.filter(n => n.status === 'active').length
                : 0;

            if (activeCount > 0 && !boardLink.querySelector('.js-sb-nav-badge')) {
                const badge = document.createElement('span');
                badge.className = 'badge bg-red text-white ms-1 js-sb-nav-badge';
                badge.textContent = String(activeCount);
                boardLink.appendChild(badge);
            }
        } catch (err) {
            // ignore
        }
    }

    async function maybeInjectSelfServiceWidget() {
        const path = window.location.pathname;
        const isHome = (path.includes('helpdesk.public.php') && !window.location.search.includes('create_ticket=1'))
            || path.includes('/ServiceCatalog')
            || /\/Helpdesk\/?$/i.test(path);

        if (!isHome || document.querySelector('[data-statusboard-central-widget]')) {
            return;
        }

        try {
            const data = await apiGet('/api/central-widget');
            mergeI18n(data && data.i18n);
            if (!data || !Array.isArray(data.notices) || !data.notices.length) {
                return;
            }

            const wrapper = document.createElement('div');
            wrapper.className = 'container-xl mt-3';
            wrapper.innerHTML = renderCentralWidgetHtml(data);

            const target = document.querySelector('.helpdesk-tiles, .tiles-container')?.parentElement
                || document.querySelector('.page-body')
                || document.querySelector('main');
            if (target) {
                target.prepend(wrapper);
            }
        } catch (err) {
            // ignore
        }
    }

    function renderCentralWidgetHtml(data) {
        const itemsHtml = data.notices.map(notice => {
            const cats = (notice.categories || [])
                .map(c => `<span class="badge bg-secondary-lt me-1">${escapeHtml(c.name)}</span>`)
                .join('');

            const subBtn = (notice.allow_subscriptions && notice.status !== 'resolved')
                ? `<button type="button"
                           class="btn btn-sm ${notice.is_subscribed ? 'btn-success text-white' : 'statusboard-btn-navy'} js-statusboard-subscribe"
                           data-notice-id="${notice.id}"
                           data-subscribed="${notice.is_subscribed ? '1' : '0'}">
                       <i class="ti ${notice.is_subscribed ? 'ti-bell-check' : 'ti-bell-ringing'} me-1"></i>
                       <span class="js-sub-label">${escapeHtml(notice.is_subscribed ? i18n.subscribed : i18n.notify_me)}</span>
                   </button>`
                : '';

            return `
                <div class="list-group-item">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                        <div>
                            <span class="badge bg-${escapeHtml(notice.severity_color)} text-white me-1">
                                <i class="${escapeHtml(notice.type_icon)} me-1"></i>${escapeHtml(notice.notice_type_label)}
                            </span>
                            <a href="${escapeHtml(notice.board_url)}" class="fw-semibold text-reset">${escapeHtml(notice.name)}</a>
                            ${cats ? `<div class="mt-1">${cats}</div>` : ''}
                        </div>
                        <div class="d-flex flex-column align-items-end gap-1">
                            ${notice.date_end_fmt ? `<span class="text-muted small"><i class="ti ti-clock me-1"></i>${escapeHtml(i18n.eta)}: ${escapeHtml(notice.date_end_fmt)}</span>` : ''}
                            ${subBtn}
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        return `
            <div class="row mb-3" data-statusboard-central-widget="1">
                <div class="col-12">
                    <div class="statusboard-central-widget card shadow-sm">
                        <div class="card-header d-flex justify-content-between align-items-center py-2">
                            <div class="d-flex align-items-center gap-2">
                                <i class="ti ti-broadcast fs-3" style="color: var(--glpi-mainmenu-bg, #2f3f64);"></i>
                                <h3 class="card-title mb-0">${escapeHtml(data.board_title || i18n.statusboard)}</h3>
                                <span class="badge bg-red text-white">${data.notices.length}</span>
                            </div>
                            <a href="${escapeHtml(data.board_url)}" class="btn btn-sm statusboard-btn-navy">
                                ${escapeHtml(i18n.view_full_board)} <i class="ti ti-arrow-right ms-1"></i>
                            </a>
                        </div>
                        <div class="list-group list-group-flush">${itemsHtml}</div>
                    </div>
                </div>
            </div>
        `;
    }

    /* =====================================================================
     * 3. CATEGORY ALERT DETECTION (TICKET + SELF-SERVICE + NATIVE GLPI 12 FORMS)
     * ===================================================================== */
    function isTicketCategoryField(el) {
        if (!el || !el.name) {
            return false;
        }
        if (el.name === 'itilcategories_id' || el.name === 'itilcategories_id[]') {
            return true;
        }

        // Native GLPI 12 Forms: check matched question IDs or UUIDs against all EndUserInputNameProvider formats
        if (formCategoryQuestionIds.size > 0 || formCategoryQuestionUuids.size > 0) {
            const name = String(el.name);
            const questionWrapper = el.closest('[data-glpi-form-renderer-id], [data-glpi-form-renderer-uuid], [data-glpi-form-renderer-question]');

            for (const qid of formCategoryQuestionIds) {
                const qidRegex = new RegExp('(^|[\\[_-])' + qid + '($|[\\]_-])');
                if (
                    name === qid
                    || name.startsWith(qid + '[')
                    || name.startsWith('answers_' + qid)
                    || name.includes('[' + qid + ']')
                    || qidRegex.test(name)
                    || el.dataset.glpiFormQuestionId === qid
                    || (questionWrapper && questionWrapper.getAttribute('data-glpi-form-renderer-id') === qid)
                ) {
                    // Ignore auxiliary hidden fields like itemtype; only watch the dropdown/items_id value
                    if (!name.includes('[itemtype]') && el.type !== 'hidden') {
                        return true;
                    }
                    if (name.includes('[items_id]')) {
                        return true;
                    }
                }
            }
            for (const quuid of formCategoryQuestionUuids) {
                if (
                    name.includes(quuid)
                    || el.dataset.glpiFormQuestionUuid === quuid
                    || (questionWrapper && questionWrapper.getAttribute('data-glpi-form-renderer-uuid') === quuid)
                ) {
                    if (!name.includes('[itemtype]') && el.type !== 'hidden') {
                        return true;
                    }
                }
            }
        }

        // Heuristic fallback for native Form dropdowns pointing to ITILCategory
        const form = el.closest('[data-glpi-form-renderer], form');
        if (form && el.tagName === 'SELECT') {
            const ajaxUrl = el.dataset.ajaxUrl || el.getAttribute('data-url') || '';
            const itemtype = el.dataset.itemtype || el.getAttribute('data-glpi-itemtype') || '';
            if (itemtype === 'ITILCategory' || ajaxUrl.includes('ITILCategory')) {
                return true;
            }
            const siblingItemtype = el.parentElement && el.parentElement.querySelector('input[type="hidden"][name$="[itemtype]"]');
            if (siblingItemtype && siblingItemtype.value === 'ITILCategory') {
                return true;
            }
            const questionWrapper = el.closest('[data-glpi-form-renderer-question], [data-glpi-form-renderer-id]');
            if (questionWrapper) {
                const qType = questionWrapper.getAttribute('data-glpi-form-question-itemtype') || '';
                if (qType === 'ITILCategory') {
                    return true;
                }
            }
        }

        return false;
    }

    async function discoverNativeFormCategoryQuestions() {
        const formRenderer = document.querySelector('[data-glpi-form-renderer]');
        const match = window.location.pathname.match(/\/Form\/Render\/(\d+)/i);
        const hiddenFormId = document.querySelector('input[name="forms_id"], input[name="forms_forms_id"]');
        const formId = match
            ? parseInt(match[1], 10)
            : (hiddenFormId ? parseInt(hiddenFormId.value, 10) : 0);

        if (!formRenderer && !formId) {
            return;
        }

        if (formId > 0) {
            try {
                const data = await apiGet('/api/form-category-questions/' + formId);
                if (data && data.enabled && Array.isArray(data.questions)) {
                    data.questions.forEach(q => {
                        if (q.id) formCategoryQuestionIds.add(String(q.id));
                        if (q.uuid) formCategoryQuestionUuids.add(String(q.uuid));
                    });
                }
            } catch (err) {
                // ignore if forms endpoint not applicable
            }
        }

        scanExistingCategoryFields();
    }

    function getFormContextParams(form) {
        const params = new URLSearchParams();
        if (form) {
            const entEl = form.querySelector('[name="entities_id"]');
            if (entEl && entEl.value !== '') {
                params.set('entities_id', entEl.value);
            }
            const locEl = form.querySelector('[name="locations_id"]');
            if (locEl && locEl.value && parseInt(locEl.value, 10) > 0) {
                params.set('locations_id', locEl.value);
            }
        }
        return params.toString();
    }

    function extractCategoryId(el) {
        const raw = el.value;
        if (!raw) {
            return 0;
        }
        if (typeof raw === 'string') {
            const trimmed = raw.trim();
            // JSON format like {"itemtype":"ITILCategory","items_id":42}
            if (trimmed.startsWith('{')) {
                try {
                    const parsed = JSON.parse(trimmed);
                    return parseInt(parsed.items_id || parsed.id || 0, 10) || 0;
                } catch (e) {
                    return 0;
                }
            }
            // Prefixed format like ITILCategory_42 or ITILCategory-42
            const prefixed = trimmed.match(/ITILCategory[_-](\d+)/i);
            if (prefixed) {
                return parseInt(prefixed[1], 10) || 0;
            }
        }
        return parseInt(raw, 10) || 0;
    }

    function scheduleCategoryCheck(fieldEl) {
        if (!fieldEl) {
            return;
        }
        const prev = fieldDebounceTimers.get(fieldEl);
        if (prev) {
            clearTimeout(prev);
        }
        const timer = setTimeout(() => {
            fieldDebounceTimers.delete(fieldEl);
            handleCategoryChange(fieldEl);
        }, 80);
        fieldDebounceTimers.set(fieldEl, timer);
    }

    async function handleCategoryChange(fieldEl) {
        const form = fieldEl.closest('form');
        const categoryId = extractCategoryId(fieldEl);

        if (!categoryId || categoryId <= 0) {
            clearCategoryAlert(fieldEl, form);
            return;
        }

        const qs = getFormContextParams(form);
        const url = '/api/category-alerts/' + categoryId + (qs ? '?' + qs : '');

        try {
            const data = await apiGet(url);
            mergeI18n(data && data.i18n);
            if (!data || !Array.isArray(data.notices) || !data.notices.length) {
                clearCategoryAlert(fieldEl, form);
                return;
            }

            renderCategoryAlert(fieldEl, form, data);
        } catch (err) {
            clearCategoryAlert(fieldEl, form);
        }
    }

    function getAlertMountPoint(fieldEl) {
        return fieldEl.closest('.form-field, .field_container, [data-glpi-form-renderer-question], [data-glpi-form-renderer-id], .mb-3, td')
            || fieldEl.parentElement;
    }

    function clearCategoryAlert(fieldEl, form) {
        lastAlertKeyByField.delete(fieldEl);
        const mount = getAlertMountPoint(fieldEl);
        if (mount && mount.parentElement) {
            const existing = mount.parentElement.querySelector(
                '.statusboard-category-pill[data-for-field="' + CSS.escape(fieldEl.name) + '"], ' +
                '.statusboard-category-alerts[data-for-field="' + CSS.escape(fieldEl.name) + '"]'
            );
            if (existing) {
                existing.remove();
            }
        }
        if (form) {
            activeAlertsByForm.delete(form);
            confirmedByForm.delete(form);
            removeConfirmedHiddenInput(form);
            setFormSubmitState(form, false, '');
        }
        closeAlertModal();
    }

    function removeConfirmedHiddenInput(form) {
        if (!form) return;
        const hidden = form.querySelector('input.js-statusboard-confirmed-hidden');
        if (hidden) {
            hidden.remove();
        }
    }

    function setConfirmedHiddenInput(form, confirmed) {
        if (!form) return;
        removeConfirmedHiddenInput(form);
        if (confirmed) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'plugin_statusboard_confirmed';
            input.value = '1';
            input.className = 'js-statusboard-confirmed-hidden';
            form.appendChild(input);
        }
    }

    function closeAlertModal() {
        if (activeModalEl) {
            activeModalEl.remove();
            activeModalEl = null;
            document.body.style.overflow = '';
        }
    }

    function getTopSeverityColor(notices) {
        const order = { red: 5, orange: 4, yellow: 3, azure: 2, blue: 1, cyan: 1 };
        let best = 'blue';
        let bestRank = 0;
        (notices || []).forEach(n => {
            const col = n.severity_color || 'blue';
            const rank = order[col] || 1;
            if (rank > bestRank) {
                bestRank = rank;
                best = col;
            }
        });
        return best;
    }

    function renderCategoryAlert(fieldEl, form, data) {
        const alertKey = String(data.category_id) + ':' + data.notices.map(n => n.id + '_' + n.ticket_behavior).join(',');
        const shouldAutoOpen = lastAlertKeyByField.get(fieldEl) !== alertKey;

        const mount = getAlertMountPoint(fieldEl);
        if (mount && mount.parentElement) {
            const existing = mount.parentElement.querySelector(
                '.statusboard-category-pill[data-for-field="' + CSS.escape(fieldEl.name) + '"]'
            );
            if (existing) {
                existing.remove();
            }
        }

        lastAlertKeyByField.set(fieldEl, alertKey);

        const behavior = data.effective_behavior || 'informative';
        const canBypass = Boolean(data.can_bypass_block);
        const topColor = getTopSeverityColor(data.notices);

        if (form) {
            activeAlertsByForm.set(form, data);
            if (shouldAutoOpen) {
                confirmedByForm.set(form, false);
                setConfirmedHiddenInput(form, false);
            }
        }

        const isConfirmed = form ? Boolean(confirmedByForm.get(form)) : false;
        applyFormBehaviorState(form, behavior, canBypass, isConfirmed);

        // Render compact 1-line inline indicator right under Category field so sidebar stays clean
        const pill = document.createElement('div');
        pill.className = 'statusboard-category-pill sb-sev-' + escapeHtml(topColor);
        pill.setAttribute('data-for-field', fieldEl.name);
        pill.setAttribute('role', 'status');

        const count = data.notices.length;
        const firstTitle = data.notices[0] ? data.notices[0].name : i18n.active_notice;
        const statusPrefix = (behavior === 'block' && !canBypass)
            ? '<i class="ti ti-ban text-danger"></i><strong>' + escapeHtml(i18n.creation_blocked) + '</strong>'
            : (behavior === 'confirm' && !canBypass && !isConfirmed)
                ? '<i class="ti ti-alert-triangle text-warning"></i><strong>' + escapeHtml(i18n.confirm_pending) + '</strong>'
                : '<i class="ti ti-broadcast text-primary"></i><strong>' + (count > 1 ? count + ' ' + escapeHtml(i18n.active_notices) : escapeHtml(i18n.active_notice)) + '</strong>';

        pill.innerHTML = `
            <div class="statusboard-category-pill-text" title="${escapeHtml(firstTitle)}">
                ${statusPrefix}
                <span>${escapeHtml(firstTitle)}${count > 1 ? ' (+' + (count - 1) + ')' : ''}</span>
            </div>
            <button type="button" class="btn btn-sm statusboard-btn-navy py-0 px-2 js-statusboard-reopen-modal">
                ${escapeHtml(i18n.view_alert)}
            </button>
        `;

        pill.querySelector('.js-statusboard-reopen-modal').addEventListener('click', () => {
            openAlertModal(fieldEl, form, data);
        });

        if (mount) {
            mount.insertAdjacentElement('afterend', pill);
        }

        if (shouldAutoOpen) {
            openAlertModal(fieldEl, form, data);
        }
    }

    function applyFormBehaviorState(form, behavior, canBypass, isConfirmed) {
        if (!form) {
            return;
        }
        if (behavior === 'block' && !canBypass) {
            setFormSubmitState(form, true, i18n.submit_blocked_tip);
        } else if (behavior === 'confirm' && !canBypass && !isConfirmed) {
            setFormSubmitState(form, true, i18n.submit_confirm_tip);
        } else {
            setFormSubmitState(form, false, '');
        }
    }

    function openAlertModal(fieldEl, form, data) {
        closeAlertModal();

        const behavior = data.effective_behavior || 'informative';
        const canBypass = Boolean(data.can_bypass_block);
        const topColor = getTopSeverityColor(data.notices);
        const isConfirmed = form ? Boolean(confirmedByForm.get(form)) : false;

        const cardsHtml = data.notices.map(notice => {
            const preBadge = notice.is_pre_notice
                ? `<span class="badge bg-azure-lt ms-1">${escapeHtml(i18n.pre_notice_badge)}</span>`
                : '';

            const latestHtml = notice.latest_update
                ? `<div class="statusboard-alert-latest">
                       <strong>${escapeHtml(i18n.latest_update)} (${escapeHtml(notice.latest_update.status_label)} · ${escapeHtml(notice.latest_update.date_fmt)}):</strong>
                       ${escapeHtml(notice.latest_update.content_text)}
                   </div>`
                : '';

            const subBtn = notice.allow_subscriptions
                ? `<button type="button"
                           class="btn btn-sm ${notice.is_subscribed ? 'btn-success text-white' : 'statusboard-btn-navy'} js-statusboard-subscribe"
                           data-notice-id="${notice.id}"
                           data-subscribed="${notice.is_subscribed ? '1' : '0'}">
                       <i class="ti ${notice.is_subscribed ? 'ti-bell-check' : 'ti-bell-ringing'} me-1"></i>
                       <span class="js-sub-label">${escapeHtml(notice.is_subscribed ? i18n.subscribed : i18n.notify_me)}</span>
                       <span class="badge ${notice.is_subscribed ? 'bg-white text-dark' : 'bg-secondary-lt'} ms-1 js-sub-count">${notice.subscribers_count || 0}</span>
                   </button>`
                : '';

            const linkedHtml = notice.linked_item
                ? `<span><i class="ti ti-link me-1"></i>${escapeHtml(i18n.ref)} <a href="${escapeHtml(notice.linked_item.url)}" target="_blank">#${notice.linked_item.id}</a></span>`
                : '';

            return `
                <div class="statusboard-alert-card sb-sev-${escapeHtml(notice.severity_color)}">
                    <div class="statusboard-alert-header">
                        <div>
                            <span class="badge bg-${escapeHtml(notice.severity_color)} text-white">
                                <i class="${escapeHtml(notice.type_icon)} me-1"></i>
                                ${escapeHtml(notice.notice_type_label)}
                            </span>
                            <span class="badge bg-${escapeHtml(notice.severity_color)}-lt ms-1">
                                ${escapeHtml(i18n.severity)}: ${escapeHtml(notice.severity_label)}
                            </span>
                            ${preBadge}
                            <div class="statusboard-alert-title">${escapeHtml(notice.name)}</div>
                        </div>
                        <div class="d-flex gap-1 align-items-center flex-wrap">
                            ${subBtn}
                        </div>
                    </div>
                    <div class="statusboard-alert-body">${notice.content_html || ''}</div>
                    ${latestHtml}
                    <div class="statusboard-alert-meta">
                        ${notice.date_start_fmt ? `<span><i class="ti ti-calendar-event me-1"></i>${escapeHtml(i18n.start)}: <strong>${escapeHtml(notice.date_start_fmt)}</strong></span>` : ''}
                        ${notice.date_end_fmt ? `<span><i class="ti ti-clock me-1"></i>${escapeHtml(i18n.eta)}: <strong>${escapeHtml(notice.date_end_fmt)}</strong></span>` : ''}
                        ${notice.location_name ? `<span><i class="ti ti-map-pin me-1"></i>${escapeHtml(notice.location_name)}</span>` : ''}
                        ${linkedHtml}
                    </div>
                </div>
            `;
        }).join('');

        let behaviorHtml = '';
        let footerActionHtml = '';

        if (behavior === 'block') {
            if (!canBypass) {
                behaviorHtml = `
                    <div class="statusboard-behavior-box statusboard-behavior-block">
                        <strong><i class="ti ti-ban me-1"></i>${escapeHtml(i18n.block_title)}</strong>
                        <div class="small mt-1">${escapeHtml(i18n.block_desc)}</div>
                    </div>
                `;
                footerActionHtml = `
                    <button type="button" class="btn btn-danger js-sb-modal-close">
                        ${escapeHtml(i18n.block_close)}
                    </button>
                `;
            } else {
                behaviorHtml = `
                    <div class="statusboard-behavior-box statusboard-behavior-bypass">
                        <i class="ti ti-shield-check me-1"></i>
                        <strong>${escapeHtml(i18n.bypass_title)}</strong> ${escapeHtml(i18n.bypass_desc)}
                    </div>
                `;
                footerActionHtml = `
                    <button type="button" class="btn btn-primary js-sb-modal-close">
                        ${escapeHtml(i18n.bypass_continue)}
                    </button>
                `;
            }
        } else if (behavior === 'confirm' && !canBypass) {
            behaviorHtml = `
                <div class="statusboard-behavior-box statusboard-behavior-confirm">
                    <label class="form-check mb-0">
                        <input type="checkbox" class="form-check-input js-statusboard-confirm-checkbox" ${isConfirmed ? 'checked' : ''}>
                        <span class="form-check-label fw-semibold">
                            ${escapeHtml(i18n.confirm_checkbox)}
                        </span>
                    </label>
                </div>
            `;
            footerActionHtml = `
                <button type="button" class="btn btn-outline-secondary js-sb-modal-close">
                    ${escapeHtml(i18n.close)}
                </button>
                <button type="button" class="btn btn-primary js-sb-modal-confirm" ${isConfirmed ? '' : 'disabled'}>
                    <i class="ti ti-check me-1"></i>${escapeHtml(i18n.confirm_continue)}
                </button>
            `;
        } else {
            footerActionHtml = `
                <button type="button" class="btn btn-primary js-sb-modal-close">
                    ${escapeHtml(i18n.continue_opening)}
                </button>
            `;
        }

        const headerTitle = data.notices.length > 1
            ? i18n.modal_title_multi + ' (' + data.notices.length + ')'
            : i18n.modal_title_single;

        const headerIcon = data.notices[0] && data.notices[0].type_icon ? data.notices[0].type_icon : 'ti ti-alert-triangle';

        const backdrop = document.createElement('div');
        backdrop.className = 'statusboard-modal-backdrop';
        backdrop.setAttribute('role', 'dialog');
        backdrop.setAttribute('aria-modal', 'true');
        backdrop.innerHTML = `
            <div class="statusboard-modal-dialog">
                <div class="statusboard-modal-accent sb-sev-${escapeHtml(topColor)}"></div>
                <div class="statusboard-modal-header">
                    <div class="statusboard-modal-title-wrap">
                        <div class="statusboard-modal-icon-box sb-sev-${escapeHtml(topColor)}">
                            <i class="${escapeHtml(headerIcon)}"></i>
                        </div>
                        <div>
                            <h3 class="statusboard-modal-heading">${escapeHtml(headerTitle)}</h3>
                            <div class="statusboard-modal-subheading">${escapeHtml(i18n.modal_subtitle)}</div>
                        </div>
                    </div>
                    <button type="button" class="btn-close js-sb-modal-close" aria-label="${escapeHtml(i18n.close)}"></button>
                </div>
                <div class="statusboard-modal-body">
                    ${cardsHtml}
                    ${behaviorHtml}
                </div>
                <div class="statusboard-modal-footer">
                    <a href="${escapeHtml(data.board_url)}" target="_blank" class="btn btn-outline-secondary">
                        <i class="ti ti-layout-dashboard me-1"></i>${escapeHtml(i18n.view_board_btn)}
                    </a>
                    <div class="statusboard-modal-actions">
                        ${footerActionHtml}
                    </div>
                </div>
            </div>
        `;

        backdrop.querySelectorAll('.js-sb-modal-close').forEach(btn => {
            btn.addEventListener('click', closeAlertModal);
        });

        backdrop.addEventListener('click', function (e) {
            if (e.target === backdrop) {
                closeAlertModal();
            }
        });

        const checkbox = backdrop.querySelector('.js-statusboard-confirm-checkbox');
        const confirmBtn = backdrop.querySelector('.js-sb-modal-confirm');
        if (checkbox && confirmBtn) {
            checkbox.addEventListener('change', () => {
                confirmBtn.disabled = !checkbox.checked;
                if (form) {
                    confirmedByForm.set(form, checkbox.checked);
                    setConfirmedHiddenInput(form, checkbox.checked);
                    applyFormBehaviorState(form, behavior, canBypass, checkbox.checked);
                }
            });

            confirmBtn.addEventListener('click', () => {
                if (!checkbox.checked) return;
                if (form) {
                    confirmedByForm.set(form, true);
                    setConfirmedHiddenInput(form, true);
                    applyFormBehaviorState(form, behavior, canBypass, true);
                }
                closeAlertModal();
                // Refresh compact pill text to show confirmed status
                const mount = getAlertMountPoint(fieldEl);
                const pill = mount && mount.parentElement
                    ? mount.parentElement.querySelector('.statusboard-category-pill[data-for-field="' + CSS.escape(fieldEl.name) + '"]')
                    : null;
                if (pill) {
                    const txt = pill.querySelector('.statusboard-category-pill-text');
                    if (txt) {
                        const firstTitle = data.notices[0] ? data.notices[0].name : i18n.active_notice;
                        txt.innerHTML = `<i class="ti ti-circle-check text-success"></i><strong>${escapeHtml(i18n.confirmed_label)}</strong><span>${escapeHtml(firstTitle)}</span>`;
                    }
                }
            });
        }

        document.body.appendChild(backdrop);
        document.body.style.overflow = 'hidden';
        activeModalEl = backdrop;
    }

    function setFormSubmitState(form, disabled, reason) {
        const submitButtons = form.querySelectorAll(
            'button[type="submit"], input[type="submit"], button[name="add"], button[data-glpi-form-renderer-action="submit"]'
        );
        submitButtons.forEach(btn => {
            if (disabled) {
                if (!btn.dataset.sbOrigDisabled) {
                    btn.dataset.sbOrigDisabled = btn.disabled ? '1' : '0';
                }
                btn.disabled = true;
                btn.classList.add('statusboard-submit-blocked');
                if (reason) {
                    btn.title = reason;
                }
            } else {
                if (btn.dataset.sbOrigDisabled === '0') {
                    btn.disabled = false;
                }
                delete btn.dataset.sbOrigDisabled;
                btn.classList.remove('statusboard-submit-blocked');
                btn.removeAttribute('title');
            }
        });
    }

    function bindFormSubmitGuard() {
        document.addEventListener('submit', function (e) {
            const form = e.target;
            if (!form || !activeAlertsByForm.has(form)) {
                return;
            }
            const data = activeAlertsByForm.get(form);
            if (!data || data.can_bypass_block) {
                return;
            }

            if (data.effective_behavior === 'block') {
                e.preventDefault();
                e.stopPropagation();
                return;
            }

            if (data.effective_behavior === 'confirm') {
                if (!confirmedByForm.get(form)) {
                    e.preventDefault();
                    e.stopPropagation();
                    const catField = form.querySelector('select[name="itilcategories_id"], input[name="itilcategories_id"]');
                    if (catField) {
                        openAlertModal(catField, form, data);
                    }
                }
            }
        }, true);

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && activeModalEl) {
                closeAlertModal();
            }
        });
    }

    function scanExistingCategoryFields() {
        const fields = document.querySelectorAll('select, input[type="hidden"]');
        fields.forEach(el => {
            if (isTicketCategoryField(el) && extractCategoryId(el) > 0) {
                handleCategoryChange(el);
            }
        });
    }

    function bindCategoryListeners() {
        // Native change events (covers standard select, hidden inputs, and modern web components)
        document.addEventListener('change', function (e) {
            const target = e.target;
            if (isTicketCategoryField(target)) {
                scheduleCategoryCheck(target);
            } else if (target && (target.name === 'locations_id' || target.name === 'entities_id')) {
                const form = target.closest('form');
                if (form) {
                    form.querySelectorAll('select, input').forEach(el => {
                        if (isTicketCategoryField(el) && extractCategoryId(el) > 0) {
                            scheduleCategoryCheck(el);
                        }
                    });
                }
            }
        });

        // jQuery / Select2 events (GLPI uses Select2 heavily for ITILCategory dropdowns)
        if (window.jQuery) {
            window.jQuery(document).on('select2:select select2:clear change', 'select', function () {
                if (isTicketCategoryField(this)) {
                    scheduleCategoryCheck(this);
                }
            });
        }

        // Observe dynamically injected fields (e.g., ticket template reload or GLPI 12 Form conditional questions)
        const observer = new MutationObserver(mutations => {
            for (const m of mutations) {
                for (const node of m.addedNodes) {
                    if (!(node instanceof HTMLElement)) {
                        continue;
                    }
                    if (isTicketCategoryField(node) && extractCategoryId(node) > 0) {
                        handleCategoryChange(node);
                    } else if (node.querySelectorAll) {
                        node.querySelectorAll('select').forEach(sel => {
                            if (isTicketCategoryField(sel) && extractCategoryId(sel) > 0) {
                                handleCategoryChange(sel);
                            }
                        });
                    }
                }
            }
        });

        observer.observe(document.body, { childList: true, subtree: true });
    }

    /* =====================================================================
     * 4. ONE-CLICK SUBSCRIBE / UNSUBSCRIBE ("ME AVISE QUANDO NORMALIZAR")
     * ===================================================================== */
    function bindSubscribeHandler() {
        document.addEventListener('click', async function (e) {
            const btn = e.target.closest('.js-statusboard-subscribe');
            if (!btn || btn.disabled) {
                return;
            }

            const noticeId = parseInt(btn.dataset.noticeId, 10);
            if (!noticeId) {
                return;
            }

            const isSub = btn.dataset.subscribed === '1';
            btn.disabled = true;

            try {
                const endpoint = isSub ? '/api/unsubscribe/' + noticeId : '/api/subscribe/' + noticeId;
                const data = await apiPost(endpoint);

                if (data && data.success) {
                    const nowSub = Boolean(data.subscribed);
                    // Sync all buttons referencing the same notice on the current page
                    document.querySelectorAll('.js-statusboard-subscribe[data-notice-id="' + noticeId + '"]').forEach(b => {
                        b.dataset.subscribed = nowSub ? '1' : '0';
                        b.classList.toggle('btn-success', nowSub);
                        b.classList.toggle('text-white', nowSub);
                        b.classList.toggle('statusboard-btn-navy', !nowSub);
                        b.classList.remove('btn-outline-secondary', 'btn-outline-primary');

                        const icon = b.querySelector('i.ti');
                        if (icon) {
                            icon.classList.toggle('ti-bell-check', nowSub);
                            icon.classList.toggle('ti-bell-ringing', !nowSub);
                        }

                        const label = b.querySelector('.js-sub-label');
                        if (label) {
                            label.textContent = nowSub ? i18n.subscribed : i18n.notify_me;
                        }

                        const count = b.querySelector('.js-sub-count');
                        if (count && typeof data.subscribers_count === 'number') {
                            count.textContent = String(data.subscribers_count);
                        }
                    });
                }
            } catch (err) {
                // ignore network error
            } finally {
                btn.disabled = false;
            }
        });
    }

    /* =====================================================================
     * BOOTSTRAP
     * ===================================================================== */
    function init() {
        enhanceSelfServiceNavbar();
        maybeInjectSelfServiceWidget();
        bindCategoryListeners();
        bindFormSubmitGuard();
        bindSubscribeHandler();
        discoverNativeFormCategoryQuestions();
        scanExistingCategoryFields();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
