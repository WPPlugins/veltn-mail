<?php
if (!defined('ABSPATH')) {
    exit;
}

class SMP_Lite_Admin
{
    public static function init()
    {
        add_action('admin_menu', [__CLASS__, 'register_menu']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
    }

    public static function register_menu()
    {
        add_menu_page(
            'Veltn Mail',
            'Veltn Mail',
            'manage_options',
            'veltn-mail',
            [__CLASS__, 'render_app'],
            'dashicons-email-alt',
            26
        );
    }

    public static function enqueue_assets($hook)
    {
        if ($hook !== 'toplevel_page_veltn-mail') {
            return;
        }
        wp_enqueue_style('smp-lite-css', SMP_LITE_URL . 'assets/css/smp-lite.css', [], SMP_LITE_VERSION);
        wp_enqueue_script('smp-lite-js', SMP_LITE_URL . 'assets/js/smp-lite.js', ['jquery'], SMP_LITE_VERSION, true);

        $savedLang = get_option('smp_lite_language', 'auto');
        $activeLoc = SMP_Lite_I18n::get_active_locale();
        $perPage   = (int)get_option('smp_lite_inbox_per_page', 50);
        if ($perPage < 10 || $perPage > 500) {
            $perPage = 50;
        }

        wp_localize_script('smp-lite-js', 'smpLiteCfg', [
            'ajaxUrl'      => admin_url('admin-ajax.php'),
            'nonce'        => wp_create_nonce('smp_lite_nonce'),
            'presets'      => SMP_Lite_Mail::get_presets(),
            'proUrl'       => SMP_LITE_PRO_URL,
            'buyUrl'       => SMP_LITE_BUY_URL,
            'savedLang'    => $savedLang,
            'activeLocale' => $activeLoc,
            'inboxPerPage' => $perPage,
            'langs'        => SMP_Lite_I18n::get_languages(),
            'i18n'         => SMP_Lite_I18n::get_all_strings(),
        ]);
    }

    private static function icon($name, $cls = 'sml-ico')
    {
        $paths = [
            'compose'   => '<path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 1 1 3 3L7 19l-4 1 1-4Z"/>',
            'inbox'     => '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
            'star'      => '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
            'important' => '<path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/>',
            'sent'      => '<line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>',
            'archive'   => '<polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/>',
            'trash'     => '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
            'account'   => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>',
            'tag'       => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
            'template'  => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
            'health'    => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
            'settings'  => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
            'sync'      => '<polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>',
            'download'  => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
            'search'    => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
            'menu'      => '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
            'close'     => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
            'users'     => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
            'sparkles'  => '<path d="m12 3-1.912 5.813a2 2 0 0 1-1.275 1.275L3 12l5.813 1.912a2 2 0 0 1 1.275 1.275L12 21l1.912-5.813a2 2 0 0 1 1.275-1.275L21 12l-5.813-1.912a2 2 0 0 1-1.275-1.275L12 3Z"/>',
            'globe'     => '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>',
            'cloud'     => '<path d="M18 10h-1.26A8 8 0 1 0 9 20h9a5 5 0 0 0 0-10z"/>',
            'crown'     => '<path d="m2 4 3 12h14l3-12-6 7-4-7-4 7-6-7zm3 16h14"/>',
            'chevron_l' => '<polyline points="15 18 9 12 15 6"/>',
            'chevron_r' => '<polyline points="9 18 15 12 9 6"/>',
            'shield'    => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        ];
        $inner = isset($paths[$name]) ? $paths[$name] : '';
        return '<svg class="' . esc_attr($cls) . '" viewBox="0 0 24 24" aria-hidden="true">' . $inner . '</svg>';
    }

    private static function allowed_svg_tags()
    {
        return [
            'svg'      => ['class' => true, 'viewbox' => true, 'aria-hidden' => true],
            'path'     => ['d' => true],
            'polyline' => ['points' => true],
            'polygon'  => ['points' => true],
            'line'     => ['x1' => true, 'y1' => true, 'x2' => true, 'y2' => true],
            'rect'     => ['x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true],
            'circle'   => ['cx' => true, 'cy' => true, 'r' => true],
        ];
    }

    private static function render_icon($name, $cls = 'sml-ico')
    {
        echo wp_kses(self::icon($name, $cls), self::allowed_svg_tags());
    }

    public static function render_app()
    {
        $shieldOn  = get_option('smp_lite_privacy_shield', '1') === '1';
        $delOnUn   = get_option('smp_lite_delete_data_on_uninstall', '0') === '1';
        $savedLang = get_option('smp_lite_language', 'auto');
        $perPage   = (int)get_option('smp_lite_inbox_per_page', 50);
        if ($perPage < 10 || $perPage > 500) {
            $perPage = 50;
        }
        $activeLoc = SMP_Lite_I18n::get_active_locale();
        $isRtl     = SMP_Lite_I18n::is_rtl($activeLoc);
        $langs     = SMP_Lite_I18n::get_languages();
        $presets   = SMP_Lite_Mail::get_presets();
        $t         = function ($k) use ($activeLoc) { return SMP_Lite_I18n::t($k, $activeLoc); };
        ?>
        <div id="smp-lite-app" class="<?php echo $isRtl ? 'sml-rtl' : ''; ?>" dir="<?php echo $isRtl ? 'rtl' : 'ltr'; ?>">
            <div class="sml-mob-backdrop" id="sml-mob-backdrop"></div>

            <!-- SIDEBAR (Matches Veltn Mail Enterprise layout & visual system) -->
            <aside class="sml-sidebar" id="sml-sidebar">
                <div class="sml-brand">
                    <div class="sml-brand-left">
                        <img src="<?php echo esc_url(SMP_LITE_URL . 'assets/images/veltn-mail-icon-192.png'); ?>" alt="Veltn Mail" class="sml-logo">
                        <div>
                            <div class="sml-brand-title">Veltn Mail</div>
                            <small data-i18n="brand_sub"><?php echo esc_html($t('brand_sub')); ?></small>
                        </div>
                    </div>
                    <button type="button" class="sml-mob-close" id="sml-mob-close" aria-label="Close menu"><?php self::render_icon('close'); ?></button>
                </div>

                <!-- Sidebar Account & Live Sync Pill (Pro-style) -->
                <div class="sml-sb-account-box">
                    <div class="sml-sb-account-hdr">
                        <span class="sml-sb-account-lbl">MAILBOX</span>
                        <button type="button" class="sml-synced-pill is-ready" id="sml-sync-pill" title="Click to sync inbox">
                            <span id="sml-sync-pill-text">Ready</span>
                        </button>
                    </div>
                    <button type="button" class="sml-sb-account-card" id="sml-sb-account-btn">
                        <span class="sml-sb-acc-avatar" id="sml-sb-acc-avatar">@</span>
                        <span class="sml-sb-acc-info">
                            <strong id="sml-sb-acc-name">Connect Mailbox</strong>
                            <small id="sml-sb-acc-email">Click to configure IMAP/SMTP</small>
                        </span>
                    </button>
                    <select id="sml-account-switcher" class="sml-sb-switcher" aria-label="Filter inbox by mailbox" style="display:none;">
                        <option value="0" data-i18n="all_mailboxes"><?php echo esc_html($t('all_mailboxes')); ?></option>
                    </select>
                </div>

                <button type="button" class="sml-btn-compose" id="sml-open-compose">
                    <?php self::render_icon('compose'); ?>
                    <span data-i18n="compose"><?php echo esc_html($t('compose')); ?></span>
                </button>

                <div class="sml-nav-section-title">MAILBOX</div>
                <nav class="sml-nav">
                    <button type="button" class="sml-nav-item active" data-folder="inbox">
                        <?php self::render_icon('inbox'); ?>
                        <span data-i18n="inbox"><?php echo esc_html($t('inbox')); ?></span>
                        <span class="sml-nav-badge" id="sml-cnt-inbox">0</span>
                    </button>
                    <button type="button" class="sml-nav-item" data-folder="starred">
                        <?php self::render_icon('star'); ?>
                        <span data-i18n="starred"><?php echo esc_html($t('starred')); ?></span>
                        <span class="sml-nav-badge sml-nav-badge-muted" id="sml-cnt-starred">0</span>
                    </button>
                    <button type="button" class="sml-nav-item" data-folder="important">
                        <?php self::render_icon('important'); ?>
                        <span>Important</span>
                        <span class="sml-nav-badge sml-nav-badge-muted" id="sml-cnt-important">0</span>
                    </button>
                    <button type="button" class="sml-nav-item" data-folder="sent">
                        <?php self::render_icon('sent'); ?>
                        <span data-i18n="sent"><?php echo esc_html($t('sent')); ?></span>
                        <span class="sml-nav-badge sml-nav-badge-muted" id="sml-cnt-sent">0</span>
                    </button>
                    <button type="button" class="sml-nav-item" data-folder="archive">
                        <?php self::render_icon('archive'); ?>
                        <span data-i18n="archive"><?php echo esc_html($t('archive')); ?></span>
                        <span class="sml-nav-badge sml-nav-badge-muted" id="sml-cnt-archive">0</span>
                    </button>
                    <button type="button" class="sml-nav-item" data-folder="trash">
                        <?php self::render_icon('trash'); ?>
                        <span data-i18n="trash"><?php echo esc_html($t('trash')); ?></span>
                        <span class="sml-nav-badge sml-nav-badge-muted" id="sml-cnt-trash">0</span>
                    </button>
                </nav>

                <div class="sml-nav-section-title">WORKSPACE</div>
                <nav class="sml-nav">
                    <button type="button" class="sml-nav-item" data-view="account">
                        <?php self::render_icon('account'); ?>
                        <span data-i18n="account"><?php echo esc_html($t('account')); ?></span>
                    </button>
                    <button type="button" class="sml-nav-item" data-view="categories">
                        <?php self::render_icon('tag'); ?>
                        <span data-i18n="categories"><?php echo esc_html($t('categories')); ?></span>
                    </button>
                    <button type="button" class="sml-nav-item" data-view="templates">
                        <?php self::render_icon('template'); ?>
                        <span data-i18n="templates"><?php echo esc_html($t('templates')); ?></span>
                    </button>
                    <button type="button" class="sml-nav-item" data-view="health">
                        <?php self::render_icon('health'); ?>
                        <span data-i18n="health"><?php echo esc_html($t('health')); ?></span>
                    </button>
                    <button type="button" class="sml-nav-item" data-view="settings">
                        <?php self::render_icon('settings'); ?>
                        <span data-i18n="settings"><?php echo esc_html($t('settings')); ?></span>
                    </button>
                </nav>

                <!-- Single modest informational link for separate commercial editions (WP.org Guidelines 5 & 11) -->
                <nav class="sml-nav" style="margin-top:8px;">
                    <button type="button" class="sml-nav-item sml-nav-pro" data-view="pro">
                        <?php self::render_icon('crown'); ?>
                        <span data-i18n="pro_features"><?php echo esc_html($t('pro_features')); ?></span>
                    </button>
                </nav>
            </aside>

            <!-- MAIN CONTENT AREA -->
            <main class="sml-main">
                <!-- TOP BAR -->
                <header class="sml-topbar">
                    <button type="button" class="sml-btn sml-btn-icon sml-mob-only" id="sml-menu-btn" aria-label="Menu">
                        <?php self::render_icon('menu'); ?>
                    </button>
                    <div class="sml-search-wrap">
                        <?php self::render_icon('search', 'sml-ico sml-search-ico'); ?>
                        <input type="search" id="sml-search" placeholder="<?php echo esc_attr($t('search_ph')); ?>" data-i18n-ph="search_ph">
                    </div>
                    <div class="sml-top-actions">
                        <select id="sml-lang-select" class="sml-lang-sel" aria-label="<?php echo esc_attr($t('lang_label')); ?>" title="<?php echo esc_attr($t('lang_label')); ?>">
                            <?php foreach ($langs as $code => $meta): ?>
                                <option value="<?php echo esc_attr($code); ?>" <?php selected($activeLoc, $code); ?>><?php echo esc_html($meta['label']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="button" class="sml-btn" id="sml-sync-btn" title="Sync latest emails">
                            <?php self::render_icon('sync'); ?>
                            <span class="sml-hide-xs" data-i18n="sync"><?php echo esc_html($t('sync')); ?></span>
                        </button>
                        <button type="button" class="sml-btn" id="sml-backfill-btn" title="Load older emails progressively without slowing down the server">
                            <?php self::render_icon('download'); ?>
                            <span class="sml-hide-sm">Load All</span>
                        </button>
                        <button type="button" class="sml-btn sml-btn-icon sml-theme-btn is-auto" id="sml-theme-btn" title="Theme: Auto (Device Sync)" aria-label="Theme: Auto"></button>
                    </div>
                </header>

                <!-- BACKFILL LIVE PROGRESS BANNER (hidden until active) -->
                <div id="sml-backfill-bar" class="sml-backfill-bar" style="display:none;">
                    <div class="sml-backfill-top">
                        <span id="sml-backfill-status">Loading emails in safe micro-batches...</span>
                        <button type="button" class="sml-btn sml-btn-sm sml-btn-danger-soft" id="sml-backfill-stop">Stop</button>
                    </div>
                    <div class="sml-progress-track">
                        <div class="sml-progress-fill" id="sml-backfill-fill" style="width:0%;"></div>
                    </div>
                </div>

                <!-- INBOX VIEW -->
                <section class="sml-view active" id="sml-view-inbox">
                    <!-- Gmail-style Inbox Toolbar -->
                    <div class="sml-inbox-toolbar">
                        <div class="sml-toolbar-left">
                            <label class="sml-select-all-wrap" title="Select all loaded emails">
                                <input type="checkbox" id="sml-select-all">
                            </label>

                            <!-- Bulk Action Controls (shown when >=1 email selected) -->
                            <div class="sml-bulk-actions" id="sml-bulk-actions" style="display:none;">
                                <span class="sml-bulk-count" id="sml-bulk-count">0</span>
                                <button type="button" class="sml-btn sml-btn-sm" data-bulk="mark_read" title="Mark read">Read</button>
                                <button type="button" class="sml-btn sml-btn-sm" data-bulk="mark_unread" title="Mark unread">Unread</button>
                                <button type="button" class="sml-btn sml-btn-sm" data-bulk="archive" title="Archive">Archive</button>
                                <button type="button" class="sml-btn sml-btn-sm sml-btn-danger-soft" data-bulk="trash" title="Move to Trash">Trash</button>
                                <button type="button" class="sml-btn sml-btn-sm" data-bulk="restore" id="sml-bulk-restore" style="display:none;">Restore</button>
                                <button type="button" class="sml-btn sml-btn-sm sml-btn-danger" data-bulk="delete_permanently" id="sml-bulk-perm" style="display:none;">Delete</button>
                            </div>

                            <!-- Filter Pills (shown when nothing selected) -->
                            <div class="sml-filter-pills" id="sml-filter-pills">
                                <button type="button" class="sml-pill active" data-read-filter="all">All</button>
                                <button type="button" class="sml-pill" data-read-filter="unread">Unread</button>
                                <button type="button" class="sml-pill" data-read-filter="starred">Starred</button>
                            </div>
                        </div>

                        <div class="sml-toolbar-right">
                            <select id="sml-sort-order" class="sml-mini-sel" title="Sort order">
                                <option value="desc">Newest</option>
                                <option value="asc">Oldest</option>
                            </select>

                            <!-- Gmail-style Per-Page & Pagination -->
                            <div class="sml-pager-wrap">
                                <select id="sml-per-page" class="sml-mini-sel" title="Emails per page">
                                    <option value="30" <?php selected($perPage, 30); ?>>30 / page</option>
                                    <option value="50" <?php selected($perPage, 50); ?>>50 / page</option>
                                    <option value="100" <?php selected($perPage, 100); ?>>100 / page</option>
                                    <option value="150" <?php selected($perPage, 150); ?>>150 / page</option>
                                    <option value="200" <?php selected($perPage, 200); ?>>200 / page</option>
                                    <option value="custom" <?php echo !in_array($perPage, [30, 50, 100, 150, 200], true) ? 'selected' : ''; ?>>Custom...</option>
                                </select>
                                <span class="sml-pager-info" id="sml-pager-info">0 of 0</span>
                                <div class="sml-pager-btns">
                                    <button type="button" class="sml-btn sml-btn-icon sml-btn-sm" id="sml-page-prev" title="Previous page" disabled><?php self::render_icon('chevron_l', 'sml-ico sml-ico-sm'); ?></button>
                                    <button type="button" class="sml-btn sml-btn-icon sml-btn-sm" id="sml-page-next" title="Next page" disabled><?php self::render_icon('chevron_r', 'sml-ico sml-ico-sm'); ?></button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Gmail-Style Search Filter Chips -->
                    <div id="sml-adv-filters" class="sml-adv-filter-bar">
                        <button type="button" class="sml-filter-chip" id="sml-flt-att" aria-pressed="false">Has attachment</button>
                        <select id="sml-flt-date" class="sml-mini-sel sml-filter-sel" title="Date range">
                            <option value="">Any time</option>
                            <option value="today">Today</option>
                            <option value="yesterday">Yesterday</option>
                            <option value="7d">Last 7 days</option>
                            <option value="30d">Last 30 days</option>
                            <option value="90d">Last 90 days</option>
                            <option value="older_1y">Older than 1 year</option>
                        </select>
                        <input type="text" id="sml-flt-from" class="sml-filter-input" placeholder="From..." title="Filter by sender">
                        <input type="text" id="sml-flt-to" class="sml-filter-input" placeholder="To..." title="Filter by recipient">
                        <input type="text" id="sml-flt-exclude" class="sml-filter-input" placeholder="Doesn't have..." title="Exclude keyword">
                        <button type="button" class="sml-link-btn sml-filter-clear" id="sml-flt-clear" style="display:none;">Clear filters</button>
                    </div>

                    <!-- Category Filter Strip -->
                    <div id="sml-cat-filter-bar" class="sml-chip-bar" style="display:none;"></div>

                    <!-- Email List Container -->
                    <div id="sml-msg-list" class="sml-msg-list">
                        <div class="sml-empty" data-i18n="loading"><?php echo esc_html($t('loading')); ?></div>
                    </div>

                    <!-- Lazy-Load Footer Sentinel + Manual Fallback -->
                    <div id="sml-lazy-footer" class="sml-lazy-footer" style="display:none;">
                        <span id="sml-lazy-status" class="sml-muted"></span>
                        <button type="button" class="sml-btn sml-btn-sm" id="sml-lazy-more-btn" style="display:none;">Load more emails</button>
                    </div>
                </section>

                <!-- ACCOUNT VIEW -->
                <section class="sml-view" id="sml-view-account">
                    <div class="sml-view-pad">
                        <div class="sml-page-hdr-card">
                            <div class="sml-page-hdr-left">
                                <div class="sml-hdr-icon-box"><?php self::render_icon('account', 'sml-ico sml-ico-lg'); ?></div>
                                <div>
                                    <h2 data-i18n="acc_title"><?php echo esc_html($t('acc_title')); ?></h2>
                                    <p data-i18n="acc_desc"><?php echo esc_html($t('acc_desc')); ?></p>
                                </div>
                            </div>
                        </div>

                        <div class="sml-card" style="margin-bottom:16px;">
                            <div class="sml-acc-list-hdr">
                                <div>
                                    <h3 style="margin:0;font-size:15px;" data-i18n="connected_mailboxes"><?php echo esc_html($t('connected_mailboxes')); ?></h3>
                                    <small class="sml-muted" data-i18n="connected_mailboxes_desc"><?php echo esc_html($t('connected_mailboxes_desc')); ?></small>
                                </div>
                                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                                    <button type="button" class="sml-btn sml-btn-sm" id="sml-sync-all-acc-btn" data-i18n="sync_all_active"><?php echo esc_html($t('sync_all_active')); ?></button>
                                    <button type="button" class="sml-btn sml-btn-primary sml-btn-sm" id="sml-add-acc-btn" data-i18n="add_new_mailbox"><?php echo esc_html($t('add_new_mailbox')); ?></button>
                                </div>
                            </div>
                            <div id="sml-accounts-list" class="sml-list-stack" style="margin-top:12px;">
                                <div class="sml-empty">Loading mailboxes...</div>
                            </div>
                        </div>

                        <div class="sml-card" id="sml-acc-form-card">
                            <div class="sml-acc-list-hdr" style="margin-bottom:12px;">
                                <h3 id="sml-acc-form-title" style="margin:0;font-size:15px;" data-i18n="add_edit_mailbox"><?php echo esc_html($t('add_edit_mailbox')); ?></h3>
                                <label class="sml-inline-check" style="display:flex;align-items:center;gap:6px;font-size:13px;cursor:pointer;">
                                    <input type="checkbox" id="sml-acc-active" checked>
                                    <span data-i18n="acc_active_lbl"><?php echo esc_html($t('acc_active_lbl')); ?></span>
                                </label>
                            </div>
                            <div class="sml-preset-grid">
                                <?php foreach ($presets as $key => $p): ?>
                                    <button type="button" class="sml-preset-btn" data-preset="<?php echo esc_attr($key); ?>">
                                        <?php if (file_exists(SMP_LITE_DIR . 'assets/icons/providers/' . ($key === 'outlook' ? 'microsoft' : $key) . '.svg')): ?>
                                            <img src="<?php echo esc_url(SMP_LITE_URL . 'assets/icons/providers/' . ($key === 'outlook' ? 'microsoft' : $key) . '.svg'); ?>" alt="" width="20" height="20">
                                        <?php endif; ?>
                                        <span><?php echo esc_html($p['label']); ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                            <div id="sml-preset-hint" class="sml-hint" style="display:none;"></div>
                            <form id="sml-acc-form" class="sml-form">
                                <input type="hidden" id="sml-acc-id" value="0">
                                <input type="hidden" id="sml-acc-provider" value="custom">
                                <div class="sml-grid-2">
                                    <label><span data-i18n="lbl_display_name"><?php echo esc_html($t('lbl_display_name')); ?></span> <input type="text" id="sml-acc-name" placeholder="My Business Inbox"></label>
                                    <label><span data-i18n="lbl_email_addr"><?php echo esc_html($t('lbl_email_addr')); ?></span> <input type="email" id="sml-acc-email" required placeholder="you@domain.com"></label>
                                    <label><span data-i18n="lbl_username"><?php echo esc_html($t('lbl_username')); ?></span> <input type="text" id="sml-acc-user" placeholder="Usually same as email"></label>
                                    <label><span data-i18n="lbl_password"><?php echo esc_html($t('lbl_password')); ?></span> <input type="password" id="sml-acc-pass" placeholder="Leave blank to keep existing"></label>
                                </div>
                                <div class="sml-grid-3">
                                    <label><span data-i18n="lbl_imap_host"><?php echo esc_html($t('lbl_imap_host')); ?></span> <input type="text" id="sml-imap-host" required placeholder="imap.gmail.com"></label>
                                    <label><span data-i18n="lbl_imap_port"><?php echo esc_html($t('lbl_imap_port')); ?></span> <input type="number" id="sml-imap-port" value="993"></label>
                                    <label><span data-i18n="lbl_imap_sec"><?php echo esc_html($t('lbl_imap_sec')); ?></span> <select id="sml-imap-enc"><option value="ssl">SSL</option><option value="tls">TLS</option><option value="none">None</option></select></label>
                                    <label><span data-i18n="lbl_smtp_host"><?php echo esc_html($t('lbl_smtp_host')); ?></span> <input type="text" id="sml-smtp-host" required placeholder="smtp.gmail.com"></label>
                                    <label><span data-i18n="lbl_smtp_port"><?php echo esc_html($t('lbl_smtp_port')); ?></span> <input type="number" id="sml-smtp-port" value="587"></label>
                                    <label><span data-i18n="lbl_smtp_sec"><?php echo esc_html($t('lbl_smtp_sec')); ?></span> <select id="sml-smtp-enc"><option value="tls">TLS</option><option value="ssl">SSL</option><option value="none">None</option></select></label>
                                </div>
                                <label><span data-i18n="lbl_signature"><?php echo esc_html($t('lbl_signature')); ?></span> <textarea id="sml-acc-sig" rows="3" placeholder="Best regards, Your Name"></textarea></label>
                                <div class="sml-form-actions">
                                    <button type="button" class="sml-btn" id="sml-test-btn" data-i18n="test_conn"><?php echo esc_html($t('test_conn')); ?></button>
                                    <button type="submit" class="sml-btn sml-btn-primary" data-i18n="save_account"><?php echo esc_html($t('save_account')); ?></button>
                                    <button type="button" class="sml-btn sml-btn-danger-soft" id="sml-del-acc-btn" style="display:none;" data-i18n="disconnect"><?php echo esc_html($t('disconnect')); ?></button>
                                </div>
                                <div id="sml-test-result" class="sml-test-out" style="display:none;"></div>
                            </form>
                        </div>
                    </div>
                </section>

                <!-- CATEGORIES VIEW -->
                <section class="sml-view" id="sml-view-categories">
                    <div class="sml-view-pad">
                        <div class="sml-page-hdr-card">
                            <div class="sml-page-hdr-left">
                                <div class="sml-hdr-icon-box"><?php self::render_icon('tag', 'sml-ico sml-ico-lg'); ?></div>
                                <div>
                                    <h2 data-i18n="cat_title"><?php echo esc_html($t('cat_title')); ?></h2>
                                    <p>Organize incoming emails with color-coded labels.</p>
                                </div>
                            </div>
                            
                        </div>
                        <div class="sml-card">
                            <form id="sml-cat-form" class="sml-inline-form">
                                <input type="text" id="sml-cat-name" required placeholder="Category name (e.g. Clients)">
                                <input type="color" id="sml-cat-color" value="#3b82f6">
                                <button type="submit" class="sml-btn sml-btn-primary" data-i18n="add"><?php echo esc_html($t('add')); ?></button>
                            </form>
                            <div id="sml-cat-list" class="sml-list-stack"></div>
                        </div>
                    </div>
                </section>

                <!-- TEMPLATES VIEW -->
                <section class="sml-view" id="sml-view-templates">
                    <div class="sml-view-pad">
                        <div class="sml-page-hdr-card">
                            <div class="sml-page-hdr-left">
                                <div class="sml-hdr-icon-box"><?php self::render_icon('template', 'sml-ico sml-ico-lg'); ?></div>
                                <div>
                                    <h2 data-i18n="tpl_title"><?php echo esc_html($t('tpl_title')); ?></h2>
                                    <p>Save reusable replies and insert them in one click from Compose.</p>
                                </div>
                            </div>
                            
                        </div>
                        <div class="sml-card">
                            <form id="sml-tpl-form" class="sml-form">
                                <div class="sml-grid-2">
                                    <label><span data-i18n="lbl_tpl_name"><?php echo esc_html($t('lbl_tpl_name')); ?></span> <input type="text" id="sml-tpl-name" required placeholder="Welcome Reply"></label>
                                    <label><span data-i18n="lbl_subject"><?php echo esc_html($t('lbl_subject')); ?></span> <input type="text" id="sml-tpl-subject" placeholder="Optional subject"></label>
                                </div>
                                <label><span data-i18n="lbl_body"><?php echo esc_html($t('lbl_body')); ?></span> <textarea id="sml-tpl-body" rows="4" required placeholder="Write your reusable email text..."></textarea></label>
                                <div><button type="submit" class="sml-btn sml-btn-primary" data-i18n="save_template"><?php echo esc_html($t('save_template')); ?></button></div>
                            </form>
                            <div id="sml-tpl-list" class="sml-list-stack" style="margin-top:16px;"></div>
                        </div>
                    </div>
                </section>

                <!-- SYSTEM CHECK VIEW -->
                <section class="sml-view" id="sml-view-health">
                    <div class="sml-view-pad">
                        <div class="sml-page-hdr-card">
                            <div class="sml-page-hdr-left">
                                <div class="sml-hdr-icon-box"><?php self::render_icon('health', 'sml-ico sml-ico-lg'); ?></div>
                                <div>
                                    <h2 data-i18n="health_title"><?php echo esc_html($t('health_title')); ?></h2>
                                    <p data-i18n="health_desc"><?php echo esc_html($t('health_desc')); ?></p>
                                </div>
                            </div>
                            <button type="button" class="sml-btn sml-btn-primary" id="sml-run-health" data-i18n="run_check"><?php echo esc_html($t('run_check')); ?></button>
                        </div>
                        <div class="sml-card">
                            <div id="sml-health-out" class="sml-list-stack"></div>
                        </div>
                    </div>
                </section>

                <!-- SETTINGS VIEW -->
                <section class="sml-view" id="sml-view-settings">
                    <div class="sml-view-pad">
                        <div class="sml-page-hdr-card">
                            <div class="sml-page-hdr-left">
                                <div class="sml-hdr-icon-box"><?php self::render_icon('settings', 'sml-ico sml-ico-lg'); ?></div>
                                <div>
                                    <h2 data-i18n="settings_title"><?php echo esc_html($t('settings_title')); ?></h2>
                                    <p>Configure display preferences, pagination, language, and privacy controls.</p>
                                </div>
                            </div>
                        </div>
                        <div class="sml-card">
                            <form id="sml-settings-form" class="sml-form">
                                <div class="sml-grid-2">
                                    <label>
                                        <span data-i18n="lang_label"><?php echo esc_html($t('lang_label')); ?></span>
                                        <select id="sml-set-lang">
                                            <option value="auto" <?php selected($savedLang, 'auto'); ?> data-i18n="lang_auto"><?php echo esc_html($t('lang_auto')); ?></option>
                                            <?php foreach ($langs as $code => $meta): ?>
                                                <option value="<?php echo esc_attr($code); ?>" <?php selected($savedLang, $code); ?>><?php echo esc_html($meta['label']); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <label>
                                        <span>Default Emails Per Page (10–500)</span>
                                        <input type="number" id="sml-set-per-page" min="10" max="500" value="<?php echo esc_attr($perPage); ?>">
                                    </label>
                                </div>
                                <label class="sml-chk-card">
                                    <input type="checkbox" id="sml-set-shield" <?php checked($shieldOn); ?>>
                                    <div>
                                        <strong data-i18n="shield_title"><?php echo esc_html($t('shield_title')); ?></strong>
                                        <small data-i18n="shield_desc"><?php echo esc_html($t('shield_desc')); ?></small>
                                    </div>
                                </label>
                                <label class="sml-chk-card">
                                    <input type="checkbox" id="sml-set-delete-un" <?php checked($delOnUn); ?>>
                                    <div>
                                        <strong data-i18n="del_un_title"><?php echo esc_html($t('del_un_title')); ?></strong>
                                        <small data-i18n="del_un_desc"><?php echo esc_html($t('del_un_desc')); ?></small>
                                    </div>
                                </label>
                                <div><button type="submit" class="sml-btn sml-btn-primary" data-i18n="save_settings"><?php echo esc_html($t('save_settings')); ?></button></div>
                            </form>
                        </div>
                    </div>
                </section>

                <!-- PRO FEATURES OVERVIEW & COMPARISON -->
                <section class="sml-view" id="sml-view-pro">
                    <div class="sml-view-pad">
                        <div class="sml-page-hdr-card">
                            <div class="sml-page-hdr-left">
                                <div class="sml-hdr-icon-box sml-hdr-icon-purple"><?php self::render_icon('crown', 'sml-ico sml-ico-lg'); ?></div>
                                <div>
                                    <h2 data-i18n="pro_title"><?php echo esc_html($t('pro_title')); ?></h2>
                                    <p data-i18n="pro_desc"><?php echo esc_html($t('pro_desc')); ?></p>
                                </div>
                            </div>
                            <a href="<?php echo esc_url(SMP_LITE_BUY_URL); ?>" target="_blank" rel="noopener noreferrer" class="sml-btn sml-btn-purple" data-i18n="pro_btn_buy"><?php echo esc_html($t('pro_btn_buy')); ?></a>
                        </div>
                        <div class="sml-card sml-pro-card">
                            <div class="sml-table-wrap">
                                <table class="sml-cmp-table">
                                    <thead>
                                        <tr>
                                            <th data-i18n="tbl_feature"><?php echo esc_html($t('tbl_feature')); ?></th>
                                            <th data-i18n="tbl_lite"><?php echo esc_html($t('tbl_lite')); ?></th>
                                            <th data-i18n="tbl_pro"><?php echo esc_html($t('tbl_pro')); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr><td>IMAP / SMTP Mailboxes</td><td>Unlimited (IMAP/SMTP)</td><td>Unlimited + OAuth 2.0 (Gmail, M365, Zoho, Yahoo)</td></tr>
                                        <tr><td>Users &amp; Team Access</td><td>Administrator only</td><td>Multi-user + 19-branch RBAC</td></tr>
                                        <tr><td>Categories &amp; Templates</td><td>Unlimited</td><td>Unlimited + Team Shared Visibility</td></tr>
                                        <tr><td>Auto / Light / Dark Mode &amp; 13 Languages</td><td>Included</td><td>Included</td></tr>
                                        <tr><td>Privacy Shield &amp; SPF/DKIM/DMARC</td><td>Included</td><td>Included + AI Phishing Scan</td></tr>
                                        <tr><td>Progressive Lazy Loading &amp; Gmail Pagination</td><td>Included</td><td>Included</td></tr>
                                        <tr><td>Standalone Webmail Portal &amp; 2FA</td><td>&mdash;</td><td>Included</td></tr>
                                        <tr><td>Cold Storage (Drive/S3) &amp; Backups</td><td>&mdash;</td><td>Included</td></tr>
                                        <tr><td>Snooze, Reminders &amp; WooCommerce CRM</td><td>&mdash;</td><td>Included</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <div class="sml-form-actions" style="margin-top:16px;">
                                <a href="<?php echo esc_url(SMP_LITE_BUY_URL); ?>" target="_blank" rel="noopener noreferrer" class="sml-btn sml-btn-purple" data-i18n="pro_btn_buy"><?php echo esc_html($t('pro_btn_buy')); ?></a>
                                <a href="<?php echo esc_url(SMP_LITE_PRO_URL); ?>" target="_blank" rel="noopener noreferrer" class="sml-btn" data-i18n="pro_btn_learn"><?php echo esc_html($t('pro_btn_learn')); ?></a>
                            </div>
                        </div>
                    </div>
                </section>
            </main>

            <!-- MOBILE FLOATING COMPOSE FAB (Matches Veltn Mail Enterprise Mobile UX) -->
            <button type="button" class="sml-mobile-fab" id="sml-mobile-fab" aria-label="Compose">
                <?php self::render_icon('compose'); ?>
                <span data-i18n="compose"><?php echo esc_html($t('compose')); ?></span>
            </button>

            <!-- DETAIL MODAL -->
            <div class="sml-modal-bg" id="sml-detail-modal">
                <div class="sml-modal sml-modal-lg">
                    <div class="sml-modal-hdr">
                        <strong id="sml-det-subject">Email</strong>
                        <button type="button" class="sml-btn sml-btn-icon" data-close="sml-detail-modal" aria-label="Close"><?php self::render_icon('close'); ?></button>
                    </div>
                    <div class="sml-modal-body" id="sml-det-body"></div>
                </div>
            </div>

            <!-- COMPOSE MODAL (Gmail-style with collapsible Cc/Bcc) -->
            <div class="sml-modal-bg" id="sml-compose-modal">
                <div class="sml-modal">
                    <div class="sml-modal-hdr">
                        <strong id="sml-cmp-title" data-i18n="new_email"><?php echo esc_html($t('new_email')); ?></strong>
                        <button type="button" class="sml-btn sml-btn-icon" data-close="sml-compose-modal" aria-label="Close"><?php self::render_icon('close'); ?></button>
                    </div>
                    <form id="sml-compose-form" class="sml-modal-body sml-form">
                        <label id="sml-cmp-from-wrap">
                            <span data-i18n="from_mailbox"><?php echo esc_html($t('from_mailbox')); ?></span>
                            <select id="sml-cmp-from"></select>
                        </label>
                        <div class="sml-cmp-row">
                            <label class="sml-cmp-to-wrap">
                                <span data-i18n="lbl_to_req"><?php echo esc_html($t('lbl_to_req')); ?></span>
                                <input type="text" id="sml-cmp-to" required placeholder="recipient@example.com (comma-separated for multiple)">
                            </label>
                            <div class="sml-cmp-cc-toggles">
                                <button type="button" class="sml-link-btn" id="sml-toggle-cc">Cc</button>
                                <button type="button" class="sml-link-btn" id="sml-toggle-bcc">Bcc</button>
                            </div>
                        </div>
                        <label id="sml-cmp-cc-wrap" style="display:none;"><span data-i18n="lbl_cc"><?php echo esc_html($t('lbl_cc')); ?></span> <input type="text" id="sml-cmp-cc" placeholder="cc@example.com"></label>
                        <label id="sml-cmp-bcc-wrap" style="display:none;"><span>Bcc</span> <input type="text" id="sml-cmp-bcc" placeholder="bcc@example.com"></label>
                        <label><span data-i18n="lbl_subject_req"><?php echo esc_html($t('lbl_subject_req')); ?></span> <input type="text" id="sml-cmp-subject" required placeholder="Subject"></label>
                        <label id="sml-cmp-tpl-wrap" style="display:none;"><span data-i18n="lbl_insert_tpl"><?php echo esc_html($t('lbl_insert_tpl')); ?></span> <select id="sml-cmp-tpl"><option value="">-- Choose template --</option></select></label>
                        <label><span data-i18n="lbl_message"><?php echo esc_html($t('lbl_message')); ?></span> <textarea id="sml-cmp-body" rows="9" required placeholder="Write your message..."></textarea></label>
                        <div class="sml-form-actions">
                            <button type="button" class="sml-btn" data-close="sml-compose-modal" data-i18n="cancel"><?php echo esc_html($t('cancel')); ?></button>
                            <button type="submit" class="sml-btn sml-btn-primary" data-i18n="send_email"><?php echo esc_html($t('send_email')); ?></button>
                        </div>
                    </form>
                </div>
            </div>

            <div id="sml-toast" class="sml-toast"></div>
        </div>
        <?php
    }
}
