<?php
if (!defined('ABSPATH')) {
    exit;
}

class SMP_Lite_Ajax
{
    public static function init()
    {
        $actions = [
            'smp_lite_list_messages',
            'smp_lite_get_message',
            'smp_lite_message_action',
            'smp_lite_bulk_action',
            'smp_lite_sync',
            'smp_lite_backfill',
            'smp_lite_send_email',
            'smp_lite_list_accounts',
            'smp_lite_save_account',
            'smp_lite_toggle_account',
            'smp_lite_delete_account',
            'smp_lite_test_account',
            'smp_lite_list_categories',
            'smp_lite_save_category',
            'smp_lite_delete_category',
            'smp_lite_list_templates',
            'smp_lite_save_template',
            'smp_lite_delete_template',
            'smp_lite_system_health',
            'smp_lite_save_settings',
            'smp_lite_download_attachment',
        ];
        foreach ($actions as $act) {
            add_action('wp_ajax_' . $act, [__CLASS__, $act]);
        }
    }

    /**
     * Strict single-admin guard: WordPress Administrator (manage_options) only.
     * No multi-user code exists in Veltn Mail.
     */
    private static function guard($requirePost = true)
    {
        if ($requirePost && strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))) !== 'POST') {
            wp_send_json_error(['message' => __('Invalid request method.', 'veltn-mail')], 405);
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Administrator privileges required.', 'veltn-mail')], 403);
        }
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
    }

    private static function safe_exception_error(\Throwable $e, $fallback, $status = 500)
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('[Veltn Mail Lite] ' . $e->getMessage());
        }
        wp_send_json_error(['message' => $fallback], $status);
    }

    private static function is_masked_secret($val)
    {
        $s = trim((string)$val);
        return $s === '' || (bool)preg_match('/^[•*\x{2022}]+$/u', $s);
    }

    public static function smp_lite_list_messages()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        try {
        global $wpdb;
        $t    = SMP_Lite_DB::table('messages');
        $tAtt = SMP_Lite_DB::table('attachments');
        $tAcc = SMP_Lite_DB::table('accounts');

        $folder        = isset($_POST['folder']) ? sanitize_key(wp_unslash($_POST['folder'])) : 'inbox';
        $accountId     = isset($_POST['account_id']) ? absint(wp_unslash($_POST['account_id'])) : 0;
        $search        = isset($_POST['search']) ? trim(sanitize_text_field(wp_unslash($_POST['search']))) : '';
        $catId         = isset($_POST['category_id']) ? absint(wp_unslash($_POST['category_id'])) : 0;
        $readFilter    = isset($_POST['read_filter']) ? sanitize_key(wp_unslash($_POST['read_filter'])) : 'all';
        $hasAttachment = !empty($_POST['has_attachment']);
        $dateRange     = isset($_POST['date_range']) ? sanitize_key(wp_unslash($_POST['date_range'])) : '';
        $filterFrom    = isset($_POST['filter_from']) ? trim(sanitize_text_field(wp_unslash($_POST['filter_from']))) : '';
        $filterTo      = isset($_POST['filter_to']) ? trim(sanitize_text_field(wp_unslash($_POST['filter_to']))) : '';
        $filterExclude = isset($_POST['filter_exclude']) ? trim(sanitize_text_field(wp_unslash($_POST['filter_exclude']))) : '';
        $sortOrder     = (isset($_POST['sort_order']) && strtolower(sanitize_key(wp_unslash($_POST['sort_order']))) === 'asc') ? 'ASC' : 'DESC';

        $defaultPerPage = (int)get_option('smp_lite_inbox_per_page', 50);
        if ($defaultPerPage < 10 || $defaultPerPage > 500) {
            $defaultPerPage = 50;
        }
        $perPage     = isset($_POST['per_page']) ? absint(wp_unslash($_POST['per_page'])) : $defaultPerPage;
        $perPage     = max(10, min(500, $perPage));
        $page        = isset($_POST['page']) ? max(1, absint(wp_unslash($_POST['page']))) : 1;
        $chunkOffset = isset($_POST['chunk_offset']) ? max(0, absint(wp_unslash($_POST['chunk_offset']))) : 0;
        $chunkSize   = isset($_POST['chunk_size']) ? max(10, min(100, absint(wp_unslash($_POST['chunk_size'])))) : 25;

        $where = ['1=1'];
        $args  = [];
        if ($accountId > 0) {
            $where[] = 'account_id = %d';
            $args[]  = $accountId;
        }
        switch ($folder) {
            case 'sent':
                $where[] = 'is_outgoing = 1 AND is_trash = 0';
                break;
            case 'starred':
                $where[] = 'is_starred = 1 AND is_trash = 0';
                break;
            case 'important':
                $where[] = 'is_important = 1 AND is_trash = 0';
                break;
            case 'archive':
                $where[] = 'is_archived = 1 AND is_trash = 0';
                break;
            case 'trash':
                $where[] = 'is_trash = 1';
                break;
            default:
                $where[] = 'is_outgoing = 0 AND is_archived = 0 AND is_trash = 0';
                break;
        }
        if ($readFilter === 'unread') {
            $where[] = 'is_seen = 0';
        } elseif ($readFilter === 'starred') {
            $where[] = 'is_starred = 1';
        }
        if ($hasAttachment) {
            $where[] = '(has_attachments = 1 OR EXISTS (SELECT 1 FROM %i a WHERE a.message_id = %i.id))';
            array_push($args, $tAtt, $t);
        }
        if ($dateRange !== '' && $dateRange !== 'any') {
            $nowTs = current_time('timestamp');
            $todayStart = wp_date('Y-m-d 00:00:00', $nowTs);
            switch ($dateRange) {
                case 'today':
                    $where[] = 'received_at >= %s';
                    $args[] = $todayStart;
                    break;
                case 'yesterday':
                    $yestStart = wp_date('Y-m-d 00:00:00', $nowTs - DAY_IN_SECONDS);
                    $where[] = '(received_at >= %s AND received_at < %s)';
                    array_push($args, $yestStart, $todayStart);
                    break;
                case '7d':
                    $where[] = 'received_at >= %s';
                    $args[] = wp_date('Y-m-d H:i:s', $nowTs - (7 * DAY_IN_SECONDS));
                    break;
                case '30d':
                    $where[] = 'received_at >= %s';
                    $args[] = wp_date('Y-m-d H:i:s', $nowTs - (30 * DAY_IN_SECONDS));
                    break;
                case '90d':
                    $where[] = 'received_at >= %s';
                    $args[] = wp_date('Y-m-d H:i:s', $nowTs - (90 * DAY_IN_SECONDS));
                    break;
                case 'older_1y':
                    $where[] = 'received_at < %s';
                    $args[] = wp_date('Y-m-d H:i:s', $nowTs - YEAR_IN_SECONDS);
                    break;
            }
        }
        if ($filterFrom !== '') {
            $fromLike = '%' . $wpdb->esc_like($filterFrom) . '%';
            $where[] = '(from_name LIKE %s OR from_email LIKE %s)';
            array_push($args, $fromLike, $fromLike);
        }
        if ($filterTo !== '') {
            $toLike = '%' . $wpdb->esc_like($filterTo) . '%';
            $where[] = '(to_email LIKE %s OR cc_email LIKE %s)';
            array_push($args, $toLike, $toLike);
        }
        if ($filterExclude !== '') {
            $exLike = '%' . $wpdb->esc_like($filterExclude) . '%';
            $where[] = "(COALESCE(subject, '') NOT LIKE %s AND COALESCE(snippet, '') NOT LIKE %s AND COALESCE(from_name, '') NOT LIKE %s AND COALESCE(from_email, '') NOT LIKE %s)";
            array_push($args, $exLike, $exLike, $exLike, $exLike);
        }
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where[] = '(subject LIKE %s OR from_name LIKE %s OR from_email LIKE %s OR snippet LIKE %s)';
            array_push($args, $like, $like, $like, $like);
        }
        if ($catId > 0) {
            $where[] = 'FIND_IN_SET(%d, category_ids)';
            $args[] = $catId;
        }

        $whereSql = implode(' AND ', $where);

        // Step 1: Total count for Gmail-style pagination
        $countArgs = array_merge([$t], $args);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $total = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE {$whereSql}", $countArgs));
        $totalPages = max(1, (int)ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $pageBaseOffset = ($page - 1) * $perPage;
        $remainingInPage = max(0, $perPage - $chunkOffset);
        $fetchLimit = min($chunkSize, $remainingInPage);
        $sqlOffset = $pageBaseOffset + $chunkOffset;

        $rows = [];
        if ($fetchLimit > 0 && $sqlOffset < $total) {
            // Step 2: Lightweight query (excludes body_html & headers_raw for high speed)
            $queryArgs = array_merge([$t], $args, [$fetchLimit, $sqlOffset]);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id, account_id, folder, from_name, from_email, to_email, subject, snippet, spf_status, dkim_status, dmarc_status, has_tracker, is_seen, is_starred, is_important, is_archived, is_trash, is_outgoing, has_attachments, category_ids, received_at FROM %i WHERE {$whereSql} ORDER BY received_at {$sortOrder}, id {$sortOrder} LIMIT %d OFFSET %d", $queryArgs), ARRAY_A) ?: [];
        }

        $loadedInPage = $chunkOffset + count($rows);
        $pageMaxItems = min($perPage, max(0, $total - $pageBaseOffset));
        $hasMoreChunks = ($loadedInPage < $pageMaxItems) && !empty($rows);

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ($accountId > 0) {
            $counts = [
                'inbox'     => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE account_id = %d AND is_outgoing = 0 AND is_archived = 0 AND is_trash = 0', $t, $accountId)),
                'unread'    => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE account_id = %d AND is_outgoing = 0 AND is_archived = 0 AND is_trash = 0 AND is_seen = 0', $t, $accountId)),
                'starred'   => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE account_id = %d AND is_starred = 1 AND is_trash = 0', $t, $accountId)),
                'important' => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE account_id = %d AND is_important = 1 AND is_trash = 0', $t, $accountId)),
                'sent'      => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE account_id = %d AND is_outgoing = 1 AND is_trash = 0', $t, $accountId)),
                'archive'   => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE account_id = %d AND is_archived = 1 AND is_trash = 0', $t, $accountId)),
                'trash'     => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE account_id = %d AND is_trash = 1', $t, $accountId)),
            ];
        } else {
            $counts = [
                'inbox'     => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE is_outgoing = 0 AND is_archived = 0 AND is_trash = 0', $t)),
                'unread'    => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE is_outgoing = 0 AND is_archived = 0 AND is_trash = 0 AND is_seen = 0', $t)),
                'starred'   => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE is_starred = 1 AND is_trash = 0', $t)),
                'important' => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE is_important = 1 AND is_trash = 0', $t)),
                'sent'      => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE is_outgoing = 1 AND is_trash = 0', $t)),
                'archive'   => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE is_archived = 1 AND is_trash = 0', $t)),
                'trash'     => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE is_trash = 1', $t)),
            ];
        }

        $allAccounts = $wpdb->get_results($wpdb->prepare('SELECT id, name, email_address, provider, is_active, last_sync_at, last_error FROM %i ORDER BY id ASC', $tAcc), ARRAY_A) ?: [];
        $selectedAcc = null;
        if ($accountId > 0) {
            foreach ($allAccounts as $aRow) {
                if ((int)$aRow['id'] === $accountId) {
                    $selectedAcc = $aRow;
                    break;
                }
            }
        }
        if ($selectedAcc === null) {
            foreach ($allAccounts as $aRow) {
                if ((int)$aRow['is_active'] === 1) {
                    $selectedAcc = $aRow;
                    break;
                }
            }
        }
        if ($selectedAcc === null && !empty($allAccounts)) {
            $selectedAcc = $allAccounts[0];
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        wp_send_json_success([
            'messages'          => $rows,
            'counts'            => $counts,
            'total'             => $total,
            'page'              => $page,
            'per_page'          => $perPage,
            'total_pages'       => $totalPages,
            'chunk_offset'      => $chunkOffset,
            'loaded_in_page'    => $loadedInPage,
            'page_max_items'    => $pageMaxItems,
            'has_more_chunks'   => $hasMoreChunks,
            'next_chunk_offset' => $loadedInPage,
            'account'           => $selectedAcc,
            'accounts'          => $allAccounts,
            'active_account_id' => $accountId,
        ]);
        } catch (\Throwable $e) {
            self::safe_exception_error($e, __('Unable to load messages. Please try again.', 'veltn-mail'), 500);
        }
    }

    public static function smp_lite_get_message()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $tMsg = SMP_Lite_DB::table('messages');
        $tAtt = SMP_Lite_DB::table('attachments');
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $msg = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', $tMsg, $id), ARRAY_A);
        if (!$msg) {
            wp_send_json_error(['message' => __('Message not found.', 'veltn-mail')]);
        }
        $wpdb->update($tMsg, ['is_seen' => 1], ['id' => $id]);
        $msg['is_seen'] = 1;
        $atts = $wpdb->get_results($wpdb->prepare('SELECT id, filename, mime_type, file_size FROM %i WHERE message_id = %d', $tAtt, $id), ARRAY_A);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        wp_send_json_success(['message' => $msg, 'attachments' => $atts ?: []]);
    }

    public static function smp_lite_message_action()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $op = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
        $t  = SMP_Lite_DB::table('messages');
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', $t, $id), ARRAY_A);
        if (!$row) {
            wp_send_json_error(['message' => __('Message not found.', 'veltn-mail')]);
        }
        switch ($op) {
            case 'star':
                $wpdb->update($t, ['is_starred' => $row['is_starred'] ? 0 : 1], ['id' => $id]);
                break;
            case 'important':
                $wpdb->update($t, ['is_important' => $row['is_important'] ? 0 : 1], ['id' => $id]);
                break;
            case 'toggle_read':
                $wpdb->update($t, ['is_seen' => $row['is_seen'] ? 0 : 1], ['id' => $id]);
                break;
            case 'archive':
                $wpdb->update($t, ['is_archived' => 1, 'is_trash' => 0], ['id' => $id]);
                break;
            case 'unarchive':
                $wpdb->update($t, ['is_archived' => 0], ['id' => $id]);
                break;
            case 'trash':
                $wpdb->update($t, ['is_trash' => 1], ['id' => $id]);
                break;
            case 'restore':
                $wpdb->update($t, ['is_trash' => 0, 'is_archived' => 0], ['id' => $id]);
                break;
            case 'delete_permanently':
                SMP_Lite_DB::delete_attachment_files_for_messages([$id]);
                $wpdb->delete(SMP_Lite_DB::table('attachments'), ['message_id' => $id]);
                $wpdb->delete($t, ['id' => $id]);
                break;
            case 'set_categories':
                $rawIds = (isset($_POST['category_ids']) && is_array($_POST['category_ids'])) ? array_map('absint', wp_unslash($_POST['category_ids'])) : [];
                $ids = array_filter($rawIds);
                $wpdb->update($t, ['category_ids' => implode(',', $ids)], ['id' => $id]);
                break;
            default:
                wp_send_json_error(['message' => __('Unsupported action.', 'veltn-mail')]);
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        wp_send_json_success(['ok' => true]);
    }

    public static function smp_lite_bulk_action()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $op  = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
        $raw = (isset($_POST['ids']) && is_array($_POST['ids'])) ? array_map('absint', wp_unslash($_POST['ids'])) : [];
        $ids = array_values(array_unique(array_filter($raw)));
        if (empty($ids)) {
            wp_send_json_error(['message' => __('No messages selected.', 'veltn-mail')]);
        }
        $t    = SMP_Lite_DB::table('messages');
        $tAtt = SMP_Lite_DB::table('attachments');
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $msgArgs = array_merge([$t], $ids);
        $attArgs = array_merge([$tAtt], $ids);

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
        switch ($op) {
            case 'mark_read':
                $wpdb->query($wpdb->prepare("UPDATE %i SET is_seen = 1 WHERE id IN ({$placeholders})", $msgArgs));
                break;
            case 'mark_unread':
                $wpdb->query($wpdb->prepare("UPDATE %i SET is_seen = 0 WHERE id IN ({$placeholders})", $msgArgs));
                break;
            case 'archive':
                $wpdb->query($wpdb->prepare("UPDATE %i SET is_archived = 1, is_trash = 0 WHERE id IN ({$placeholders})", $msgArgs));
                break;
            case 'unarchive':
                $wpdb->query($wpdb->prepare("UPDATE %i SET is_archived = 0 WHERE id IN ({$placeholders})", $msgArgs));
                break;
            case 'trash':
                $wpdb->query($wpdb->prepare("UPDATE %i SET is_trash = 1 WHERE id IN ({$placeholders})", $msgArgs));
                break;
            case 'restore':
                $wpdb->query($wpdb->prepare("UPDATE %i SET is_trash = 0, is_archived = 0 WHERE id IN ({$placeholders})", $msgArgs));
                break;
            case 'delete_permanently':
                SMP_Lite_DB::delete_attachment_files_for_messages($ids);
                $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE message_id IN ({$placeholders})", $attArgs));
                $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE id IN ({$placeholders})", $msgArgs));
                break;
            default:
                wp_send_json_error(['message' => __('Unsupported bulk action.', 'veltn-mail')]);
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
        wp_send_json_success(['ok' => true, 'affected' => count($ids)]);
    }

    public static function smp_lite_sync()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        try {
            global $wpdb;
            $tAcc      = SMP_Lite_DB::table('accounts');
            $accountId = isset($_POST['account_id']) ? absint(wp_unslash($_POST['account_id'])) : 0;

            if ($accountId > 0) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $acc = $wpdb->get_row($wpdb->prepare('SELECT id, is_active FROM %i WHERE id = %d', $tAcc, $accountId), ARRAY_A);
                if (!$acc) {
                    wp_send_json_error(['message' => __('Selected email account not found.', 'veltn-mail')], 404);
                }
                if ((int)$acc['is_active'] !== 1) {
                    wp_send_json_error(['message' => __('This email account is currently paused. Enable it before syncing.', 'veltn-mail')]);
                }
                $res = SMP_Lite_Mail::sync_account($accountId, 30);
                if (!empty($res['ok'])) {
                    wp_send_json_success($res);
                }
                wp_send_json_error(['message' => $res['message'] ?? __('Sync failed.', 'veltn-mail')]);
            }

            // Sync all active accounts when no specific account_id is requested.
            $res = SMP_Lite_Mail::sync_all_active(30);
            if (!empty($res['ok'])) {
                wp_send_json_success($res);
            }
            wp_send_json_error(['message' => $res['message'] ?? __('No active email accounts connected yet.', 'veltn-mail')]);
        } catch (\Throwable $e) {
            self::safe_exception_error($e, __('An unexpected error occurred. Please check your configuration and try again.', 'veltn-mail'), 500);
        }
    }

    public static function smp_lite_backfill()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        try {
            global $wpdb;
            $tAcc      = SMP_Lite_DB::table('accounts');
            $accountId = isset($_POST['account_id']) ? absint(wp_unslash($_POST['account_id'])) : 0;

            if ($accountId > 0) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $accId = (int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id = %d AND is_active = 1', $tAcc, $accountId));
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $activeIds = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE is_active = 1 ORDER BY id ASC', $tAcc));
                $accId = !empty($activeIds) ? (int)$activeIds[0] : 0;
            }

            if ($accId <= 0) {
                wp_send_json_error(['message' => __('No active email account connected yet.', 'veltn-mail')]);
            }
            $batchSize = isset($_POST['batch_size']) ? max(5, min(25, absint(wp_unslash($_POST['batch_size'])))) : 15;
            $res = SMP_Lite_Mail::backfill_account($accId, $batchSize, 10);
            $res['account_id'] = $accId;
            if (!empty($res['ok'])) {
                wp_send_json_success($res);
            }
            wp_send_json_error(['message' => $res['message'] ?? __('Backfill failed.', 'veltn-mail')]);
        } catch (\Throwable $e) {
            self::safe_exception_error($e, __('An unexpected error occurred. Please check your configuration and try again.', 'veltn-mail'), 500);
        }
    }

    public static function smp_lite_send_email()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        try {
            global $wpdb;
            $accountId = isset($_POST['account_id']) ? absint(wp_unslash($_POST['account_id'])) : 0;
            $toRaw     = isset($_POST['to']) ? sanitize_text_field(wp_unslash($_POST['to'])) : '';
            $cc        = isset($_POST['cc']) ? sanitize_text_field(wp_unslash($_POST['cc'])) : '';
            $bcc       = isset($_POST['bcc']) ? sanitize_text_field(wp_unslash($_POST['bcc'])) : '';
            $subject   = isset($_POST['subject']) ? sanitize_text_field(wp_unslash($_POST['subject'])) : '';
            $body      = isset($_POST['body']) ? wp_kses_post(wp_unslash($_POST['body'])) : '';

            $toList = SMP_Lite_Mail::parse_recipient_list($toRaw);
            if (empty($toList)) {
                wp_send_json_error(['message' => __('Valid recipient email is required.', 'veltn-mail')]);
            }

            $tAcc = SMP_Lite_DB::table('accounts');
            if ($accountId > 0) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $acc = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d AND is_active = 1', $tAcc, $accountId), ARRAY_A);
                if (!$acc) {
                    wp_send_json_error(['message' => __('Selected sending account is not available or is paused.', 'veltn-mail')]);
                }
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $activeAccounts = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE is_active = 1 ORDER BY id ASC', $tAcc), ARRAY_A);
                $acc = !empty($activeAccounts) ? $activeAccounts[0] : null;
                if (!$acc) {
                    wp_send_json_error(['message' => __('Connect and activate an email account first.', 'veltn-mail')]);
                }
            }

            $ok = SMP_Lite_Mail::send_email($acc, implode(', ', $toList), $subject, $body, $cc, $bcc);
            if ($ok) {
                wp_send_json_success(['message' => __('Email sent successfully.', 'veltn-mail'), 'account_id' => (int)$acc['id']]);
            }
            $errMsg = SMP_Lite_Mail::$last_send_error !== ''
                ? SMP_Lite_Mail::$last_send_error
                : __('Could not send email. Please verify your SMTP settings.', 'veltn-mail');
            wp_send_json_error(['message' => $errMsg]);
        } catch (\Throwable $e) {
            self::safe_exception_error($e, __('An unexpected error occurred. Please check your configuration and try again.', 'veltn-mail'), 500);
        }
    }

    public static function smp_lite_list_accounts()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $tAcc = SMP_Lite_DB::table('accounts');
        $tMsg = SMP_Lite_DB::table('messages');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT a.id, a.name, a.email_address, a.provider, a.imap_host, a.imap_port, a.imap_encryption, a.smtp_host, a.smtp_port, a.smtp_encryption, a.username, a.signature_html, a.is_active, a.last_sync_at, a.last_error, CASE WHEN a.password_enc IS NOT NULL AND a.password_enc != '' THEN 1 ELSE 0 END AS has_password, (SELECT COUNT(*) FROM %i m WHERE m.account_id = a.id AND m.is_trash = 0) AS message_count FROM %i a ORDER BY a.id ASC",
            $tMsg,
            $tAcc
        ), ARRAY_A);
        wp_send_json_success(['accounts' => $rows ?: []]);
    }

    public static function smp_lite_toggle_account()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $id       = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
        $isActive = !empty($_POST['is_active']) ? 1 : 0;
        if ($id <= 0) {
            wp_send_json_error(['message' => __('Invalid account ID.', 'veltn-mail')], 400);
        }
        $tAcc = SMP_Lite_DB::table('accounts');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $exists = (int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id = %d', $tAcc, $id));
        if ($exists <= 0) {
            wp_send_json_error(['message' => __('Account not found.', 'veltn-mail')], 404);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update($tAcc, ['is_active' => $isActive], ['id' => $id]);
        wp_send_json_success([
            'id'        => $id,
            'is_active' => $isActive,
            'message'   => $isActive ? __('Account enabled.', 'veltn-mail') : __('Account paused.', 'veltn-mail'),
        ]);
    }

    public static function smp_lite_save_account()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $t = SMP_Lite_DB::table('accounts');
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $email = isset($_POST['email_address']) ? sanitize_email(wp_unslash($_POST['email_address'])) : '';
        if (!is_email($email)) {
            wp_send_json_error(['message' => __('Please enter a valid email address.', 'veltn-mail')]);
        }
        $imapHost = isset($_POST['imap_host']) ? sanitize_text_field(wp_unslash($_POST['imap_host'])) : '';
        $imapPort = isset($_POST['imap_port']) ? absint($_POST['imap_port']) : 993;
        $smtpHost = isset($_POST['smtp_host']) ? sanitize_text_field(wp_unslash($_POST['smtp_host'])) : '';
        $smtpPort = isset($_POST['smtp_port']) ? absint($_POST['smtp_port']) : 587;

        if ($imapHost !== '') {
            $vImap = SMP_Lite_Mail::validate_mail_host($imapHost, $imapPort);
            if (!$vImap['ok']) {
                wp_send_json_error(['message' => $vImap['message']]);
            }
            $imapHost = $vImap['host'];
            $imapPort = $vImap['port'];
        }
        if ($smtpHost !== '') {
            $vSmtp = SMP_Lite_Mail::validate_mail_host($smtpHost, $smtpPort);
            if (!$vSmtp['ok']) {
                wp_send_json_error(['message' => $vSmtp['message']]);
            }
            $smtpHost = $vSmtp['host'];
            $smtpPort = $vSmtp['port'];
        }

        $imapEnc = isset($_POST['imap_encryption']) ? sanitize_key(wp_unslash($_POST['imap_encryption'])) : 'ssl';
        if (!in_array($imapEnc, ['ssl', 'tls', 'none'], true)) {
            $imapEnc = 'ssl';
        }
        $smtpEnc = isset($_POST['smtp_encryption']) ? sanitize_key(wp_unslash($_POST['smtp_encryption'])) : 'tls';
        if (!in_array($smtpEnc, ['ssl', 'tls', 'none'], true)) {
            $smtpEnc = 'tls';
        }

        $data = [
            'user_id'         => get_current_user_id(),
            'name'            => isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : $email,
            'email_address'   => $email,
            'provider'        => isset($_POST['provider']) ? sanitize_key(wp_unslash($_POST['provider'])) : 'custom',
            'imap_host'       => $imapHost,
            'imap_port'       => $imapPort,
            'imap_encryption' => $imapEnc,
            'smtp_host'       => $smtpHost,
            'smtp_port'       => $smtpPort,
            'smtp_encryption' => $smtpEnc,
            'username'        => isset($_POST['username']) ? sanitize_text_field(wp_unslash($_POST['username'])) : $email,
            'signature_html'  => isset($_POST['signature_html']) ? wp_kses_post(wp_unslash($_POST['signature_html'])) : '',
            'is_active'       => isset($_POST['is_active']) ? (!empty($_POST['is_active']) ? 1 : 0) : 1,
        ];
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $pass = isset($_POST['password']) ? (string)wp_unslash($_POST['password']) : '';
        if (!self::is_masked_secret($pass)) {
            $data['password_enc'] = SMP_Lite_DB::encrypt_secret($pass);
        }
        if ($id > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update($t, $data, ['id' => $id]);
        } else {
            $data['created_at'] = current_time('mysql');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->insert($t, $data);
            $id = (int)$wpdb->insert_id;
        }
        wp_send_json_success(['id' => $id, 'message' => __('Email account saved successfully.', 'veltn-mail')]);
    }

    public static function smp_lite_delete_account()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        if ($id > 0) {
            $tMsg = SMP_Lite_DB::table('messages');
            $tAtt = SMP_Lite_DB::table('attachments');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $msgIds = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE account_id = %d', $tMsg, $id));
            if (!empty($msgIds)) {
                SMP_Lite_DB::delete_attachment_files_for_messages($msgIds);
                $ph = implode(',', array_fill(0, count($msgIds), '%d'));
                $attArgs = array_merge([$tAtt], array_map('absint', $msgIds));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE message_id IN ({$ph})", $attArgs));
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->delete(SMP_Lite_DB::table('accounts'), ['id' => $id]);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->delete($tMsg, ['account_id' => $id]);
        }
        wp_send_json_success(['message' => __('Account removed.', 'veltn-mail')]);
    }

    public static function smp_lite_test_account()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        try {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $pass = isset($_POST['password']) ? (string)wp_unslash($_POST['password']) : '';
            $id   = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
            if (self::is_masked_secret($pass) && $id > 0) {
                global $wpdb;
                $tAcc = SMP_Lite_DB::table('accounts');
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $enc = $wpdb->get_var($wpdb->prepare('SELECT password_enc FROM %i WHERE id = %d', $tAcc, $id));
                if ($enc) {
                    $pass = SMP_Lite_DB::decrypt_secret($enc);
                }
            }
            $res = SMP_Lite_Mail::test_connection([
                'email_address' => isset($_POST['email_address']) ? sanitize_email(wp_unslash($_POST['email_address'])) : '',
                'imap_host'     => isset($_POST['imap_host']) ? sanitize_text_field(wp_unslash($_POST['imap_host'])) : '',
                'imap_port'     => isset($_POST['imap_port']) ? absint(wp_unslash($_POST['imap_port'])) : 993,
                'imap_enc'      => isset($_POST['imap_encryption']) ? sanitize_key(wp_unslash($_POST['imap_encryption'])) : 'ssl',
                'smtp_host'     => isset($_POST['smtp_host']) ? sanitize_text_field(wp_unslash($_POST['smtp_host'])) : '',
                'smtp_port'     => isset($_POST['smtp_port']) ? absint(wp_unslash($_POST['smtp_port'])) : 587,
                'smtp_enc'      => isset($_POST['smtp_encryption']) ? sanitize_key(wp_unslash($_POST['smtp_encryption'])) : 'tls',
                'username'      => isset($_POST['username']) ? sanitize_text_field(wp_unslash($_POST['username'])) : '',
                'password'      => $pass,
            ]);
            wp_send_json_success($res);
        } catch (\Throwable $e) {
            self::safe_exception_error($e, __('An unexpected error occurred. Please check your configuration and try again.', 'veltn-mail'), 500);
        }
    }

    public static function smp_lite_list_categories()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $tCat = SMP_Lite_DB::table('categories');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id ASC', $tCat), ARRAY_A);
        wp_send_json_success(['categories' => $rows ?: []]);
    }

    public static function smp_lite_save_category()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $t = SMP_Lite_DB::table('categories');
        $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
        if ($id > 0 && !empty($_POST['toggle_only'])) {
            $isActive = !empty($_POST['is_active']) ? 1 : 0;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update($t, ['is_active' => $isActive], ['id' => $id]);
            wp_send_json_success([
                'id'        => $id,
                'is_active' => $isActive,
                'message'   => $isActive ? __('Category enabled.', 'veltn-mail') : __('Category disabled.', 'veltn-mail'),
            ]);
        }
        $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        if ($name === '') {
            wp_send_json_error(['message' => __('Category name is required.', 'veltn-mail')]);
        }
        $rawColor = isset($_POST['color']) ? sanitize_text_field(wp_unslash($_POST['color'])) : '#3b82f6';
        $color = sanitize_hex_color($rawColor) ?: '#3b82f6';
        $isActive = isset($_POST['is_active']) ? (!empty($_POST['is_active']) ? 1 : 0) : 1;
        $data = [
            'name'        => $name,
            'color'       => $color,
            'description' => isset($_POST['description']) ? sanitize_text_field(wp_unslash($_POST['description'])) : '',
            'is_active'   => $isActive,
        ];
        if ($id > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update($t, $data, ['id' => $id]);
        } else {
            $data['created_at'] = current_time('mysql');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->insert($t, $data);
        }
        wp_send_json_success(['message' => __('Category saved.', 'veltn-mail')]);
    }

    public static function smp_lite_delete_category()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        if ($id > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->delete(SMP_Lite_DB::table('categories'), ['id' => $id]);
        }
        wp_send_json_success(['message' => __('Category deleted.', 'veltn-mail')]);
    }

    public static function smp_lite_list_templates()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $tTpl = SMP_Lite_DB::table('templates');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id ASC', $tTpl), ARRAY_A);
        wp_send_json_success(['templates' => $rows ?: []]);
    }

    public static function smp_lite_save_template()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $t = SMP_Lite_DB::table('templates');
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        if ($name === '') {
            wp_send_json_error(['message' => __('Template name is required.', 'veltn-mail')]);
        }
        $data = [
            'name'      => $name,
            'subject'   => isset($_POST['subject']) ? sanitize_text_field(wp_unslash($_POST['subject'])) : '',
            'body_html' => isset($_POST['body_html']) ? wp_kses_post(wp_unslash($_POST['body_html'])) : '',
        ];
        if ($id > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update($t, $data, ['id' => $id]);
        } else {
            $data['created_at'] = current_time('mysql');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->insert($t, $data);
        }
        wp_send_json_success(['message' => __('Template saved.', 'veltn-mail')]);
    }

    public static function smp_lite_delete_template()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        global $wpdb;
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        if ($id > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->delete(SMP_Lite_DB::table('templates'), ['id' => $id]);
        }
        wp_send_json_success(['message' => __('Template deleted.', 'veltn-mail')]);
    }

    public static function smp_lite_system_health()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        wp_send_json_success(['checks' => SMP_Lite_DB::system_health()]);
    }

    public static function smp_lite_save_settings()
    {
        if (!check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page.', 'veltn-mail')], 403);
        }
        self::guard();
        if (isset($_POST['privacy_shield'])) {
            $shield = !empty($_POST['privacy_shield']) ? '1' : '0';
            update_option('smp_lite_privacy_shield', $shield, false);
        }
        if (isset($_POST['delete_on_uninstall'])) {
            $delOnUn = !empty($_POST['delete_on_uninstall']) ? '1' : '0';
            update_option('smp_lite_delete_data_on_uninstall', $delOnUn, false);
        }
        if (isset($_POST['inbox_per_page'])) {
            $pp = max(10, min(500, absint(wp_unslash($_POST['inbox_per_page']))));
            update_option('smp_lite_inbox_per_page', $pp, false);
        }
        if (isset($_POST['language'])) {
            $lang = sanitize_text_field(wp_unslash($_POST['language']));
            $allowed = array_keys(SMP_Lite_I18n::get_languages());
            if ($lang === 'auto' || in_array($lang, $allowed, true)) {
                update_option('smp_lite_language', $lang, false);
            }
        }
        wp_send_json_success([
            'message'      => __('Settings saved.', 'veltn-mail'),
            'activeLocale' => SMP_Lite_I18n::get_active_locale(),
            'inboxPerPage' => (int)get_option('smp_lite_inbox_per_page', 50),
        ]);
    }

    public static function smp_lite_download_attachment()
    {
        if (!current_user_can('manage_options') || !check_ajax_referer('smp_lite_nonce', 'nonce', false)) {
            wp_die(esc_html__('Unauthorized', 'veltn-mail'), 403);
        }
        global $wpdb;
        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;
        $tAtt = SMP_Lite_DB::table('attachments');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $att = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', $tAtt, $id), ARRAY_A);
        if (!$att || empty($att['storage_path']) || !file_exists($att['storage_path'])) {
            wp_die(esc_html__('Attachment not found.', 'veltn-mail'), 404);
        }
        $base = realpath(SMP_Lite_DB::get_upload_dir());
        $real = realpath($att['storage_path']);
        $basePrefix = $base ? (rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) : '';
        if (!$base || !$real || !is_file($real) || strpos($real, $basePrefix) !== 0) {
            wp_die(esc_html__('Invalid file path.', 'veltn-mail'), 403);
        }
        $safeDlName = sanitize_file_name($att['filename'] ?: 'attachment.bin');
        $safeDlName = str_replace(['"', '\\', "\r", "\n"], '', $safeDlName);
        if ($safeDlName === '') {
            $safeDlName = 'attachment.bin';
        }
        if (function_exists('nocache_headers')) {
            nocache_headers();
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cache-Control: private, no-store, max-age=0');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $safeDlName . '"');
        header('Content-Length: ' . (int)filesize($real));
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
        readfile($real);
        exit;
    }
}
