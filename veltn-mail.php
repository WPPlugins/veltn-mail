<?php
/**
 * Plugin Name:       Veltn Mail
 * Plugin URI:        https://veltn.com/veltn-products/wordpress/veltn-mail/
 * Description:       A fast, modern, dark-mode-ready multi-account IMAP/SMTP email client inside WordPress with 13 languages, RTL support, Privacy Shield, SPF/DKIM/DMARC badges, and a smart connection wizard.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Veltn
 * Author URI:        https://veltn.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       veltn-mail
 * Domain Path:       /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SMP_LITE_VERSION', '1.0.0');
define('SMP_LITE_DB_VERSION', '1.0.0');
define('SMP_LITE_DIR', plugin_dir_path(__FILE__));
define('SMP_LITE_URL', plugin_dir_url(__FILE__));
define('SMP_LITE_PRO_URL', 'https://veltn.com/veltn-products/wordpress/veltn-mail/');
define('SMP_LITE_BUY_URL', 'https://veltn.com/veltn-products/wordpress/veltn-mail/');

/**
 * Zero-Downtime Safe Mode Loader:
 * Never allow a runtime issue in this plugin to bring down WordPress.
 */
try {
    require_once SMP_LITE_DIR . 'includes/class-smp-lite-i18n.php';
    require_once SMP_LITE_DIR . 'includes/class-smp-lite-db.php';
    require_once SMP_LITE_DIR . 'includes/class-smp-lite-mail.php';
    require_once SMP_LITE_DIR . 'includes/class-smp-lite-ajax.php';
    require_once SMP_LITE_DIR . 'includes/class-smp-lite-admin.php';

    register_activation_hook(__FILE__, function () {
        // Strictly migrate legacy tables (smp_* / smartmailpro_*) BEFORE dbDelta() creates new tables.
        // If migration fails, halt table creation so legacy user data remains untouched for safe retry.
        $mig = SMP_Lite_DB::migrate_legacy_tables();
        if (!empty($mig['ok'])) {
            SMP_Lite_DB::install_tables();
        }
        if (!wp_next_scheduled('smp_lite_cron_sync')) {
            wp_schedule_event(time() + 180, 'hourly', 'smp_lite_cron_sync');
        }
    });

    register_deactivation_hook(__FILE__, function () {
        wp_clear_scheduled_hook('smp_lite_cron_sync');
    });

    add_action('smp_lite_cron_sync', function () {
        if (class_exists('SmartMailPro_WP_Plugin') || defined('SMP_WP_VERSION')) {
            return;
        }
        if (class_exists('SMP_Lite_Mail')) {
            SMP_Lite_Mail::sync_all_active(25);
        }
    });

    add_action('plugins_loaded', function () {
        // Coexistence guard: if Veltn Mail Pro or Veltn Mail Enterprise is active,
        // stay idle so there is zero conflict during upgrade or side-by-side installation.
        if (class_exists('SmartMailPro_WP_Plugin') || defined('SMP_WP_VERSION')) {
            add_action('admin_notices', function () {
                if (!current_user_can('manage_options')) {
                    return;
                }
                echo '<div class="notice notice-info is-dismissible"><p>';
                echo esc_html__('Veltn Mail Pro or Enterprise is active. Veltn Mail Lite is paused automatically — all your emails and mailbox settings are preserved.', 'veltn-mail');
                echo '</p></div>';
            });
            return;
        }

        SMP_Lite_DB::maybe_install();
        SMP_Lite_Ajax::init();
        SMP_Lite_Admin::init();

        add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
            $open = '<a href="' . esc_url(admin_url('admin.php?page=veltn-mail')) . '">' . esc_html__('Open Inbox', 'veltn-mail') . '</a>';
            array_unshift($links, $open);
            return $links;
        });

        add_action('admin_init', function () {
            if (function_exists('wp_add_privacy_policy_content')) {
                $content = '<p>' . esc_html__('Veltn Mail connects directly from your WordPress server to the IMAP and SMTP servers configured by your site administrator. Mail credentials are encrypted locally in the WordPress database using AES-256-GCM (or AES-256-CBC fallback). No email contents, telemetry, or personal data are sent to Veltn servers.', 'veltn-mail') . '</p>';
                wp_add_privacy_policy_content('Veltn Mail', $content);
            }
        });
    });
} catch (\Throwable $e) {
    add_action('admin_notices', function () use ($e) {
        if (!current_user_can('manage_options')) {
            return;
        }
        echo '<div class="notice notice-error"><p><strong>Veltn Mail Safe Mode:</strong> ';
        echo esc_html((defined('WP_DEBUG') && WP_DEBUG) ? $e->getMessage() : __('The plugin encountered a startup error and paused safely.', 'veltn-mail'));
        echo '</p></div>';
    });
}
