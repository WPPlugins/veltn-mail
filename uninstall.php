<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * By default, Veltn Mail preserves emails, folders, categories, templates,
 * and mailbox credentials so users upgrading to Veltn Mail Enterprise keep 100% of their data.
 * Data is only removed when the administrator explicitly enables the cleanup option.
 */
if (get_option('smp_lite_delete_data_on_uninstall', '0') === '1') {
    global $wpdb;
    $smp_lite_tables = [
        $wpdb->prefix . 'veltn_mail_attachments',
        $wpdb->prefix . 'veltn_mail_messages',
        $wpdb->prefix . 'veltn_mail_categories',
        $wpdb->prefix . 'veltn_mail_templates',
        $wpdb->prefix . 'veltn_mail_accounts',
    ];
    foreach ($smp_lite_tables as $smp_lite_table) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $smp_lite_table));
    }
    delete_option('smp_lite_delete_data_on_uninstall');
    delete_option('smp_lite_db_version');
    delete_option('smp_lite_privacy_shield');
    delete_option('smp_lite_language');
    delete_option('smp_lite_inbox_per_page');
    delete_option('smp_lite_veltn_migrated_v1');

    $smp_lite_up = wp_upload_dir();
    $smp_lite_vault = trailingslashit($smp_lite_up['basedir']) . 'veltn-mail';
    if (is_dir($smp_lite_vault)) {
        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if (WP_Filesystem()) {
            global $wp_filesystem;
            if ($wp_filesystem instanceof WP_Filesystem_Base) {
                $wp_filesystem->delete($smp_lite_vault, true);
            }
        }
    }
}
