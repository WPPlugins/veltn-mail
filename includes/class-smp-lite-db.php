<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Veltn Mail — Database Schema, Legacy Table Migration, Encryption & System Health Layer
 */
class SMP_Lite_DB
{
    /**
     * Logical table suffixes managed by Veltn Mail Lite.
     */
    const TABLE_SUFFIXES = ['accounts', 'messages', 'attachments', 'categories', 'templates'];

    /**
     * Legacy prefixes used by earlier releases prior to the veltn_mail_ rename.
     */
    const LEGACY_PREFIXES = ['smp_', 'smartmailpro_'];

    public static function table($name)
    {
        global $wpdb;
        $safe = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$name));
        return $wpdb->prefix . 'veltn_mail_' . $safe;
    }

    /**
     * Check whether a table exists in the current database.
     *
     * @param string $tableName Full table name including $wpdb->prefix.
     * @return bool
     */
    private static function table_exists($tableName)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $tableName));
        return ($found === $tableName);
    }

    /**
     * Fetch column names for a given table.
     *
     * @param string $tableName Full table name.
     * @return string[]
     */
    private static function get_table_columns($tableName)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $cols = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $tableName));
        if (!is_array($cols)) {
            return [];
        }
        return array_values(array_filter(array_map(function ($c) {
            return preg_replace('/[^a-zA-Z0-9_]/', '', (string)$c);
        }, $cols)));
    }

    /**
     * Count rows in a table.
     *
     * @param string $tableName Full table name.
     * @return int
     */
    private static function count_rows($tableName)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $val = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $tableName));
        return is_numeric($val) ? (int)$val : 0;
    }

    /**
     * Get current migration state: pending | running | completed | failed.
     *
     * @return string
     */
    public static function get_migration_status()
    {
        $status = (string)get_option('smp_lite_migration_status', '');
        if ($status === '' && get_option('smp_lite_veltn_migrated_v1', '') === '1') {
            return 'completed';
        }
        return in_array($status, ['pending', 'running', 'completed', 'failed'], true) ? $status : 'pending';
    }

    /**
     * Safely migrate legacy tables (smp_* or smartmailpro_*) to veltn_mail_*
     * BEFORE dbDelta() creates any new tables.
     *
     * State machine: pending -> running -> completed | failed.
     * - Prevents concurrent migration runs using a running lock with 120s stale-lock recovery.
     * - Clean upgrade (legacy exists, new does not): atomic RENAME TABLE + existence & row-count validation.
     * - Partial/interrupted migration (both exist): idempotent 200-row batch copy using $wpdb->prepare() + $wpdb->insert()
     *   skipping existing IDs; legacy tables are preserved untouched.
     * - Fresh install (no legacy tables exist): transitions directly to completed.
     * - On ANY failure: sets status = 'failed', preserves legacy tables, halts install_tables(), and allows safe retry.
     *
     * @return array{ok:bool, status:string, migrated:string[], merged:string[], errors:string[]}
     */
    public static function migrate_legacy_tables()
    {
        $report = [
            'ok'       => true,
            'status'   => self::get_migration_status(),
            'migrated' => [],
            'merged'   => [],
            'errors'   => [],
        ];

        if ($report['status'] === 'completed') {
            return $report;
        }

        // Prevent concurrent migration execution (recover automatically if a previous run stalled > 120s).
        if ($report['status'] === 'running') {
            $startedAt = (int)get_option('smp_lite_migration_started_at', 0);
            if ($startedAt > 0 && (time() - $startedAt) < 120) {
                $report['ok']       = false;
                $report['errors'][] = 'Database migration is currently running in another request.';
                return $report;
            }
        }

        update_option('smp_lite_migration_status', 'running', false);
        update_option('smp_lite_migration_started_at', time(), false);
        $report['status'] = 'running';

        global $wpdb;
        $foundAnyLegacy = false;

        foreach (self::TABLE_SUFFIXES as $suffix) {
            $newTable = $wpdb->prefix . 'veltn_mail_' . $suffix;

            foreach (self::LEGACY_PREFIXES as $legacyPrefix) {
                $oldTable = $wpdb->prefix . $legacyPrefix . $suffix;
                if (!self::table_exists($oldTable)) {
                    continue;
                }

                $foundAnyLegacy = true;
                $newExists      = self::table_exists($newTable);

                if (!$newExists) {
                    // Scenario 1: Clean upgrade — rename legacy table before dbDelta() creates a new one.
                    $oldRows = self::count_rows($oldTable);
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
                    $res = $wpdb->query($wpdb->prepare('RENAME TABLE %i TO %i', $oldTable, $newTable));

                    if ($res === false || !self::table_exists($newTable) || self::table_exists($oldTable)) {
                        $report['ok']       = false;
                        $report['errors'][] = sprintf('Failed to rename legacy table %s to %s.', $oldTable, $newTable);
                        continue;
                    }

                    $newRows = self::count_rows($newTable);
                    if ($newRows < $oldRows) {
                        $report['ok']       = false;
                        $report['errors'][] = sprintf('Row count validation failed after renaming %s to %s.', $oldTable, $newTable);
                        continue;
                    }

                    $report['migrated'][] = $oldTable . ' -> ' . $newTable;
                } else {
                    // Scenario 2: Partial/interrupted migration — both old and new tables exist.
                    // Merge missing rows in memory-safe batches using standard $wpdb->prepare() and $wpdb->insert().
                    $oldRows = self::count_rows($oldTable);
                    if ($oldRows > 0) {
                        $oldCols    = self::get_table_columns($oldTable);
                        $newCols    = self::get_table_columns($newTable);
                        $commonCols = array_values(array_intersect($oldCols, $newCols));

                        if (empty($commonCols)) {
                            $report['ok']       = false;
                            $report['errors'][] = sprintf('No matching columns to merge %s into %s.', $oldTable, $newTable);
                            continue;
                        }

                        $commonFlip = array_flip($commonCols);
                        $batchSize  = 200;
                        $offset     = 0;
                        $mergeOk    = true;

                        while ($offset < $oldRows) {
                            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                            $rows = $wpdb->get_results(
                                $wpdb->prepare('SELECT * FROM %i ORDER BY id ASC LIMIT %d OFFSET %d', $oldTable, $batchSize, $offset),
                                ARRAY_A
                            );
                            if ($rows === null) {
                                $mergeOk = false;
                                break;
                            }
                            if (empty($rows)) {
                                break;
                            }

                            foreach ($rows as $row) {
                                $rowId = isset($row['id']) ? absint($row['id']) : 0;
                                if ($rowId > 0) {
                                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                                    $already = $wpdb->get_var(
                                        $wpdb->prepare('SELECT id FROM %i WHERE id = %d', $newTable, $rowId)
                                    );
                                    if ($already) {
                                        continue;
                                    }
                                }
                                $filteredRow = array_intersect_key($row, $commonFlip);
                                if (empty($filteredRow)) {
                                    continue;
                                }
                                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
                                $inserted = $wpdb->insert($newTable, $filteredRow);
                                if ($inserted === false) {
                                    $mergeOk = false;
                                    break 2;
                                }
                            }
                            $offset += $batchSize;
                        }

                        if (!$mergeOk) {
                            $report['ok']       = false;
                            $report['errors'][] = sprintf('Failed to merge rows from %s into %s.', $oldTable, $newTable);
                            continue;
                        }

                        $report['merged'][] = $oldTable . ' -> ' . $newTable;
                    }
                }
            }
        }

        if ($report['ok']) {
            // Mark migration completed ONLY after every table passed verification.
            $report['status'] = 'completed';
            update_option('smp_lite_migration_status', 'completed', false);
            update_option('smp_lite_veltn_migrated_v1', '1', false);
            delete_option('smp_lite_migration_started_at');
            delete_option('smp_lite_veltn_migration_last_error');
            if ($foundAnyLegacy) {
                update_option('smp_lite_veltn_migration_summary', [
                    'migrated' => $report['migrated'],
                    'merged'   => $report['merged'],
                    'at'       => current_time('mysql'),
                ], false);
            }
        } else {
            // Record explicit failed state; leave legacy data intact and allow safe retry.
            $report['status'] = 'failed';
            update_option('smp_lite_migration_status', 'failed', false);
            delete_option('smp_lite_migration_started_at');
            update_option('smp_lite_veltn_migration_last_error', implode(' | ', $report['errors']), false);
        }

        return $report;
    }

    public static function maybe_install()
    {
        // Always run legacy migration BEFORE any dbDelta() table creation.
        if (self::get_migration_status() !== 'completed') {
            $mig = self::migrate_legacy_tables();
            if (empty($mig['ok'])) {
                // Halt schema creation until legacy migration succeeds so legacy data is never stranded.
                return false;
            }
        }
        if (get_option('smp_lite_db_version') !== SMP_LITE_DB_VERSION) {
            return self::install_tables();
        }
        return true;
    }

    /**
     * Uses the same table names and core column layout as Veltn Mail Pro & Enterprise
     * so upgrading between editions requires zero manual export/import.
     *
     * @return bool True when all 5 tables are verified ready, false if halted by migration failure.
     */
    public static function install_tables()
    {
        global $wpdb;

        // Safety gate: never create new tables if legacy migration has not completed cleanly.
        if (self::get_migration_status() !== 'completed') {
            $mig = self::migrate_legacy_tables();
            if (empty($mig['ok'])) {
                return false;
            }
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        $t_accounts    = self::table('accounts');
        $t_messages    = self::table('messages');
        $t_attachments = self::table('attachments');
        $t_categories  = self::table('categories');
        $t_templates   = self::table('templates');

        dbDelta("CREATE TABLE {$t_accounts} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            name VARCHAR(190) NOT NULL DEFAULT '',
            email_address VARCHAR(190) NOT NULL,
            provider VARCHAR(60) NOT NULL DEFAULT 'custom',
            imap_host VARCHAR(190) NOT NULL DEFAULT '',
            imap_port INT NOT NULL DEFAULT 993,
            imap_encryption VARCHAR(20) NOT NULL DEFAULT 'ssl',
            smtp_host VARCHAR(190) NOT NULL DEFAULT '',
            smtp_port INT NOT NULL DEFAULT 587,
            smtp_encryption VARCHAR(20) NOT NULL DEFAULT 'tls',
            username VARCHAR(190) NOT NULL DEFAULT '',
            password_enc LONGTEXT NULL,
            signature_html LONGTEXT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            last_sync_at DATETIME NULL,
            last_error TEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY email_idx (email_address),
            KEY active_idx (is_active)
        ) {$charset};");

        dbDelta("CREATE TABLE {$t_messages} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            account_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            uid_imap VARCHAR(120) NOT NULL DEFAULT '',
            message_id VARCHAR(255) NOT NULL DEFAULT '',
            folder VARCHAR(60) NOT NULL DEFAULT 'inbox',
            from_name VARCHAR(190) NOT NULL DEFAULT '',
            from_email VARCHAR(190) NOT NULL DEFAULT '',
            to_email TEXT NULL,
            cc_email TEXT NULL,
            subject TEXT NULL,
            snippet VARCHAR(300) NOT NULL DEFAULT '',
            body_plain LONGTEXT NULL,
            body_html LONGTEXT NULL,
            headers_raw LONGTEXT NULL,
            spf_status VARCHAR(20) NOT NULL DEFAULT 'none',
            dkim_status VARCHAR(20) NOT NULL DEFAULT 'none',
            dmarc_status VARCHAR(20) NOT NULL DEFAULT 'none',
            has_tracker TINYINT(1) NOT NULL DEFAULT 0,
            is_seen TINYINT(1) NOT NULL DEFAULT 0,
            is_starred TINYINT(1) NOT NULL DEFAULT 0,
            is_important TINYINT(1) NOT NULL DEFAULT 0,
            is_archived TINYINT(1) NOT NULL DEFAULT 0,
            is_trash TINYINT(1) NOT NULL DEFAULT 0,
            is_outgoing TINYINT(1) NOT NULL DEFAULT 0,
            has_attachments TINYINT(1) NOT NULL DEFAULT 0,
            category_ids VARCHAR(255) NOT NULL DEFAULT '',
            received_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY acc_folder_idx (account_id, folder),
            KEY msg_id_idx (message_id(120)),
            KEY rec_idx (received_at)
        ) {$charset};");

        dbDelta("CREATE TABLE {$t_attachments} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            message_id BIGINT UNSIGNED NOT NULL,
            filename VARCHAR(255) NOT NULL DEFAULT '',
            mime_type VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
            file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
            storage_path TEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY msg_idx (message_id)
        ) {$charset};");

        dbDelta("CREATE TABLE {$t_categories} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(120) NOT NULL,
            color VARCHAR(20) NOT NULL DEFAULT '#3b82f6',
            description VARCHAR(255) NOT NULL DEFAULT '',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id)
        ) {$charset};");

        dbDelta("CREATE TABLE {$t_templates} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(120) NOT NULL,
            subject VARCHAR(255) NOT NULL DEFAULT '',
            body_html LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id)
        ) {$charset};");

        // Verify all 5 tables exist before recording DB version.
        $allCreated = true;
        foreach (self::TABLE_SUFFIXES as $suffix) {
            if (!self::table_exists(self::table($suffix))) {
                $allCreated = false;
                break;
            }
        }
        if ($allCreated) {
            update_option('smp_lite_db_version', SMP_LITE_DB_VERSION, false);
        }
        return $allCreated;
    }

    private static function crypto_key()
    {
        $material = (defined('AUTH_KEY') ? AUTH_KEY : '') . '|' . (defined('SECURE_AUTH_KEY') ? SECURE_AUTH_KEY : '') . '|' . site_url();
        return hash('sha256', $material, true);
    }

    public static function encrypt_secret($plain)
    {
        $plain = (string)$plain;
        if ($plain === '') {
            return '';
        }
        $key = self::crypto_key();
        if (function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            $iv  = random_bytes(12);
            $tag = '';
            $ct  = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($ct !== false) {
                return 'v2gcm:' . base64_encode($iv . $tag . $ct);
            }
        }
        if (function_exists('openssl_encrypt')) {
            $iv  = random_bytes(16);
            $ct  = openssl_encrypt($plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
            if ($ct !== false) {
                $macKey = hash('sha256', 'mac|' . $key, true);
                $mac    = hash_hmac('sha256', $iv . $ct, $macKey, true);
                return 'v2cbc:' . base64_encode($iv . $mac . $ct);
            }
        }
        return '';
    }

    public static function decrypt_secret($stored)
    {
        $stored = (string)$stored;
        if ($stored === '') {
            return '';
        }
        $key = self::crypto_key();
        if (strpos($stored, 'v2gcm:') === 0 && function_exists('openssl_decrypt')) {
            $raw = base64_decode(substr($stored, 6), true);
            if ($raw !== false && strlen($raw) > 28) {
                $iv  = substr($raw, 0, 12);
                $tag = substr($raw, 12, 16);
                $ct  = substr($raw, 28);
                $pt  = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
                return $pt !== false ? $pt : '';
            }
            return '';
        }
        if (strpos($stored, 'v2cbc:') === 0 && function_exists('openssl_decrypt')) {
            $raw = base64_decode(substr($stored, 6), true);
            if ($raw !== false && strlen($raw) > 48) {
                $iv     = substr($raw, 0, 16);
                $mac    = substr($raw, 16, 32);
                $ct     = substr($raw, 48);
                $macKey = hash('sha256', 'mac|' . $key, true);
                $calc   = hash_hmac('sha256', $iv . $ct, $macKey, true);
                if (!hash_equals($mac, $calc)) {
                    return '';
                }
                $pt = openssl_decrypt($ct, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
                return $pt !== false ? $pt : '';
            }
            return '';
        }
        if (strpos($stored, 'v1cbc:') === 0 && function_exists('openssl_decrypt')) {
            $raw = base64_decode(substr($stored, 6), true);
            if ($raw !== false && strlen($raw) > 16) {
                $iv = substr($raw, 0, 16);
                $ct = substr($raw, 16);
                $pt = openssl_decrypt($ct, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
                return $pt !== false ? $pt : '';
            }
            return '';
        }
        return $stored;
    }

    public static function get_upload_dir()
    {
        $up  = wp_upload_dir();
        $dir = trailingslashit($up['basedir']) . 'veltn-mail/attachments';
        if (!file_exists($dir)) {
            wp_mkdir_p($dir);
        }
        $htaccess = $dir . '/.htaccess';
        if (!file_exists($htaccess)) {
            $rules = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n<IfModule mod_php.c>\n    php_flag engine off\n</IfModule>\nOptions -ExecCGI -Indexes\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar .cgi .pl .py .sh\n";
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @file_put_contents($htaccess, $rules);
        }
        $webConfig = $dir . '/web.config';
        if (!file_exists($webConfig)) {
            $wc = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n";
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @file_put_contents($webConfig, $wc);
        }
        $idx = $dir . '/index.php';
        if (!file_exists($idx)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @file_put_contents($idx, "<?php // Silence is golden.\n");
        }
        return $dir;
    }

    public static function delete_attachment_files_for_messages(array $msgIds)
    {
        $ids = array_values(array_unique(array_filter(array_map('absint', $msgIds))));
        if (empty($ids)) {
            return;
        }
        global $wpdb;
        $tAtt = self::table('attachments');
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $args = array_merge([$tAtt], $ids);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $paths = $wpdb->get_col($wpdb->prepare("SELECT storage_path FROM %i WHERE message_id IN ({$placeholders})", $args));
        $base = realpath(self::get_upload_dir());
        if (!$base) {
            return;
        }
        $basePrefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        foreach ((array)$paths as $p) {
            if (!is_string($p) || $p === '') {
                continue;
            }
            $real = realpath($p);
            if ($real && strpos($real, $basePrefix) === 0 && is_file($real)) {
                wp_delete_file($real);
            }
        }
    }

    public static function system_health()
    {
        global $wpdb;
        $checks = [];
        $checks[] = [
            'category' => 'Runtime',
            'label'    => 'PHP Version',
            'ok'       => version_compare(PHP_VERSION, '7.4', '>='),
            'value'    => PHP_VERSION,
            'action'   => 'Upgrade PHP to 7.4 or newer (8.1+ recommended).',
        ];
        $checks[] = [
            'category' => 'PHP Extensions',
            'label'    => 'IMAP Extension',
            'ok'       => function_exists('imap_open'),
            'value'    => function_exists('imap_open') ? 'Installed' : 'Missing',
            'action'   => 'Enable php-imap in your hosting control panel (cPanel / Plesk) to sync inbox.',
        ];
        $checks[] = [
            'category' => 'PHP Extensions',
            'label'    => 'OpenSSL (TLS/Encryption)',
            'ok'       => extension_loaded('openssl'),
            'value'    => extension_loaded('openssl') ? 'Installed' : 'Missing',
            'action'   => 'Enable php-openssl for encrypted IMAP/SMTP and credential storage.',
        ];
        $checks[] = [
            'category' => 'PHP Extensions',
            'label'    => 'mbstring (UTF-8 & International Mail)',
            'ok'       => extension_loaded('mbstring'),
            'value'    => extension_loaded('mbstring') ? 'Installed' : 'Missing',
            'action'   => 'Enable php-mbstring for proper decoding of international subjects and bodies.',
        ];
        $checks[] = [
            'category' => 'PHP Extensions',
            'label'    => 'cURL Extension',
            'ok'       => extension_loaded('curl'),
            'value'    => extension_loaded('curl') ? 'Installed' : 'Missing',
            'action'   => 'Enable php-curl for diagnostics and secure connections.',
        ];
        $allOk = true;
        foreach (self::TABLE_SUFFIXES as $t) {
            if (!self::table_exists(self::table($t))) {
                $allOk = false;
            }
        }
        $checks[] = [
            'category' => 'Database',
            'label'    => 'Veltn Mail Tables',
            'ok'       => $allOk,
            'value'    => $allOk ? '5 / 5 Ready' : 'Missing Table(s)',
            'action'   => 'Deactivate and reactivate Veltn Mail to create missing database tables.',
        ];
        return $checks;
    }
}
