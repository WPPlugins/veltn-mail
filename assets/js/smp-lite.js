(function ($) {
    'use strict';

    const cfg = window.smpLiteCfg || {};
    const savedPerPage = parseInt(localStorage.getItem('smp_lite_per_page') || '', 10);
    const initialPerPage = (savedPerPage >= 10 && savedPerPage <= 500)
        ? savedPerPage
        : (parseInt(cfg.inboxPerPage || 50, 10) || 50);

    const state = {
        folder: 'inbox',
        view: 'inbox',
        search: '',
        categoryId: 0,
        readFilter: 'all',
        hasAttachment: false,
        dateRange: '',
        filterFrom: '',
        filterTo: '',
        filterExclude: '',
        sortOrder: 'desc',
        page: 1,
        perPage: initialPerPage,
        total: 0,
        totalPages: 1,
        chunkSize: 25,
        nextChunkOffset: 0,
        hasMoreChunks: false,
        loadingMessages: false,
        selectedIds: new Set(),
        categories: [],
        templates: [],
        messages: [],
        account: null,
        accounts: [],
        accountId: 0,
        backfillActive: false,
        backfillStopRequested: false,
        locale: cfg.activeLocale || 'en_US',
        themeMode: localStorage.getItem('smp_lite_theme_mode') || 'auto' // auto | light | dark
    };

    const $app = $('#smp-lite-app');
    const mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    let lazyObserver = null;

    const AVATAR_PALETTE = [
        { bg: '#dbeafe', fg: '#1d4ed8' },
        { bg: '#fce7f3', fg: '#be185d' },
        { bg: '#dcfce7', fg: '#15803d' },
        { bg: '#fef3c7', fg: '#b45309' },
        { bg: '#ede9fe', fg: '#6d28d9' },
        { bg: '#cffafe', fg: '#0e7490' },
        { bg: '#fee2e2', fg: '#b91c1c' },
        { bg: '#e0e7ff', fg: '#4338ca' }
    ];

    function esc(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function decodeEntities(str) {
        const s = String(str == null ? '' : str);
        if (!s || s.indexOf('&') === -1) return s;
        try {
            const doc = new DOMParser().parseFromString(s, 'text/html');
            return doc.documentElement ? (doc.documentElement.textContent || '') : s;
        } catch (e) {
            return s;
        }
    }

    function htmlToPlainText(html) {
        const s = String(html == null ? '' : html);
        if (!s) return '';
        try {
            const doc = new DOMParser().parseFromString(s, 'text/html');
            return (doc.body && doc.body.textContent) ? doc.body.textContent : '';
        } catch (e) {
            return s.replace(/<[^>]*>/g, '');
        }
    }

    function sanitizeEmailHtml(rawHtml) {
        const s = String(rawHtml == null ? '' : rawHtml);
        if (!s) return '';
        try {
            const doc = new DOMParser().parseFromString(s, 'text/html');
            const blocked = ['script', 'iframe', 'object', 'embed', 'applet', 'form', 'base', 'meta', 'link', 'svg', 'math'];
            blocked.forEach(tag => {
                doc.querySelectorAll(tag).forEach(el => el.remove());
            });
            const walker = doc.createTreeWalker(doc.body || doc.documentElement, NodeFilter.SHOW_ELEMENT);
            let node;
            while ((node = walker.nextNode())) {
                const attrs = Array.from(node.attributes || []);
                attrs.forEach(attr => {
                    const name = attr.name.toLowerCase();
                    const val = String(attr.value || '').trim();
                    if (name.startsWith('on') || name === 'srcdoc' || name === 'formaction') {
                        node.removeAttribute(attr.name);
                        return;
                    }
                    if (name === 'href' || name === 'src' || name === 'xlink:href' || name === 'action') {
                        const norm = val.replace(/[\u0000-\u0020]+/g, '').toLowerCase();
                        if (norm.startsWith('javascript:') || norm.startsWith('vbscript:') || norm.startsWith('data:text/html') || norm.startsWith('data:application/')) {
                            node.removeAttribute(attr.name);
                        }
                    }
                });
                if (node.tagName === 'A' && node.hasAttribute('href')) {
                    node.setAttribute('target', '_blank');
                    node.setAttribute('rel', 'noopener noreferrer');
                }
            }
            return doc.body ? doc.body.innerHTML : '';
        } catch (e) {
            return esc(s);
        }
    }

    function tr(key) {
        const dict = (cfg.i18n && cfg.i18n[state.locale]) || (cfg.i18n && cfg.i18n.en_US) || {};
        return dict[key] || ((cfg.i18n && cfg.i18n.en_US && cfg.i18n.en_US[key]) || key);
    }

    function avatarFor(name, email) {
        const src = (name || email || '?').trim();
        const parts = src.replace(/[^a-zA-Z0-9\u0600-\u06FF\s]/g, ' ').trim().split(/\s+/).filter(Boolean);
        let initials = '?';
        if (parts.length >= 2) {
            initials = (parts[0][0] + parts[1][0]).toUpperCase();
        } else if (parts.length === 1) {
            initials = parts[0].slice(0, 2).toUpperCase();
        }
        let hash = 0;
        for (let i = 0; i < src.length; i++) {
            hash = ((hash << 5) - hash) + src.charCodeAt(i);
            hash |= 0;
        }
        const pal = AVATAR_PALETTE[Math.abs(hash) % AVATAR_PALETTE.length];
        return '<span class="sml-avatar" style="background:' + pal.bg + ';color:' + pal.fg + ';">' + esc(initials) + '</span>';
    }

    function applyLanguage(locale) {
        const langs = cfg.langs || {};
        if (!langs[locale]) locale = 'en_US';
        state.locale = locale;
        const isRtl = !!(langs[locale] && langs[locale].rtl);
        $app.toggleClass('sml-rtl', isRtl).attr('dir', isRtl ? 'rtl' : 'ltr');
        $('#sml-lang-select').val(locale);
        $app.find('[data-i18n]').each(function () {
            const k = $(this).data('i18n');
            if (k) $(this).text(tr(k));
        });
        $app.find('[data-i18n-ph]').each(function () {
            const k = $(this).data('i18n-ph');
            if (k) $(this).attr('placeholder', tr(k));
        });
    }

    function toast(msg, isErr) {
        const $t = $('#sml-toast');
        $t.text(msg || '').toggleClass('err', !!isErr).addClass('show');
        clearTimeout(toast._tm);
        toast._tm = setTimeout(() => $t.removeClass('show'), 3200);
    }

    function api(action, data) {
        return $.ajax({
            url: cfg.ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: Object.assign({ action: action, nonce: cfg.nonce }, data || {})
        });
    }

    // --- Theme: Auto (Device Sync) / Light / Dark ---
    const THEME_ICONS = {
        auto: '<svg class="sml-ico" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 3a9 9 0 0 1 0 18z" fill="currentColor" stroke="none"/></svg>',
        sun:  '<svg class="sml-ico" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>',
        moon: '<svg class="sml-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>'
    };

    function applyTheme() {
        const mode = (state.themeMode === 'light' || state.themeMode === 'dark') ? state.themeMode : 'auto';
        state.themeMode = mode;
        const isDark = mode === 'dark' || (mode === 'auto' && mq && mq.matches);
        $app.toggleClass('smp-dark', !!isDark);
        const $btn = $('#sml-theme-btn');
        if (mode === 'auto') {
            $btn.addClass('is-auto').html(THEME_ICONS.auto)
                .attr('title', 'Theme: Auto (Device Sync — ' + (isDark ? 'Dark' : 'Light') + ', click for Light)')
                .attr('aria-label', 'Theme: Auto');
        } else if (mode === 'dark') {
            $btn.removeClass('is-auto').html(THEME_ICONS.sun)
                .attr('title', 'Theme: Dark (click for Auto)')
                .attr('aria-label', 'Theme: Dark');
        } else {
            $btn.removeClass('is-auto').html(THEME_ICONS.moon)
                .attr('title', 'Theme: Light (click for Dark)')
                .attr('aria-label', 'Theme: Light');
        }
    }

    function cycleTheme() {
        state.themeMode = state.themeMode === 'auto' ? 'light' : (state.themeMode === 'light' ? 'dark' : 'auto');
        localStorage.setItem('smp_lite_theme_mode', state.themeMode);
        applyTheme();
    }

    if (mq && mq.addEventListener) {
        mq.addEventListener('change', () => {
            if (state.themeMode === 'auto') applyTheme();
        });
    }

    // --- Sidebar Account Pill & Multi-Mailbox Switcher ---
    function renderAccountSwitcher() {
        const $sw = $('#sml-account-switcher');
        if (!$sw.length) return;
        const accs = state.accounts || [];
        if (accs.length <= 1) {
            $sw.hide();
            return;
        }
        $sw.empty().append('<option value="0">All Mailboxes (' + accs.length + ')</option>');
        accs.forEach(a => {
            const label = (a.name ? (a.name + ' — ') : '') + (a.email_address || ('Mailbox #' + a.id)) + (String(a.is_active) === '0' ? ' (Paused)' : '');
            $sw.append($('<option>').val(String(a.id)).text(label));
        });
        $sw.val(String(state.accountId || 0)).show();
    }

    function updateSidebarAccount(acc) {
        const accs = state.accounts || [];
        renderAccountSwitcher();
        if (!acc && !accs.length) {
            $('#sml-sb-acc-avatar').text('@');
            $('#sml-sb-acc-name').text('Connect Mailbox');
            $('#sml-sb-acc-email').text('Click to configure IMAP/SMTP');
            setSyncPill('ready', 'Not linked');
            return;
        }
        if (state.accountId === 0 && accs.length > 1) {
            const activeCount = accs.filter(a => String(a.is_active) !== '0').length;
            const hasErr = accs.some(a => String(a.is_active) !== '0' && a.last_error);
            const hasSynced = accs.some(a => a.last_sync_at);
            $('#sml-sb-acc-avatar').text(String(accs.length));
            $('#sml-sb-acc-name').text('All Mailboxes');
            $('#sml-sb-acc-email').text(activeCount + ' active of ' + accs.length + ' connected');
            if (hasErr) {
                setSyncPill('error', 'Sync Error');
            } else if (hasSynced) {
                setSyncPill('synced', 'Synced');
            } else {
                setSyncPill('ready', 'Ready');
            }
            return;
        }
        const target = acc || accs[0];
        const label = target.name || target.email_address || 'Mailbox';
        $('#sml-sb-acc-avatar').text(label.slice(0, 1).toUpperCase());
        $('#sml-sb-acc-name').text(label);
        $('#sml-sb-acc-email').text(target.email_address || '');
        if (target.last_error) {
            setSyncPill('error', 'Sync Error');
        } else if (target.last_sync_at) {
            setSyncPill('synced', 'Synced');
        } else {
            setSyncPill('ready', 'Ready');
        }
    }

    function setSyncPill(mode, label) {
        const $pill = $('#sml-sync-pill').removeClass('is-ready is-syncing is-error');
        if (mode === 'ready') $pill.addClass('is-ready');
        if (mode === 'syncing') $pill.addClass('is-syncing');
        if (mode === 'error') $pill.addClass('is-error');
        $('#sml-sync-pill-text').text(label);
    }

    // --- Navigation ---
    function showView(viewName) {
        state.view = viewName;
        $('.sml-view').removeClass('active');
        $('#sml-view-' + viewName).addClass('active');
        $app.removeClass('mob-nav-open');
        if (viewName === 'account') loadAccount();
        if (viewName === 'categories') loadCategories();
        if (viewName === 'templates') loadTemplates();
        if (viewName === 'health') runHealthCheck();
    }

    function formatShortDate(mysqlDate) {
        if (!mysqlDate) return '';
        const d = new Date(mysqlDate.replace(' ', 'T'));
        if (isNaN(d.getTime())) return mysqlDate.slice(0, 10);
        const now = new Date();
        if (d.toDateString() === now.toDateString()) {
            return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        }
        if (d.getFullYear() === now.getFullYear()) {
            return d.toLocaleDateString([], { month: 'short', day: 'numeric' });
        }
        return d.toLocaleDateString([], { year: 'numeric', month: 'short', day: 'numeric' });
    }

    function authBadge(label, status) {
        const s = String(status || '').toLowerCase();
        if (!s || s === 'none' || s === 'unknown') return '';
        const cls = s === 'pass' ? 'sml-auth-pass' : (s === 'fail' || s === 'softfail' ? 'sml-auth-fail' : 'sml-auth-warn');
        return '<span class="sml-auth-pill ' + cls + '">' + esc(label + ': ' + s.toUpperCase()) + '</span>';
    }

    // --- Bulk Selection ---
    function updateBulkUI() {
        const count = state.selectedIds.size;
        const isTrash = state.folder === 'trash';
        if (count > 0) {
            $('#sml-bulk-count').text(count + ' selected');
            $('#sml-bulk-actions').show();
            $('#sml-filter-pills').hide();
            $('#sml-bulk-restore').toggle(isTrash);
            $('#sml-bulk-perm').toggle(isTrash);
        } else {
            $('#sml-bulk-actions').hide();
            $('#sml-filter-pills').show();
            $('#sml-select-all').prop('checked', false);
        }
    }

    function clearSelection() {
        state.selectedIds.clear();
        updateBulkUI();
    }

    // --- Per-page Selector Sync ---
    function syncPerPageSelect() {
        const $sel = $('#sml-per-page');
        const std = [30, 50, 100, 150, 200];
        if (std.indexOf(state.perPage) !== -1) {
            $sel.val(String(state.perPage));
        } else {
            $sel.find('option[value="custom"]').text('Custom (' + state.perPage + ')');
            $sel.val('custom');
        }
    }

    function updatePaginationUI() {
        const total = state.total;
        const start = total === 0 ? 0 : ((state.page - 1) * state.perPage + 1);
        const end = Math.min(total, (state.page - 1) * state.perPage + state.messages.length);
        $('#sml-pager-info').text(total === 0 ? '0 of 0' : (start + '–' + end + ' of ' + total));
        $('#sml-page-prev').prop('disabled', state.page <= 1);
        $('#sml-page-next').prop('disabled', state.page >= state.totalPages);

        const $footer = $('#sml-lazy-footer');
        if (total > 0) {
            $footer.show();
            const pageEnd = Math.min(total, state.page * state.perPage);
            $('#sml-lazy-status').text(
                state.hasMoreChunks
                    ? ('Loaded ' + state.messages.length + ' of ' + (pageEnd - start + 1) + ' on page ' + state.page + '...')
                    : ('Showing ' + start + '–' + end + ' of ' + total + ' emails')
            );
            $('#sml-lazy-more-btn').toggle(state.hasMoreChunks);
        } else {
            $footer.hide();
        }
    }

    // --- Lazy Observer ---
    function setupLazyObserver() {
        if (lazyObserver) {
            lazyObserver.disconnect();
            lazyObserver = null;
        }
        if (!('IntersectionObserver' in window)) return;
        const target = document.getElementById('sml-lazy-footer');
        if (!target) return;
        lazyObserver = new IntersectionObserver(entries => {
            entries.forEach(entry => {
                if (entry.isIntersecting && state.hasMoreChunks && !state.loadingMessages && state.view === 'inbox') {
                    loadMessages({ appendChunk: true });
                }
            });
        }, { rootMargin: '180px' });
        lazyObserver.observe(target);
    }

    // --- Messages ---
    function getActiveCategories() {
        return (state.categories || []).filter(c => String(c.is_active) !== '0');
    }

    function buildCatGradient(cats) {
        if (!cats || !cats.length) return '';
        const colors = cats.map(c => {
            const col = String(c.color || '#3b82f6').trim();
            return /^#[0-9a-fA-F]{3,8}$/.test(col) ? col : '#3b82f6';
        });
        if (colors.length === 1) {
            return 'linear-gradient(90deg, ' + colors[0] + ' 0%, ' + colors[0] + ' 100%)';
        }
        const stops = colors.map((col, idx) => {
            const pct = Math.round((idx / (colors.length - 1)) * 100);
            return col + ' ' + pct + '%';
        });
        return 'linear-gradient(90deg, ' + stops.join(', ') + ')';
    }

    function updateFilterClearVisibility() {
        const active = !!(state.search || state.hasAttachment || state.dateRange || state.filterFrom || state.filterTo || state.filterExclude || state.categoryId > 0 || state.readFilter !== 'all');
        $('#sml-flt-clear').toggle(active);
    }

    function renderCatFilterBar() {
        const $bar = $('#sml-cat-filter-bar').empty();
        const activeCats = getActiveCategories();
        if (!activeCats.length) {
            $bar.hide();
            return;
        }
        $bar.show();
        $bar.append(
            $('<button type="button" class="sml-chip">').toggleClass('active', state.categoryId === 0)
                .text(tr('all'))
                .on('click', () => { state.categoryId = 0; state.page = 1; updateFilterClearVisibility(); loadMessages(); })
        );
        activeCats.forEach(c => {
            const cid = parseInt(c.id, 10);
            const $chip = $('<button type="button" class="sml-chip">')
                .toggleClass('active', state.categoryId === cid)
                .html('<span class="sml-dot" style="background:' + esc(c.color || '#3b82f6') + '"></span>' + esc(c.name))
                .on('click', () => { state.categoryId = cid; state.page = 1; updateFilterClearVisibility(); loadMessages(); });
            $bar.append($chip);
        });
    }

    function buildMessageRow(m, catMap) {
        const idNum = parseInt(m.id, 10);
        const isUnread = String(m.is_seen) === '0';
        const isStarred = String(m.is_starred) === '1';
        const isImportant = String(m.is_important) === '1';
        const isSelected = state.selectedIds.has(idNum);
        const senderDisplay = m.from_name || m.from_email || '(unknown)';

        const rowCats = (m.category_ids || '').split(',').map(s => catMap[s.trim()]).filter(c => c && String(c.is_active) !== '0');
        const catPills = rowCats.map(c => {
            return '<span class="sml-cat-pill"><span class="sml-dot" style="background:' + esc(c.color || '#3b82f6') + '"></span>' + esc(c.name) + '</span>';
        }).join('');
        const catGrad = buildCatGradient(rowCats);
        const hasCat = !!catGrad;

        let accPill = '';
        if (state.accountId === 0 && (state.accounts || []).length > 1 && m.account_id) {
            const matchedAcc = state.accounts.find(a => String(a.id) === String(m.account_id));
            if (matchedAcc) {
                accPill = '<span class="sml-msg-acc-pill">' + esc(matchedAcc.email_address || matchedAcc.name || ('#' + matchedAcc.id)) + '</span>';
            }
        }
        const badges = [
            accPill,
            catPills,
            String(m.has_tracker) === '1' ? '<span class="sml-auth-pill sml-auth-pass">Shielded</span>' : '',
            String(m.has_attachments) === '1' ? '<span class="sml-badge">Attachment</span>' : '',
            authBadge('SPF', m.spf_status),
            authBadge('DKIM', m.dkim_status),
            authBadge('DMARC', m.dmarc_status)
        ].filter(Boolean).join('');

        const $row = $(
            '<article class="sml-msg-row' + (isUnread ? ' is-unread' : '') + (isSelected ? ' is-selected' : '') + (hasCat ? ' has-cat' : '') + '"' + (hasCat ? (' style="--sml-cat-grad:' + esc(catGrad) + ';"') : '') + ' data-id="' + idNum + '">' +
                '<div class="sml-row-controls">' +
                    '<input type="checkbox" class="sml-row-cb" ' + (isSelected ? 'checked' : '') + ' aria-label="Select email">' +
                    '<span class="sml-unread-dot" aria-hidden="true"></span>' +
                    avatarFor(m.from_name, m.from_email) +
                    '<button type="button" class="sml-star-btn ' + (isStarred ? 'is-starred' : '') + '" title="Star">' + (isStarred ? '&#9733;' : '&#9734;') + '</button>' +
                    '<button type="button" class="sml-imp-btn ' + (isImportant ? 'is-important' : '') + '" title="Important">&#9873;</button>' +
                '</div>' +
                '<div class="sml-msg-main">' +
                    '<div class="sml-msg-top">' +
                        '<div class="sml-msg-sender">' + esc(senderDisplay) + '</div>' +
                        '<div class="sml-msg-date-wrap"><span class="sml-msg-date">' + esc(formatShortDate(m.received_at)) + '</span></div>' +
                    '</div>' +
                    '<div class="sml-msg-line2">' +
                        '<div class="sml-msg-subj">' + esc(m.subject || '(No subject)') + '</div>' +
                        '<div class="sml-msg-snip">&mdash; ' + esc(decodeEntities(m.snippet || '')) + '</div>' +
                    '</div>' +
                    (badges ? '<div class="sml-msg-meta">' + badges + '</div>' : '') +
                '</div>' +
                '<div class="sml-row-hover-actions">' +
                    '<button type="button" class="sml-act-ico-btn" data-quick="toggle_read" title="' + (isUnread ? 'Mark read' : 'Mark unread') + '">&#9993;</button>' +
                    '<button type="button" class="sml-act-ico-btn" data-quick="archive" title="Archive">&#128451;</button>' +
                    '<button type="button" class="sml-act-ico-btn danger" data-quick="trash" title="Trash">&#128465;</button>' +
                '</div>' +
            '</article>'
        );

        $row.find('.sml-row-cb').on('click', e => e.stopPropagation()).on('change', function () {
            if ($(this).is(':checked')) {
                state.selectedIds.add(idNum);
                $row.addClass('is-selected');
            } else {
                state.selectedIds.delete(idNum);
                $row.removeClass('is-selected');
            }
            updateBulkUI();
        });

        $row.find('.sml-star-btn').on('click', e => {
            e.stopPropagation();
            api('smp_lite_message_action', { id: idNum, op: 'star' }).done(() => loadMessages());
        });

        $row.find('.sml-imp-btn').on('click', e => {
            e.stopPropagation();
            api('smp_lite_message_action', { id: idNum, op: 'important' }).done(() => loadMessages());
        });

        $row.find('[data-quick]').on('click', function (e) {
            e.stopPropagation();
            const op = $(this).data('quick');
            api('smp_lite_message_action', { id: idNum, op: op }).done(() => {
                if (op === 'trash') toast(tr('toast_trashed'));
                if (op === 'archive') toast('Archived');
                loadMessages();
            });
        });

        $row.on('click', () => openMessage(idNum));
        return $row;
    }

    function loadMessages(opts) {
        opts = opts || {};
        const appendChunk = !!opts.appendChunk;
        if (state.loadingMessages) return;
        state.loadingMessages = true;

        const $list = $('#sml-msg-list');
        if (!appendChunk) {
            state.nextChunkOffset = 0;
            state.messages = [];
            clearSelection();
            $list.html('<div class="sml-empty">' + esc(tr('loading')) + '</div>');
        }

        updateFilterClearVisibility();
        api('smp_lite_list_messages', {
            folder: state.folder,
            account_id: state.accountId,
            search: state.search,
            category_id: state.categoryId,
            read_filter: state.readFilter,
            has_attachment: state.hasAttachment ? 1 : 0,
            date_range: state.dateRange,
            filter_from: state.filterFrom,
            filter_to: state.filterTo,
            filter_exclude: state.filterExclude,
            sort_order: state.sortOrder,
            page: state.page,
            per_page: state.perPage,
            chunk_offset: appendChunk ? state.nextChunkOffset : 0,
            chunk_size: state.chunkSize
        }).done(res => {
            if (!res || !res.success) {
                if (!appendChunk) {
                    $list.html('<div class="sml-empty">' + esc((res && res.data && res.data.message) || 'Failed to load messages.') + '</div>');
                }
                return;
            }
            const d = res.data || {};
            const counts = d.counts || {};
            ['inbox', 'starred', 'important', 'sent', 'archive', 'trash'].forEach(f => {
                $('#sml-cnt-' + f).text(counts[f] || 0);
            });
            if (Array.isArray(d.accounts)) {
                state.accounts = d.accounts;
            }
            if (d.account !== undefined) {
                state.account = d.account;
                updateSidebarAccount(d.account);
            }

            state.total = parseInt(d.total || 0, 10);
            state.page = parseInt(d.page || 1, 10);
            state.totalPages = parseInt(d.total_pages || 1, 10);
            state.hasMoreChunks = !!d.has_more_chunks;
            state.nextChunkOffset = parseInt(d.next_chunk_offset || 0, 10);

            const batch = d.messages || [];
            if (!appendChunk) {
                $list.empty();
            }

            if (!appendChunk && !batch.length) {
                $list.html('<div class="sml-empty">' + esc(tr('empty_folder')) + '</div>');
                updatePaginationUI();
                return;
            }

            const catMap = {};
            state.categories.forEach(c => { catMap[String(c.id)] = c; });

            const frag = document.createDocumentFragment();
            batch.forEach(m => {
                state.messages.push(m);
                frag.appendChild(buildMessageRow(m, catMap)[0]);
            });
            $list[0].appendChild(frag);

            updatePaginationUI();
            setupLazyObserver();
        }).fail(() => {
            if (!appendChunk) {
                $list.html('<div class="sml-empty">Could not reach WordPress AJAX endpoint.</div>');
            }
        }).always(() => {
            state.loadingMessages = false;
        });
    }

    function openMessage(id) {
        api('smp_lite_get_message', { id: id }).done(res => {
            if (!res || !res.success) {
                toast((res && res.data && res.data.message) || 'Could not load email.', true);
                return;
            }
            const m = res.data.message;
            const atts = res.data.attachments || [];
            $('#sml-det-subject').text(m.subject || '(No subject)');

            const assigned = (m.category_ids || '').split(',').map(s => s.trim()).filter(Boolean);
            const authRow = [
                authBadge('SPF', m.spf_status),
                authBadge('DKIM', m.dkim_status),
                authBadge('DMARC', m.dmarc_status)
            ].filter(Boolean).join(' ');

            const shieldHtml = String(m.has_tracker) === '1'
                ? '<div class="sml-shield-banner">' + esc(tr('shield_banner')) + '</div>'
                : '';

            const attHtml = atts.length
                ? '<div class="sml-att-list">' + atts.map(a => {
                    const url = cfg.ajaxUrl + '?action=smp_lite_download_attachment&nonce=' + encodeURIComponent(cfg.nonce) + '&id=' + encodeURIComponent(a.id);
                    return '<a class="sml-btn sml-btn-sm" href="' + esc(url) + '">&#128206; ' + esc(a.filename) + ' (' + Math.max(1, Math.round((a.file_size || 0) / 1024)) + ' KB)</a>';
                }).join('') + '</div>'
                : '';

            const activeCats = getActiveCategories();
            const catChecks = activeCats.length
                ? '<div class="sml-chip-bar" style="border-radius:9px;border:1px solid var(--sml-border);" id="sml-det-cats"><span style="font-size:11.5px;font-weight:600;color:var(--sml-muted);">' + esc(tr('cat_title')) + ':</span>' +
                    activeCats.map(c => {
                        const checked = assigned.indexOf(String(c.id)) !== -1 ? 'checked' : '';
                        return '<label class="sml-chip" style="cursor:pointer;"><input type="checkbox" class="sml-det-cat-cb" value="' + esc(c.id) + '" ' + checked + '> <span class="sml-dot" style="background:' + esc(c.color || '#3b82f6') + '"></span>' + esc(c.name) + '</label>';
                    }).join('') +
                  '</div>'
                : '';

            const isTrash = String(m.is_trash) === '1';
            const isArchived = String(m.is_archived) === '1';
            const plainBody = m.body_plain || m.snippet || '';

            const $body = $('#sml-det-body').html(
                '<div class="sml-det-header-card">' +
                    avatarFor(m.from_name, m.from_email) +
                    '<div class="sml-det-meta">' +
                        '<div><strong>From:</strong> ' + esc((m.from_name ? m.from_name + ' ' : '') + '<' + (m.from_email || '') + '>') + '</div>' +
                        '<div><strong>To:</strong> ' + esc(m.to_email || '') + '</div>' +
                        (m.cc_email ? '<div><strong>Cc:</strong> ' + esc(m.cc_email) + '</div>' : '') +
                        '<div><strong>Date:</strong> ' + esc(m.received_at || '') + '</div>' +
                        (authRow ? '<div style="margin-top:4px;display:flex;gap:6px;flex-wrap:wrap;">' + authRow + '</div>' : '') +
                    '</div>' +
                '</div>' +
                shieldHtml +
                '<div class="sml-det-actions">' +
                    '<button type="button" class="sml-btn sml-btn-primary sml-btn-sm" id="sml-act-reply">' + esc(tr('reply')) + '</button>' +
                    '<button type="button" class="sml-btn sml-btn-sm" id="sml-act-fwd">' + esc(tr('forward')) + '</button>' +
                    '<button type="button" class="sml-btn sml-btn-sm" id="sml-act-arch">' + esc(isArchived ? tr('unarchive') : tr('archive')) + '</button>' +
                    '<button type="button" class="sml-btn sml-btn-sm" id="sml-act-unread">' + esc(tr('mark_unread')) + '</button>' +
                    (isTrash
                        ? '<button type="button" class="sml-btn sml-btn-sm" id="sml-act-restore">' + esc(tr('restore')) + '</button><button type="button" class="sml-btn sml-btn-danger sml-btn-sm" id="sml-act-perm">' + esc(tr('delete_perm')) + '</button>'
                        : '<button type="button" class="sml-btn sml-btn-danger-soft sml-btn-sm" id="sml-act-trash">' + esc(tr('trash')) + '</button>') +
                '</div>' +
                catChecks +
                attHtml +
                '<iframe class="sml-det-frame" id="sml-det-iframe" sandbox="allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" title="Email content"></iframe>'
            );

            // Always render sanitized email content on a CSP-locked light-paper canvas
            const iframe = document.getElementById('sml-det-iframe');
            const htmlContent = m.body_html
                ? sanitizeEmailHtml(m.body_html)
                : '<pre style="font-family:inherit;white-space:pre-wrap;margin:0;">' + esc(plainBody) + '</pre>';
            const cspMeta = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; script-src \'none\'; object-src \'none\'; base-uri \'none\'; form-action \'none\'; img-src https: http: data:; style-src \'unsafe-inline\';">';
            iframe.srcdoc = '<!doctype html><html><head><meta charset="utf-8">' + cspMeta + '<meta name="color-scheme" content="light only"><style>html,body{background:#ffffff !important;color:#111827 !important;font-family:-apple-system,Segoe UI,Roboto,sans-serif;font-size:14px;line-height:1.6;margin:16px;word-wrap:break-word;}img{max-width:100%;height:auto;}a{color:#2563eb;}</style></head><body>' + htmlContent + '</body></html>';

            $body.find('.sml-det-cat-cb').on('change', () => {
                const ids = [];
                $body.find('.sml-det-cat-cb:checked').each(function () { ids.push($(this).val()); });
                api('smp_lite_message_action', { id: m.id, op: 'set_categories', category_ids: ids })
                    .done(() => { toast(tr('toast_cat_upd')); loadMessages(); });
            });

            $body.find('#sml-act-reply').on('click', () => {
                $('#sml-detail-modal').removeClass('open');
                openCompose({
                    title: tr('reply'),
                    accountId: parseInt(m.account_id || 0, 10),
                    to: m.from_email || '',
                    subject: /^re:/i.test(m.subject || '') ? m.subject : 'Re: ' + (m.subject || ''),
                    body: '\n\n--- On ' + (m.received_at || '') + ', ' + (m.from_email || '') + ' wrote:\n' + plainBody
                });
            });

            $body.find('#sml-act-fwd').on('click', () => {
                $('#sml-detail-modal').removeClass('open');
                openCompose({
                    title: tr('forward'),
                    accountId: parseInt(m.account_id || 0, 10),
                    to: '',
                    subject: /^fwd:/i.test(m.subject || '') ? m.subject : 'Fwd: ' + (m.subject || ''),
                    body: '\n\n--- Forwarded message ---\nFrom: ' + (m.from_email || '') + '\nSubject: ' + (m.subject || '') + '\n\n' + plainBody
                });
            });

            $body.find('#sml-act-arch').on('click', () => {
                api('smp_lite_message_action', { id: m.id, op: isArchived ? 'unarchive' : 'archive' }).done(() => {
                    $('#sml-detail-modal').removeClass('open');
                    toast(isArchived ? 'Moved to Inbox' : 'Archived');
                    loadMessages();
                });
            });

            $body.find('#sml-act-unread').on('click', () => {
                api('smp_lite_message_action', { id: m.id, op: 'toggle_read' }).done(() => {
                    $('#sml-detail-modal').removeClass('open');
                    loadMessages();
                });
            });

            $body.find('#sml-act-trash').on('click', () => {
                api('smp_lite_message_action', { id: m.id, op: 'trash' }).done(() => {
                    $('#sml-detail-modal').removeClass('open');
                    toast(tr('toast_trashed'));
                    loadMessages();
                });
            });

            $body.find('#sml-act-restore').on('click', () => {
                api('smp_lite_message_action', { id: m.id, op: 'restore' }).done(() => {
                    $('#sml-detail-modal').removeClass('open');
                    toast(tr('toast_restored'));
                    loadMessages();
                });
            });

            $body.find('#sml-act-perm').on('click', () => {
                if (!window.confirm('Permanently delete this email?')) return;
                api('smp_lite_message_action', { id: m.id, op: 'delete_permanently' }).done(() => {
                    $('#sml-detail-modal').removeClass('open');
                    toast(tr('toast_del_perm'));
                    loadMessages();
                });
            });

            $('#sml-detail-modal').addClass('open');
            // Silently mark row read in DOM without jarring scroll reset
            const $row = $('.sml-msg-row[data-id="' + m.id + '"]');
            $row.removeClass('is-unread');
        });
    }

    // --- Compose ---
    function openCompose(opts) {
        opts = opts || {};
        $('#sml-cmp-title').text(opts.title || tr('new_email'));
        const $fromSel = $('#sml-cmp-from').empty();
        const activeAccs = (state.accounts || []).filter(a => String(a.is_active) !== '0');
        if (activeAccs.length) {
            activeAccs.forEach(a => {
                const lbl = (a.name ? (a.name + ' <' + a.email_address + '>') : a.email_address);
                $fromSel.append($('<option>').val(String(a.id)).text(lbl));
            });
            const preferredId = opts.accountId || state.accountId || (activeAccs[0] && activeAccs[0].id) || 0;
            if (preferredId && $fromSel.find('option[value="' + preferredId + '"]').length) {
                $fromSel.val(String(preferredId));
            }
            $('#sml-cmp-from-wrap').show();
        } else {
            $fromSel.append('<option value="0">No active mailbox connected</option>');
            $('#sml-cmp-from-wrap').show();
        }
        $('#sml-cmp-to').val(opts.to || '');
        $('#sml-cmp-cc').val(opts.cc || '');
        $('#sml-cmp-bcc').val(opts.bcc || '');
        $('#sml-cmp-cc-wrap').toggle(!!opts.cc);
        $('#sml-cmp-bcc-wrap').toggle(!!opts.bcc);
        $('#sml-cmp-subject').val(opts.subject || '');
        $('#sml-cmp-body').val(opts.body || '');

        const $tplSel = $('#sml-cmp-tpl').empty().append('<option value="">-- Choose template --</option>');
        if (state.templates.length) {
            state.templates.forEach(t => {
                $tplSel.append($('<option>').val(t.id).text(t.name));
            });
            $('#sml-cmp-tpl-wrap').show();
        } else {
            $('#sml-cmp-tpl-wrap').hide();
        }
        $('#sml-compose-modal').addClass('open');
    }

    $('#sml-toggle-cc').on('click', () => $('#sml-cmp-cc-wrap').slideToggle(120));
    $('#sml-toggle-bcc').on('click', () => $('#sml-cmp-bcc-wrap').slideToggle(120));

    $('#sml-cmp-tpl').on('change', function () {
        const id = $(this).val();
        const t = state.templates.find(x => String(x.id) === String(id));
        if (!t) return;
        if (t.subject && !$('#sml-cmp-subject').val()) $('#sml-cmp-subject').val(t.subject);
        const plain = htmlToPlainText(t.body_html || '');
        const cur = $('#sml-cmp-body').val();
        $('#sml-cmp-body').val(cur ? (plain + '\n\n' + cur) : plain);
    });

    $('#sml-compose-form').on('submit', function (e) {
        e.preventDefault();
        const $btn = $(this).find('button[type="submit"]').prop('disabled', true).text(tr('sending'));
        api('smp_lite_send_email', {
            account_id: $('#sml-cmp-from').val() || state.accountId || 0,
            to: $('#sml-cmp-to').val(),
            cc: $('#sml-cmp-cc').val(),
            bcc: $('#sml-cmp-bcc').val(),
            subject: $('#sml-cmp-subject').val(),
            body: $('#sml-cmp-body').val()
        }).done(res => {
            if (res && res.success) {
                toast(tr('email_sent'));
                $('#sml-compose-modal').removeClass('open');
                loadMessages();
            } else {
                toast((res && res.data && res.data.message) || 'Send failed.', true);
            }
        }).fail(() => toast(tr('toast_send_err'), true))
          .always(() => $btn.prop('disabled', false).text(tr('send_email')));
    });

    // --- Progressive Server-Safe Backfill ("Load All") ---
    function runBackfillStep() {
        if (state.backfillStopRequested) {
            state.backfillActive = false;
            $('#sml-backfill-bar').slideUp(150);
            $('#sml-backfill-btn').prop('disabled', false).removeClass('is-loading');
            setSyncPill('synced', 'Synced');
            toast('Load All stopped.');
            loadMessages();
            return;
        }
        api('smp_lite_backfill', { batch_size: 15, account_id: state.accountId }).done(res => {
            if (!res || !res.success) {
                state.backfillActive = false;
                $('#sml-backfill-bar').slideUp(150);
                $('#sml-backfill-btn').prop('disabled', false).removeClass('is-loading');
                setSyncPill('error', 'Sync Error');
                toast((res && res.data && res.data.message) || 'Load All failed.', true);
                return;
            }
            const d = res.data || {};
            const total = parseInt(d.total_remote || 0, 10);
            const synced = parseInt(d.synced_total || 0, 10);
            const pct = total > 0 ? Math.min(100, Math.round((synced / total) * 100)) : 100;
            $('#sml-backfill-fill').css('width', pct + '%');
            $('#sml-backfill-status').text('Synced ' + synced + ' / ' + total + ' emails (' + pct + '%) — server-safe micro-batches');

            if (d.done || d.remaining <= 0) {
                state.backfillActive = false;
                $('#sml-backfill-bar').slideUp(200);
                $('#sml-backfill-btn').prop('disabled', false).removeClass('is-loading');
                setSyncPill('synced', 'Synced');
                toast('All ' + total + ' emails loaded!');
                loadMessages();
                return;
            }
            // Adaptive cooldown (700ms to 2000ms) so shared hosting never gets throttled
            const elapsed = parseInt(d.elapsed_ms || 0, 10);
            const delay = Math.min(2000, Math.max(700, Math.round(elapsed * 0.25)));
            setTimeout(runBackfillStep, delay);
        }).fail(() => {
            state.backfillActive = false;
            $('#sml-backfill-bar').slideUp(150);
            $('#sml-backfill-btn').prop('disabled', false).removeClass('is-loading');
            setSyncPill('error', 'Sync Error');
            toast('Connection interrupted during Load All.', true);
        });
    }

    $('#sml-backfill-btn').on('click', function () {
        if (state.backfillActive) return;
        state.backfillActive = true;
        state.backfillStopRequested = false;
        $(this).prop('disabled', true).addClass('is-loading');
        setSyncPill('syncing', 'Loading...');
        $('#sml-backfill-fill').css('width', '4%');
        $('#sml-backfill-status').text('Starting server-safe progressive email sync...');
        $('#sml-backfill-bar').slideDown(150);
        runBackfillStep();
    });

    $('#sml-backfill-stop').on('click', () => {
        state.backfillStopRequested = true;
        $('#sml-backfill-status').text('Stopping after current micro-batch...');
    });

    // --- Multi-Account Connection Wizard ---
    function populateAccountForm(acc) {
        $('#sml-test-result').hide().empty();
        $('.sml-preset-btn').removeClass('active');
        if (acc) {
            $('#sml-acc-form-title').text('Edit Mailbox: ' + (acc.email_address || acc.name || ('#' + acc.id)));
            $('#sml-acc-id').val(acc.id);
            $('#sml-acc-provider').val(acc.provider || 'custom');
            $('#sml-acc-name').val(acc.name || '');
            $('#sml-acc-email').val(acc.email_address || '');
            $('#sml-acc-user').val(acc.username || '');
            $('#sml-acc-pass').val('').attr('placeholder', acc.has_password ? 'Saved (leave blank to keep)' : 'Enter password / app password');
            $('#sml-imap-host').val(acc.imap_host || '');
            $('#sml-imap-port').val(acc.imap_port || 993);
            $('#sml-imap-enc').val(acc.imap_encryption || 'ssl');
            $('#sml-smtp-host').val(acc.smtp_host || '');
            $('#sml-smtp-port').val(acc.smtp_port || 587);
            $('#sml-smtp-enc').val(acc.smtp_encryption || 'tls');
            $('#sml-acc-sig').val(acc.signature_html || '');
            $('#sml-acc-active').prop('checked', String(acc.is_active) !== '0');
            $('#sml-del-acc-btn').show();
            $('.sml-preset-btn[data-preset="' + (acc.provider || 'custom') + '"]').addClass('active');
        } else {
            $('#sml-acc-form')[0].reset();
            $('#sml-acc-form-title').text('Add New Mailbox');
            $('#sml-acc-id').val('0');
            $('#sml-acc-provider').val('custom');
            $('#sml-imap-port').val('993');
            $('#sml-imap-enc').val('ssl');
            $('#sml-smtp-port').val('587');
            $('#sml-smtp-enc').val('tls');
            $('#sml-acc-pass').val('').attr('placeholder', 'Enter password / app password');
            $('#sml-acc-active').prop('checked', true);
            $('#sml-del-acc-btn').hide();
        }
        renderAccountsList();
    }

    function renderAccountsList() {
        const $list = $('#sml-accounts-list').empty();
        const accs = state.accounts || [];
        const editingId = String($('#sml-acc-id').val() || '0');
        if (!accs.length) {
            $list.html('<div class="sml-empty">No mailboxes connected yet. Use the form below to add your first IMAP/SMTP account.</div>');
            return;
        }
        accs.forEach(a => {
            const isAct = String(a.is_active) !== '0';
            const isEditing = String(a.id) === editingId;
            const msgCount = parseInt(a.message_count || 0, 10);
            const syncLabel = a.last_sync_at ? ('Last sync: ' + a.last_sync_at) : 'Not synced yet';
            const $row = $(
                '<div class="sml-acc-row' + (!isAct ? ' is-paused' : '') + (isEditing ? ' is-editing' : '') + '">' +
                    '<div class="sml-acc-meta">' +
                        '<div><strong>' + esc(a.name || a.email_address) + '</strong> <span class="sml-badge">' + esc((a.provider || 'custom').toUpperCase()) + '</span> ' +
                        (isAct ? '<span class="sml-auth-pill sml-auth-pass">Active</span>' : '<span class="sml-auth-pill sml-auth-warn">Paused</span>') + '</div>' +
                        '<small>' + esc(a.email_address) + ' &bull; ' + esc(a.imap_host || 'No IMAP') + ' &bull; ' + msgCount + ' email(s) &bull; ' + esc(syncLabel) + '</small>' +
                        (a.last_error ? '<div class="sml-acc-err"><strong>Connection error:</strong> ' + esc(a.last_error) + '</div>' : '') +
                    '</div>' +
                    '<div class="sml-acc-actions">' +
                        '<label class="sml-switch" title="Enable / Pause mailbox"><input type="checkbox" class="sml-acc-toggle" ' + (isAct ? 'checked' : '') + '><span class="sml-slider"></span></label>' +
                        '<button type="button" class="sml-btn sml-btn-sm sml-acc-sync-btn"' + (!isAct ? ' disabled' : '') + '>Sync</button>' +
                        '<button type="button" class="sml-btn sml-btn-sm sml-acc-edit-btn">Edit</button>' +
                        '<button type="button" class="sml-btn sml-btn-danger-soft sml-btn-sm sml-acc-del-btn">' + esc(tr('delete')) + '</button>' +
                    '</div>' +
                '</div>'
            );

            $row.find('.sml-acc-toggle').on('change', function () {
                const $cb = $(this);
                const nextVal = $cb.is(':checked') ? 1 : 0;
                $cb.prop('disabled', true);
                api('smp_lite_toggle_account', { id: a.id, is_active: nextVal }).done(res => {
                    if (res && res.success) {
                        toast((res.data && res.data.message) || (nextVal ? 'Account enabled.' : 'Account paused.'));
                        loadAccount({ keepForm: true });
                    } else {
                        $cb.prop('checked', !nextVal);
                        toast((res && res.data && res.data.message) || 'Could not update account.', true);
                    }
                }).fail(() => {
                    $cb.prop('checked', !nextVal);
                    toast('Could not update account.', true);
                }).always(() => $cb.prop('disabled', false));
            });

            $row.find('.sml-acc-sync-btn').on('click', function () {
                const $b = $(this).prop('disabled', true).text('Syncing...');
                api('smp_lite_sync', { account_id: a.id }).done(res => {
                    if (res && res.success) {
                        toast((res.data && res.data.message) || 'Mailbox synced.');
                        loadAccount({ keepForm: true });
                        loadMessages();
                    } else {
                        toast((res && res.data && res.data.message) || 'Sync failed.', true);
                        loadAccount({ keepForm: true });
                    }
                }).fail(() => toast(tr('toast_sync_err'), true))
                  .always(() => $b.prop('disabled', false).text('Sync'));
            });

            $row.find('.sml-acc-edit-btn').on('click', () => {
                populateAccountForm(a);
                const card = document.getElementById('sml-acc-form-card');
                if (card && card.scrollIntoView) card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            });

            $row.find('.sml-acc-del-btn').on('click', () => {
                if (!window.confirm('Disconnect "' + (a.email_address || a.name) + '" and remove its local message cache? Other mailboxes will not be affected.')) return;
                api('smp_lite_delete_account', { id: a.id }).done(() => {
                    toast(tr('toast_acc_disc'));
                    if (String(state.accountId) === String(a.id)) {
                        state.accountId = 0;
                    }
                    if (String($('#sml-acc-id').val()) === String(a.id)) {
                        populateAccountForm(null);
                    }
                    loadAccount();
                    loadMessages();
                });
            });

            $list.append($row);
        });
    }

    function loadAccount(opts) {
        opts = opts || {};
        api('smp_lite_list_accounts').done(res => {
            if (!res || !res.success) return;
            const accs = res.data.accounts || [];
            state.accounts = accs;
            const currentAcc = (state.accountId > 0)
                ? (accs.find(a => String(a.id) === String(state.accountId)) || accs[0] || null)
                : (accs.find(a => String(a.is_active) !== '0') || accs[0] || null);
            state.account = currentAcc;
            updateSidebarAccount(currentAcc);
            if (!opts.keepForm) {
                const editingId = String($('#sml-acc-id').val() || '0');
                const editingAcc = editingId !== '0' ? accs.find(a => String(a.id) === editingId) : null;
                populateAccountForm(editingAcc || (accs.length === 1 ? accs[0] : null));
            } else {
                renderAccountsList();
            }
        });
    }

    $('#sml-add-acc-btn').on('click', () => {
        populateAccountForm(null);
        $('#sml-acc-name').trigger('focus');
    });

    $('#sml-sync-all-acc-btn').on('click', function () {
        const $b = $(this).prop('disabled', true).text('Syncing...');
        api('smp_lite_sync', { account_id: 0 }).done(res => {
            if (res && res.success) {
                toast((res.data && res.data.message) || 'All active mailboxes synced.');
                loadAccount({ keepForm: true });
                loadMessages();
            } else {
                toast((res && res.data && res.data.message) || 'Sync failed.', true);
                loadAccount({ keepForm: true });
            }
        }).fail(() => toast(tr('toast_sync_err'), true))
          .always(() => $b.prop('disabled', false).text('Sync All Active'));
    });

    $('.sml-preset-btn').on('click', function () {
        const key = $(this).data('preset');
        const p = (cfg.presets || {})[key];
        if (!p) return;
        $('.sml-preset-btn').removeClass('active');
        $(this).addClass('active');
        $('#sml-acc-provider').val(key);
        if (p.imap_host) $('#sml-imap-host').val(p.imap_host);
        if (p.imap_port) $('#sml-imap-port').val(p.imap_port);
        if (p.imap_enc) $('#sml-imap-enc').val(p.imap_enc);
        if (p.smtp_host) $('#sml-smtp-host').val(p.smtp_host);
        if (p.smtp_port) $('#sml-smtp-port').val(p.smtp_port);
        if (p.smtp_enc) $('#sml-smtp-enc').val(p.smtp_enc);
        if (p.hint) {
            $('#sml-preset-hint').text(p.hint).show();
        } else {
            $('#sml-preset-hint').hide();
        }
    });

    function getAccountFormData() {
        return {
            id: $('#sml-acc-id').val(),
            provider: $('#sml-acc-provider').val(),
            name: $('#sml-acc-name').val(),
            email_address: $('#sml-acc-email').val(),
            username: $('#sml-acc-user').val(),
            password: $('#sml-acc-pass').val(),
            imap_host: $('#sml-imap-host').val(),
            imap_port: $('#sml-imap-port').val(),
            imap_encryption: $('#sml-imap-enc').val(),
            smtp_host: $('#sml-smtp-host').val(),
            smtp_port: $('#sml-smtp-port').val(),
            smtp_encryption: $('#sml-smtp-enc').val(),
            signature_html: $('#sml-acc-sig').val(),
            is_active: $('#sml-acc-active').is(':checked') ? 1 : 0
        };
    }

    $('#sml-test-btn').on('click', function () {
        const $btn = $(this).prop('disabled', true).text('Testing...');
        const $out = $('#sml-test-result').show().html('Testing IMAP &amp; SMTP connection...');
        api('smp_lite_test_account', getAccountFormData()).done(res => {
            const d = (res && res.data) || {};
            const imapOk = !!d.imap_ok;
            const smtpOk = !!d.smtp_ok;
            $out.html(
                '<div><strong>IMAP:</strong> ' + (imapOk ? '<span class="sml-auth-pill sml-auth-pass">OK</span> ' : '<span class="sml-auth-pill sml-auth-fail">Failed</span> ') + esc(d.imap_msg || '') + '</div>' +
                '<div><strong>SMTP:</strong> ' + (smtpOk ? '<span class="sml-auth-pill sml-auth-pass">OK</span> ' : '<span class="sml-auth-pill sml-auth-fail">Failed</span> ') + esc(d.smtp_msg || '') + '</div>'
            );
        }).fail(() => $out.text('Connection test failed.'))
          .always(() => $btn.prop('disabled', false).text(tr('test_conn')));
    });

    $('#sml-acc-form').on('submit', function (e) {
        e.preventDefault();
        api('smp_lite_save_account', getAccountFormData()).done(res => {
            if (res && res.success) {
                if (res.data && res.data.id) {
                    $('#sml-acc-id').val(res.data.id);
                }
                toast(res.data.message || 'Account saved.');
                loadAccount();
                loadMessages();
            } else {
                toast((res && res.data && res.data.message) || 'Could not save account.', true);
            }
        });
    });

    $('#sml-del-acc-btn').on('click', function () {
        const id = $('#sml-acc-id').val();
        if (!id || id === '0') return;
        if (!window.confirm('Disconnect this email account and remove its local message cache?')) return;
        api('smp_lite_delete_account', { id: id }).done(() => {
            toast(tr('toast_acc_disc'));
            $('#sml-acc-form')[0].reset();
            $('#sml-acc-id').val('0');
            $('#sml-del-acc-btn').hide();
            updateSidebarAccount(null);
            loadMessages();
        });
    });

    // --- Categories ---
    function loadCategories() {
        api('smp_lite_list_categories').done(res => {
            if (!res || !res.success) return;
            state.categories = res.data.categories || [];
            renderCatFilterBar();
            const $list = $('#sml-cat-list').empty();
            if (!state.categories.length) {
                $list.html('<div class="sml-empty">No categories yet. Create your first category above.</div>');
                return;
            }
            state.categories.forEach(c => {
                const isAct = String(c.is_active) !== '0';
                const $row = $(
                    '<div class="sml-list-row">' +
                        '<div style="display:flex;align-items:center;gap:9px;"><span class="sml-dot" style="width:12px;height:12px;background:' + esc(c.color || '#3b82f6') + '"></span><strong>' + esc(c.name) + '</strong></div>' +
                        '<div style="display:flex;align-items:center;gap:10px;">' +
                            '<label class="sml-switch" title="Toggle active"><input type="checkbox" class="sml-cat-toggle" ' + (isAct ? 'checked' : '') + '><span class="sml-slider"></span></label>' +
                            '<button type="button" class="sml-btn sml-btn-danger-soft sml-btn-sm sml-cat-del-btn">' + esc(tr('delete')) + '</button>' +
                        '</div>' +
                    '</div>'
                );
                $row.find('.sml-cat-toggle').on('change', function () {
                    const $cb = $(this);
                    const nextVal = $cb.is(':checked') ? 1 : 0;
                    $cb.prop('disabled', true);
                    api('smp_lite_save_category', { id: c.id, toggle_only: 1, is_active: nextVal }).done(res => {
                        if (res && res.success) {
                            c.is_active = nextVal;
                            if (!nextVal && state.categoryId === parseInt(c.id, 10)) {
                                state.categoryId = 0;
                            }
                            renderCatFilterBar();
                            toast(res.data && res.data.message ? res.data.message : (nextVal ? 'Category enabled.' : 'Category disabled.'));
                        } else {
                            $cb.prop('checked', !nextVal);
                            toast((res && res.data && res.data.message) || 'Could not update category.', true);
                        }
                    }).fail(() => {
                        $cb.prop('checked', !nextVal);
                        toast('Could not update category.', true);
                    }).always(() => $cb.prop('disabled', false));
                });
                $row.find('.sml-cat-del-btn').on('click', () => {
                    api('smp_lite_delete_category', { id: c.id }).done(() => { toast(tr('toast_cat_del')); loadCategories(); });
                });
                $list.append($row);
            });
        });
    }

    $('#sml-cat-form').on('submit', function (e) {
        e.preventDefault();
        api('smp_lite_save_category', {
            name: $('#sml-cat-name').val(),
            color: $('#sml-cat-color').val()
        }).done(res => {
            if (res && res.success) {
                $('#sml-cat-name').val('');
                toast(tr('toast_cat_add'));
                loadCategories();
            } else {
                toast((res && res.data && res.data.message) || 'Could not save category.', true);
            }
        }).fail(xhr => {
            const msg = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
            toast(msg || 'Could not save category.', true);
        });
    });

    // --- Templates ---
    function loadTemplates() {
        api('smp_lite_list_templates').done(res => {
            if (!res || !res.success) return;
            state.templates = res.data.templates || [];
            const $list = $('#sml-tpl-list').empty();
            if (!state.templates.length) {
                $list.html('<div class="sml-empty">No templates yet. Create your first quick reply template above.</div>');
                return;
            }
            state.templates.forEach(t => {
                const $row = $(
                    '<div class="sml-list-row">' +
                        '<div><strong>' + esc(t.name) + '</strong><small>' + esc(t.subject || 'No subject') + '</small></div>' +
                        '<button type="button" class="sml-btn sml-btn-danger-soft sml-btn-sm">' + esc(tr('delete')) + '</button>' +
                    '</div>'
                );
                $row.find('button').on('click', () => {
                    api('smp_lite_delete_template', { id: t.id }).done(() => { toast(tr('toast_tpl_del')); loadTemplates(); });
                });
                $list.append($row);
            });
        });
    }

    $('#sml-tpl-form').on('submit', function (e) {
        e.preventDefault();
        api('smp_lite_save_template', {
            name: $('#sml-tpl-name').val(),
            subject: $('#sml-tpl-subject').val(),
            body_html: $('#sml-tpl-body').val()
        }).done(res => {
            if (res && res.success) {
                $('#sml-tpl-form')[0].reset();
                toast(tr('toast_tpl_save'));
                loadTemplates();
            } else {
                toast((res && res.data && res.data.message) || 'Could not save template.', true);
            }
        }).fail(xhr => {
            const msg = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
            toast(msg || 'Could not save template.', true);
        });
    });

    // --- System Check ---
    function runHealthCheck() {
        const $out = $('#sml-health-out').html('<div class="sml-empty">Running checks...</div>');
        api('smp_lite_system_health').done(res => {
            const checks = (res && res.data && res.data.checks) || [];
            $out.empty();
            checks.forEach(ch => {
                const ok = !!ch.ok;
                const detail = ok ? (ch.value || 'OK') : ((ch.value ? ch.value + ' — ' : '') + (ch.action || ''));
                $out.append(
                    '<div class="sml-list-row">' +
                        '<div><strong>' + esc(ch.label || '') + '</strong><small>' + esc(detail) + '</small></div>' +
                        '<span class="sml-auth-pill ' + (ok ? 'sml-auth-pass' : 'sml-auth-warn') + '">' + (ok ? 'OK' : 'Check') + '</span>' +
                    '</div>'
                );
            });
        });
    }

    $('#sml-run-health').on('click', runHealthCheck);

    // --- Settings & Language Switcher ---
    $('#sml-lang-select').on('change', function () {
        const lang = $(this).val();
        $('#sml-set-lang').val(lang);
        applyLanguage(lang);
        api('smp_lite_save_settings', { language: lang }).done(() => toast(tr('settings_saved')));
    });

    $('#sml-settings-form').on('submit', function (e) {
        e.preventDefault();
        const lang = $('#sml-set-lang').val() || 'auto';
        const pp = Math.max(10, Math.min(500, parseInt($('#sml-set-per-page').val() || '50', 10) || 50));
        api('smp_lite_save_settings', {
            privacy_shield: $('#sml-set-shield').is(':checked') ? 1 : 0,
            delete_on_uninstall: $('#sml-set-delete-un').is(':checked') ? 1 : 0,
            inbox_per_page: pp,
            language: lang
        }).done(res => {
            if (res && res.data && res.data.activeLocale) {
                applyLanguage(res.data.activeLocale);
            }
            state.perPage = pp;
            localStorage.setItem('smp_lite_per_page', String(pp));
            syncPerPageSelect();
            toast(tr('settings_saved'));
        });
    });

    // --- Sync Trigger ---
    function triggerSync() {
        const $btn = $('#sml-sync-btn').prop('disabled', true).addClass('is-loading');
        setSyncPill('syncing', 'Syncing...');
        api('smp_lite_sync', { account_id: state.accountId }).done(res => {
            if (res && res.success) {
                const count = (res.data && typeof res.data.new_count !== 'undefined') ? res.data.new_count : 0;
                setSyncPill('synced', 'Synced');
                toast((res.data && res.data.message) || ('Synced ' + count + ' new email(s).'));
                state.page = 1;
                loadMessages();
            } else {
                setSyncPill('error', 'Sync Error');
                toast((res && res.data && res.data.message) || 'Sync failed.', true);
            }
        }).fail(() => {
            setSyncPill('error', 'Sync Error');
            toast(tr('toast_sync_err'), true);
        }).always(() => $btn.prop('disabled', false).removeClass('is-loading'));
    }

    // --- Event Bindings ---
    $('.sml-nav-item[data-folder]').on('click', function () {
        $('.sml-nav-item').removeClass('active');
        $(this).addClass('active');
        state.folder = $(this).data('folder');
        state.page = 1;
        showView('inbox');
        loadMessages();
    });

    $('.sml-nav-item[data-view]').on('click', function () {
        $('.sml-nav-item').removeClass('active');
        $(this).addClass('active');
        showView($(this).data('view'));
    });

    $('#sml-account-switcher').on('change', function () {
        state.accountId = parseInt($(this).val() || '0', 10) || 0;
        state.page = 1;
        if (state.view !== 'inbox') showView('inbox');
        loadMessages();
    });

    $('#sml-sb-account-btn').on('click', () => {
        $('.sml-nav-item').removeClass('active');
        $('.sml-nav-item[data-view="account"]').addClass('active');
        showView('account');
    });

    $('#sml-sync-pill, #sml-sync-btn').on('click', triggerSync);
    $('#sml-theme-btn').on('click', cycleTheme);
    $('#sml-menu-btn').on('click', () => $app.toggleClass('mob-nav-open'));
    $('#sml-mob-close, #sml-mob-backdrop').on('click', () => $app.removeClass('mob-nav-open'));
    $('#sml-open-compose, #sml-mobile-fab').on('click', () => openCompose({}));

    // Inbox Toolbar Bindings
    $('#sml-select-all').on('change', function () {
        const checked = $(this).is(':checked');
        state.selectedIds.clear();
        $('.sml-row-cb').each(function () {
            $(this).prop('checked', checked);
            const $row = $(this).closest('.sml-msg-row');
            $row.toggleClass('is-selected', checked);
            if (checked) state.selectedIds.add(parseInt($row.data('id'), 10));
        });
        updateBulkUI();
    });

    $('[data-bulk]').on('click', function () {
        const op = $(this).data('bulk');
        const ids = Array.from(state.selectedIds);
        if (!ids.length) return;
        if (op === 'delete_permanently' && !window.confirm('Permanently delete ' + ids.length + ' selected email(s)?')) return;
        api('smp_lite_bulk_action', { op: op, ids: ids }).done(res => {
            if (res && res.success) {
                toast('Updated ' + ids.length + ' email(s).');
                clearSelection();
                loadMessages();
            } else {
                toast((res && res.data && res.data.message) || 'Bulk action failed.', true);
            }
        });
    });

    $('.sml-pill[data-read-filter]').on('click', function () {
        $('.sml-pill[data-read-filter]').removeClass('active');
        $(this).addClass('active');
        state.readFilter = $(this).data('read-filter');
        state.page = 1;
        loadMessages();
    });

    $('#sml-sort-order').on('change', function () {
        state.sortOrder = $(this).val();
        state.page = 1;
        loadMessages();
    });

    $('#sml-per-page').on('change', function () {
        const val = $(this).val();
        let next = state.perPage;
        if (val === 'custom') {
            const raw = window.prompt('Enter emails per page (10–500):', String(state.perPage));
            if (raw === null) {
                syncPerPageSelect();
                return;
            }
            const parsed = parseInt(raw, 10);
            if (isNaN(parsed) || parsed < 10 || parsed > 500) {
                toast('Please enter a number between 10 and 500.', true);
                syncPerPageSelect();
                return;
            }
            next = parsed;
        } else {
            next = parseInt(val, 10) || 50;
        }
        state.perPage = next;
        state.page = 1;
        localStorage.setItem('smp_lite_per_page', String(next));
        $('#sml-set-per-page').val(next);
        syncPerPageSelect();
        loadMessages();
    });

    $('#sml-page-prev').on('click', () => {
        if (state.page > 1) {
            state.page--;
            loadMessages();
        }
    });

    $('#sml-page-next').on('click', () => {
        if (state.page < state.totalPages) {
            state.page++;
            loadMessages();
        }
    });

    $('#sml-lazy-more-btn').on('click', () => {
        if (state.hasMoreChunks && !state.loadingMessages) {
            loadMessages({ appendChunk: true });
        }
    });

    let searchTimer = null;
    $('#sml-search').on('input', function () {
        clearTimeout(searchTimer);
        state.search = $(this).val();
        searchTimer = setTimeout(() => {
            if (state.view === 'inbox') {
                state.page = 1;
                loadMessages();
            }
        }, 280);
    }).on('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            clearTimeout(searchTimer);
            state.search = $(this).val();
            if (state.view !== 'inbox') showView('inbox');
            state.page = 1;
            loadMessages();
        }
    });

    $('#sml-flt-att').on('click', function () {
        state.hasAttachment = !state.hasAttachment;
        $(this).toggleClass('active', state.hasAttachment).attr('aria-pressed', state.hasAttachment ? 'true' : 'false');
        state.page = 1;
        loadMessages();
    });

    $('#sml-flt-date').on('change', function () {
        state.dateRange = $(this).val() || '';
        $(this).toggleClass('is-active', !!state.dateRange);
        state.page = 1;
        loadMessages();
    });

    function applyTextFilters() {
        state.filterFrom = ($('#sml-flt-from').val() || '').trim();
        state.filterTo = ($('#sml-flt-to').val() || '').trim();
        state.filterExclude = ($('#sml-flt-exclude').val() || '').trim();
        state.page = 1;
        loadMessages();
    }

    $('#sml-flt-from, #sml-flt-to, #sml-flt-exclude').on('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            applyTextFilters();
        }
    }).on('change', applyTextFilters);

    $('#sml-flt-clear').on('click', function () {
        state.search = '';
        state.categoryId = 0;
        state.readFilter = 'all';
        state.hasAttachment = false;
        state.dateRange = '';
        state.filterFrom = '';
        state.filterTo = '';
        state.filterExclude = '';
        state.page = 1;
        $('#sml-search, #sml-flt-from, #sml-flt-to, #sml-flt-exclude').val('');
        $('#sml-flt-date').val('').removeClass('is-active');
        $('#sml-flt-att').removeClass('active').attr('aria-pressed', 'false');
        $('.sml-pill[data-read-filter]').removeClass('active').filter('[data-read-filter="all"]').addClass('active');
        renderCatFilterBar();
        loadMessages();
    });

    $(document).on('click', '[data-close]', function () {
        $('#' + $(this).data('close')).removeClass('open');
    });

    $('.sml-modal-bg').on('click', function (e) {
        if (e.target === this) $(this).removeClass('open');
    });

    // --- Boot ---
    applyTheme();
    applyLanguage(state.locale);
    syncPerPageSelect();
    loadCategories();
    loadTemplates();
    loadMessages();
})(jQuery);
