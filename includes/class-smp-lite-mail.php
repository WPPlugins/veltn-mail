<?php
if (!defined('ABSPATH')) {
    exit;
}

class SMP_Lite_Mail
{
    /** Maximum allowed decoded size for a single attachment (25 MB). */
    const MAX_ATTACHMENT_BYTES = 26214400;

    /** Maximum allowed combined decoded size for all attachments in one email (50 MB). */
    const MAX_EMAIL_ATTACHMENTS_BYTES = 52428800;

    /** Chunk size (64 KB) used for streaming attachment decoding to disk. */
    const STREAM_CHUNK_BYTES = 65536;

    /** Maximum size (5 MB) for inline HTML/plain text body parts. */
    const MAX_BODY_PART_BYTES = 5242880;

    /** Last non-sensitive send_email() error message. */
    public static $last_send_error = '';

    /**
     * Build IMAP mailbox connection flags with TLS certificate validation enabled by default.
     * Site administrators using self-signed internal mail servers may opt out via the
     * `smp_lite_imap_validate_cert` filter.
     *
     * @param string $enc  Encryption mode: ssl, tls, or none.
     * @param string $host Mail server hostname.
     * @return string
     */
    private static function build_imap_flags($enc, $host = '')
    {
        $enc = strtolower((string)$enc);
        $validateCert = (bool) apply_filters('smp_lite_imap_validate_cert', true, (string)$host);
        $certFlag = $validateCert ? '/validate-cert' : '/novalidate-cert';
        if ($enc === 'ssl') {
            return '/imap/ssl' . $certFlag;
        }
        if ($enc === 'tls') {
            return '/imap/tls' . $certFlag;
        }
        return '/imap/notls';
    }

    /**
     * Log non-sensitive attachment limit diagnostics only when WP_DEBUG_LOG is active.
     */
    private static function log_attachment_notice($message)
    {
        if (defined('WP_DEBUG') && WP_DEBUG && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('[Veltn Mail] ' . sanitize_text_field((string)$message));
        }
    }
    private static function substr_utf8($str, $start, $len)
    {
        $str = (string)$str;
        if (function_exists('mb_substr')) {
            return mb_substr($str, $start, $len, 'UTF-8');
        }
        return substr($str, $start, $len);
    }

    /**
     * Validates an IMAP/SMTP host and port against hostname injection and SSRF
     * (blocks loopback, private, link-local, and cloud metadata IP ranges).
     */
    public static function validate_mail_host($host, $port)
    {
        $host = trim((string)$host);
        $port = (int)$port;
        if ($host === '' || strlen($host) > 253) {
            return ['ok' => false, 'message' => 'Mail server hostname is required.'];
        }
        if ($port < 1 || $port > 65535) {
            return ['ok' => false, 'message' => 'Invalid mail server port.'];
        }
        // Reject characters that could inject imap_open flags or socket schemes
        if (preg_match('/[\s{}\/\\:@?#\[\]\x00-\x1f\x7f]/', $host)) {
            return ['ok' => false, 'message' => 'Invalid characters in mail server hostname.'];
        }

        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if (!$isIp && !preg_match('/^(?=.{1,253}$)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,63}$/', $host)) {
            return ['ok' => false, 'message' => 'Mail server must be a valid fully qualified hostname or public IP address.'];
        }

        $allowPrivate = (bool)apply_filters('smp_lite_allow_private_hosts', false, $host, $port);
        if (!$allowPrivate) {
            $ips = [];
            if ($isIp) {
                $ips[] = $host;
            } else {
                $v4 = @gethostbynamel($host);
                if (is_array($v4)) {
                    $ips = array_merge($ips, $v4);
                }
                if (function_exists('dns_get_record')) {
                    $aaaa = @dns_get_record($host, DNS_AAAA);
                    if (is_array($aaaa)) {
                        foreach ($aaaa as $rec) {
                            if (!empty($rec['ipv6'])) {
                                $ips[] = $rec['ipv6'];
                            }
                        }
                    }
                }
            }
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    return ['ok' => false, 'message' => 'Connections to private, loopback, or reserved network addresses are blocked for security.'];
                }
            }
        }

        return ['ok' => true, 'host' => $host, 'port' => $port];
    }

    private static function sanitize_header_line($val)
    {
        return trim(preg_replace('/[\r\n\x00-\x1f\x7f]+/', ' ', (string)$val));
    }

    private static function parse_recipient_list($raw)
    {
        $raw = (string)$raw;
        if (trim($raw) === '') {
            return [];
        }
        $parts = preg_split('/[,;]+/', $raw);
        $valid = [];
        foreach ((array)$parts as $p) {
            $p = self::sanitize_header_line($p);
            if ($p === '') {
                continue;
            }
            // Support "Name <email@example.com>" or plain email
            if (preg_match('/<([^>]+)>/', $p, $m)) {
                $email = sanitize_email($m[1]);
            } else {
                $email = sanitize_email($p);
            }
            if ($email !== '' && is_email($email)) {
                $valid[] = $email;
            }
        }
        return array_values(array_unique($valid));
    }

    /**
     * Accurately parse an email's real date from RFC 2822 Date header, IMAP MailDate, or udate,
     * converting cleanly into WordPress site-local time.
     */
    public static function parse_email_date_info($hdr = null, $rawHeaders = '')
    {
        $ts = 0;

        // 1. Try explicit Date: header from raw headers first
        if (is_string($rawHeaders) && $rawHeaders !== '') {
            if (preg_match('/^Date:\s*(.+?)(?:\r?\n(?![ \t])|\z)/ims', $rawHeaders, $m)) {
                $ts = self::parse_rfc2822_timestamp(preg_replace('/\r?\n[ \t]+/', ' ', trim($m[1])));
            }
        }

        // 2. Fallback to $hdr->date or $hdr->MailDate
        if ($ts <= 0 && is_object($hdr)) {
            if (!empty($hdr->date)) {
                $ts = self::parse_rfc2822_timestamp((string)$hdr->date);
            }
            if ($ts <= 0 && !empty($hdr->MailDate)) {
                $ts = self::parse_rfc2822_timestamp((string)$hdr->MailDate);
            }
            if ($ts <= 0 && !empty($hdr->udate) && is_numeric($hdr->udate)) {
                $cand = (int)$hdr->udate;
                if ($cand > 946684800 && $cand < (time() + 86400 * 2)) {
                    $ts = $cand;
                }
            }
        }

        if ($ts <= 0) {
            $ts = time();
        }

        // Clamp absurd future timestamps (> 48h ahead)
        $now = time();
        if ($ts > $now + 172800) {
            $ts = $now;
        }

        if (function_exists('wp_date')) {
            $localMysql = wp_date('Y-m-d H:i:s', $ts);
        } else {
            $localMysql = get_date_from_gmt(gmdate('Y-m-d H:i:s', $ts), 'Y-m-d H:i:s');
        }

        return [
            'timestamp'   => $ts,
            'gmt_mysql'   => gmdate('Y-m-d H:i:s', $ts),
            'local_mysql' => $localMysql,
        ];
    }

    private static function parse_rfc2822_timestamp($raw)
    {
        $raw = trim((string)$raw);
        if ($raw === '') {
            return 0;
        }
        // Strip trailing timezone comments like "(UTC)", "(PDT)", "(GMT+03:30)"
        $clean = trim(preg_replace('/\s*\([^)]*\)\s*/', ' ', $raw));
        // Normalize multiple spaces
        $clean = preg_replace('/\s+/', ' ', $clean);
        // Strip invalid weekday prefix if malformed
        $candidates = [$clean];
        if (strpos($clean, ',') !== false) {
            $candidates[] = trim(substr($clean, strpos($clean, ',') + 1));
        }

        foreach ($candidates as $cand) {
            try {
                $dt = new DateTimeImmutable($cand);
                $ts = $dt->getTimestamp();
                if ($ts > 946684800) {
                    return $ts;
                }
            } catch (Exception $e) {
                // Fallback to strtotime
            }
            $ts = @strtotime($cand);
            if ($ts !== false && $ts > 946684800) {
                return (int)$ts;
            }
        }
        return 0;
    }

    public static function get_presets()
    {
        return [
            'gmail'    => ['label' => 'Gmail',          'imap_host' => 'imap.gmail.com',            'imap_port' => 993, 'imap_enc' => 'ssl', 'smtp_host' => 'smtp.gmail.com',            'smtp_port' => 587, 'smtp_enc' => 'tls', 'hint' => 'Use a 16-character Google App Password (requires 2-Step Verification).'],
            'outlook'  => ['label' => 'Outlook / 365',  'imap_host' => 'outlook.office365.com',     'imap_port' => 993, 'imap_enc' => 'ssl', 'smtp_host' => 'smtp.office365.com',        'smtp_port' => 587, 'smtp_enc' => 'tls', 'hint' => 'Enter your Microsoft 365 / Outlook address and App Password.'],
            'yahoo'    => ['label' => 'Yahoo Mail',     'imap_host' => 'imap.mail.yahoo.com',       'imap_port' => 993, 'imap_enc' => 'ssl', 'smtp_host' => 'smtp.mail.yahoo.com',       'smtp_port' => 465, 'smtp_enc' => 'ssl', 'hint' => 'Generate a Yahoo App Password in Account Security settings.'],
            'zoho'     => ['label' => 'Zoho Mail',      'imap_host' => 'imap.zoho.com',             'imap_port' => 993, 'imap_enc' => 'ssl', 'smtp_host' => 'smtp.zoho.com',             'smtp_port' => 465, 'smtp_enc' => 'ssl', 'hint' => 'Enable IMAP access inside Zoho Mail Settings first.'],
            'icloud'   => ['label' => 'iCloud Mail',    'imap_host' => 'imap.mail.me.com',          'imap_port' => 993, 'imap_enc' => 'ssl', 'smtp_host' => 'smtp.mail.me.com',          'smtp_port' => 587, 'smtp_enc' => 'tls', 'hint' => 'Use an Apple App-Specific Password from appleid.apple.com.'],
            'fastmail' => ['label' => 'Fastmail',       'imap_host' => 'imap.fastmail.com',         'imap_port' => 993, 'imap_enc' => 'ssl', 'smtp_host' => 'smtp.fastmail.com',         'smtp_port' => 465, 'smtp_enc' => 'ssl', 'hint' => 'Create an App Password for IMAP/SMTP inside Fastmail settings.'],
            'cpanel'   => ['label' => 'cPanel / Host',  'imap_host' => 'mail.yourdomain.com',       'imap_port' => 993, 'imap_enc' => 'ssl', 'smtp_host' => 'mail.yourdomain.com',       'smtp_port' => 465, 'smtp_enc' => 'ssl', 'hint' => 'Replace yourdomain.com with your actual mail server hostname.'],
            'custom'   => ['label' => 'Custom IMAP',    'imap_host' => '',                          'imap_port' => 993, 'imap_enc' => 'ssl', 'smtp_host' => '',                          'smtp_port' => 587, 'smtp_enc' => 'tls', 'hint' => 'Enter the IMAP and SMTP settings provided by your email host.'],
        ];
    }

    public static function test_connection(array $cfg)
    {
        $out = [
            'imap_ok'  => false,
            'smtp_ok'  => false,
            'imap_msg' => '',
            'smtp_msg' => '',
        ];
        if (!function_exists('imap_open')) {
            $out['imap_msg'] = 'PHP IMAP extension is not installed on this server.';
        } else {
            $host = trim((string)($cfg['imap_host'] ?? ''));
            $port = (int)($cfg['imap_port'] ?? 993);
            $enc  = strtolower((string)($cfg['imap_enc'] ?? 'ssl'));
            $user = trim((string)($cfg['username'] ?? ($cfg['email_address'] ?? '')));
            $pass = (string)($cfg['password'] ?? '');
            $vImap = self::validate_mail_host($host, $port);
            if (!$vImap['ok']) {
                $out['imap_msg'] = $vImap['message'];
            } elseif ($user === '' || $pass === '') {
                $out['imap_msg'] = 'Host, username, and password are required.';
            } else {
                $host  = $vImap['host'];
                $port  = $vImap['port'];
                $flags = self::build_imap_flags($enc, isset($vHost['host']) ? $vHost['host'] : ($host ?? ''));
                $mboxStr = '{' . $host . ':' . $port . $flags . '}INBOX';
                $mbox = @imap_open($mboxStr, $user, $pass, OP_READONLY, 1);
                if ($mbox) {
                    $out['imap_ok']  = true;
                    $out['imap_msg'] = 'IMAP connected successfully.';
                    @imap_close($mbox);
                    if (function_exists('imap_errors')) { @imap_errors(); }
                    if (function_exists('imap_alerts')) { @imap_alerts(); }
                } else {
                    $err = imap_last_error();
                    if (function_exists('imap_errors')) { @imap_errors(); }
                    if (function_exists('imap_alerts')) { @imap_alerts(); }
                    $out['imap_msg'] = $err ? (string)$err : 'Could not connect to IMAP server.';
                }
            }
        }

        $sHost = trim((string)($cfg['smtp_host'] ?? ''));
        $sPort = (int)($cfg['smtp_port'] ?? 587);
        $sEnc  = strtolower((string)($cfg['smtp_enc'] ?? 'tls'));
        $vSmtp = self::validate_mail_host($sHost, $sPort);
        if (!$vSmtp['ok']) {
            $out['smtp_msg'] = $vSmtp['message'];
        } else {
            $sHost  = $vSmtp['host'];
            $sPort  = $vSmtp['port'];
            $prefix = ($sEnc === 'ssl') ? 'ssl://' : '';
            $errno = 0;
            $errstr = '';
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen
            $fp = @fsockopen($prefix . $sHost, $sPort, $errno, $errstr, 8);
            if ($fp) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
                $banner = fgets($fp, 512);
                $out['smtp_ok']  = true;
                $out['smtp_msg'] = 'SMTP reachable: ' . trim((string)$banner);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($fp);
            } else {
                $out['smtp_msg'] = 'SMTP unreachable: ' . ($errstr ?: ('Error ' . $errno));
            }
        }
        return $out;
    }

    public static function parse_auth_headers($rawHeaders)
    {
        $res = ['spf' => 'none', 'dkim' => 'none', 'dmarc' => 'none'];
        $h = strtolower((string)$rawHeaders);
        if (preg_match('/\bspf=(pass|fail|softfail|neutral|none)/', $h, $m)) {
            $res['spf'] = $m[1];
        }
        if (preg_match('/\bdkim=(pass|fail|neutral|none)/', $h, $m)) {
            $res['dkim'] = $m[1];
        }
        if (preg_match('/\bdmarc=(pass|fail|bestguesspass|none)/', $h, $m)) {
            $res['dmarc'] = $m[1];
        }
        return $res;
    }

    /**
     * Privacy Shield: detects and removes hidden 1x1 tracking pixels from incoming HTML.
     */
    public static function strip_tracking_pixels($html)
    {
        $html = (string)$html;
        $found = 0;
        if ($html === '') {
            return ['html' => '', 'found' => 0];
        }
        $clean = preg_replace_callback('/<img\b[^>]*>/is', function ($matches) use (&$found) {
            $tag = $matches[0];
            $isTinyW = preg_match('/\bwidth\s*=\s*["\']?\s*[01](px)?\s*["\']?/i', $tag) || preg_match('/width\s*:\s*[01]px/i', $tag);
            $isTinyH = preg_match('/\bheight\s*=\s*["\']?\s*[01](px)?\s*["\']?/i', $tag) || preg_match('/height\s*:\s*[01]px/i', $tag);
            $isHidden = preg_match('/display\s*:\s*none|visibility\s*:\s*hidden|opacity\s*:\s*0\b/i', $tag);
            $isKnownTrack = preg_match('/open\.php|pixel|track|beacon|wf\.gif|spacer\.gif|sendgrid\.net\/wf|list-manage\.com\/track/i', $tag);
            if (($isTinyW && $isTinyH) || $isHidden || $isKnownTrack) {
                $found++;
                return '';
            }
            return $tag;
        }, $html);
        return ['html' => (string)$clean, 'found' => $found];
    }

    /**
     * Sync all active IMAP accounts independently.
     * An error on one account is recorded on that account without interrupting other accounts.
     *
     * @param int $limit Max recent messages to inspect per account.
     * @return array{ok:bool, new_count:int, accounts_synced:int, failed_count:int, results:array, message:string}
     */
    public static function sync_all_active($limit = 30)
    {
        // Prevent overlapping cron / bulk sync runs.
        $globalLockKey = 'smp_lite_cron_all_lock';
        if (get_transient($globalLockKey)) {
            return [
                'ok'              => true,
                'skipped'         => true,
                'new_count'       => 0,
                'accounts_synced' => 0,
                'failed_count'    => 0,
                'results'         => [],
                'message'         => 'Mailbox sync is already in progress.',
            ];
        }
        set_transient($globalLockKey, time(), 300);

        try {
            global $wpdb;
            $table = SMP_Lite_DB::table('accounts');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $accs = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE is_active = 1 ORDER BY id ASC', $table), ARRAY_A);
            if (empty($accs)) {
                return [
                    'ok'              => false,
                    'new_count'       => 0,
                    'accounts_synced' => 0,
                    'failed_count'    => 0,
                    'results'         => [],
                    'message'         => 'No active email accounts configured.',
                ];
            }

            $totalNew    = 0;
            $syncedCount = 0;
            $failedCount = 0;
            $results     = [];

            foreach ((array)$accs as $acc) {
                $accId = (int)$acc['id'];
                try {
                    $r = self::sync_account($accId, $limit);
                } catch (\Throwable $e) {
                    $errTxt = sanitize_text_field($e->getMessage());
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    $wpdb->update($table, ['last_error' => $errTxt], ['id' => $accId]);
                    $r = ['ok' => false, 'message' => $errTxt];
                }
                $r['account_id']    = $accId;
                $r['email_address'] = (string)($acc['email_address'] ?? '');
                $results[] = $r;
                if (!empty($r['ok'])) {
                    $syncedCount++;
                    if (!empty($r['new_count'])) {
                        $totalNew += (int)$r['new_count'];
                    }
                } else {
                    $failedCount++;
                }
            }

            $msg = sprintf(
                'Synced %d new email(s) across %d mailbox(es)%s.',
                $totalNew,
                $syncedCount,
                $failedCount > 0 ? sprintf(' (%d failed)', $failedCount) : ''
            );

            return [
                'ok'              => $syncedCount > 0,
                'new_count'       => $totalNew,
                'accounts_synced' => $syncedCount,
                'failed_count'    => $failedCount,
                'results'         => $results,
                'message'         => $msg,
            ];
        } finally {
            delete_transient($globalLockKey);
        }
    }

    private static function ingest_imap_uid($mbox, array $acc, $uid, $shieldOn)
    {
        global $wpdb;
        $t_msg = SMP_Lite_DB::table('messages');
        $t_att = SMP_Lite_DB::table('attachments');
        $uidStr = (string)$uid;

        $msgNo = @imap_msgno($mbox, (int)$uid);
        if ($msgNo <= 0) {
            return false;
        }
        $hdr = @imap_headerinfo($mbox, $msgNo);
        $rawHdr = (string)@imap_fetchheader($mbox, $msgNo);
        $auth = self::parse_auth_headers($rawHdr);

        $fromName = '';
        $fromEmail = '';
        if (!empty($hdr->from[0])) {
            $fo = $hdr->from[0];
            $fromName = isset($fo->personal) ? self::decode_mime($fo->personal) : '';
            $fromEmail = ($fo->mailbox ?? '') . '@' . ($fo->host ?? '');
        }
        $toEmail = isset($hdr->toaddress) ? self::decode_mime($hdr->toaddress) : $acc['email_address'];
        $subject = isset($hdr->subject) ? self::decode_mime($hdr->subject) : '(No Subject)';

        $dateInfo = self::parse_email_date_info($hdr, $rawHdr);
        $recLocal = $dateInfo['local_mysql'];

        $msgId = isset($hdr->message_id) ? trim((string)$hdr->message_id) : ('lite-' . $acc['id'] . '-' . $uidStr);
        $isSeen = (!empty($hdr->Unseen) || !empty($hdr->Recent)) ? 0 : 1;

        $struct = @imap_fetchstructure($mbox, $msgNo);
        $parsed = self::extract_parts($mbox, $msgNo, $struct);
        $bodyHtml = $parsed['html'];
        $bodyPlain = $parsed['plain'];
        $hasTracker = 0;
        if ($shieldOn && $bodyHtml !== '') {
            $sh = self::strip_tracking_pixels($bodyHtml);
            $bodyHtml = $sh['html'];
            $hasTracker = $sh['found'] > 0 ? 1 : 0;
        }
        $snipSrc = trim($bodyPlain) !== '' ? $bodyPlain : wp_strip_all_tags($bodyHtml);
        $snipSrc = html_entity_decode((string)$snipSrc, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $snippet = self::substr_utf8(trim(preg_replace('/\s+/u', ' ', $snipSrc)), 0, 220);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->insert($t_msg, [
            'account_id'      => (int)$acc['id'],
            'uid_imap'        => $uidStr,
            'message_id'      => $msgId,
            'folder'          => 'inbox',
            'from_name'       => self::substr_utf8($fromName, 0, 180),
            'from_email'      => sanitize_email($fromEmail),
            'to_email'        => sanitize_text_field($toEmail),
            'subject'         => $subject,
            'snippet'         => $snippet,
            'body_plain'      => $bodyPlain,
            'body_html'       => $bodyHtml,
            'headers_raw'     => $rawHdr,
            'spf_status'      => $auth['spf'],
            'dkim_status'     => $auth['dkim'],
            'dmarc_status'    => $auth['dmarc'],
            'has_tracker'     => $hasTracker,
            'is_seen'         => $isSeen,
            'has_attachments' => !empty($parsed['attachments']) ? 1 : 0,
            'received_at'     => $recLocal,
            'created_at'      => current_time('mysql'),
        ]);
        $insertedId = (int)$wpdb->insert_id;

        if ($insertedId > 0 && !empty($parsed['attachments'])) {
            foreach ($parsed['attachments'] as $att) {
                $path = (string)($att['storage_path'] ?? '');
                $size = (int)($att['file_size'] ?? 0);
                if ($path === '' || !is_file($path) || $size > self::MAX_ATTACHMENT_BYTES) {
                    if ($path !== '' && is_file($path)) {
                        wp_delete_file($path);
                    }
                    continue;
                }
                $safeName = sanitize_file_name($att['filename'] ?: ('attachment-' . time()));
                if ($safeName === '' || $safeName === '.' || $safeName === '..') {
                    $safeName = 'attachment-' . time() . '.bin';
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
                $wpdb->insert($t_att, [
                    'message_id'   => $insertedId,
                    'filename'     => $safeName,
                    'mime_type'    => sanitize_mime_type($att['mime'] ?: 'application/octet-stream'),
                    'file_size'    => $size,
                    'storage_path' => $path,
                    'created_at'   => current_time('mysql'),
                ]);
            }
        } elseif ($insertedId <= 0 && !empty($parsed['attachments'])) {
            // Clean up any streamed attachment files if the message insert failed.
            foreach ($parsed['attachments'] as $att) {
                if (!empty($att['storage_path']) && is_file($att['storage_path'])) {
                    wp_delete_file($att['storage_path']);
                }
            }
        }

        return $insertedId > 0;
    }

    public static function sync_account($accountId, $limit = 30)
    {
        $accountId = absint($accountId);
        $lockKey   = 'smp_lite_sync_lock_' . $accountId;
        if ($accountId <= 0) {
            return ['ok' => false, 'message' => 'Invalid account ID.'];
        }
        if (get_transient($lockKey)) {
            return [
                'ok'        => true,
                'skipped'   => true,
                'new_count' => 0,
                'message'   => 'Sync is already running for this mailbox.',
            ];
        }
        set_transient($lockKey, time(), 120);

        try {
            return self::sync_account_locked($accountId, $limit);
        } finally {
            delete_transient($lockKey);
        }
    }

    private static function sync_account_locked($accountId, $limit = 30)
    {
        global $wpdb;
        $t_acc = SMP_Lite_DB::table('accounts');
        $t_msg = SMP_Lite_DB::table('messages');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $acc = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', $t_acc, (int)$accountId), ARRAY_A);
        if (!$acc) {
            return ['ok' => false, 'message' => 'Account not found.'];
        }
        if (!function_exists('imap_open')) {
            $err = 'PHP IMAP extension is not installed on this server.';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update($t_acc, ['last_error' => $err], ['id' => $acc['id']]);
            return ['ok' => false, 'message' => $err];
        }

        $vHost = self::validate_mail_host($acc['imap_host'] ?? '', (int)($acc['imap_port'] ?? 993));
        if (!$vHost['ok']) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update($t_acc, ['last_error' => $vHost['message']], ['id' => $acc['id']]);
            return ['ok' => false, 'message' => $vHost['message']];
        }
        $pass = SMP_Lite_DB::decrypt_secret($acc['password_enc']);
        $enc  = strtolower((string)$acc['imap_encryption']);
        $flags = self::build_imap_flags($enc, isset($vHost['host']) ? $vHost['host'] : ($host ?? ''));
        $mboxStr = '{' . $vHost['host'] . ':' . $vHost['port'] . $flags . '}INBOX';

        $mbox = @imap_open($mboxStr, trim($acc['username'] ?: $acc['email_address']), $pass, 0, 1);
        if (!$mbox) {
            $err = (string)(imap_last_error() ?: 'Could not open IMAP mailbox.');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update($t_acc, ['last_error' => $err, 'last_sync_at' => current_time('mysql')], ['id' => $acc['id']]);
            return ['ok' => false, 'message' => $err];
        }

        $uids = @imap_search($mbox, 'ALL', SE_UID);
        $newCount = 0;
        $totalRemote = is_array($uids) ? count($uids) : 0;
        if (is_array($uids) && !empty($uids)) {
            rsort($uids);
            $uids = array_slice($uids, 0, max(1, (int)$limit));
            $shieldOn = get_option('smp_lite_privacy_shield', '1') === '1';

            foreach ($uids as $uid) {
                $uidStr = (string)$uid;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $exists = $wpdb->get_var($wpdb->prepare(
                    'SELECT id FROM %i WHERE account_id = %d AND uid_imap = %s LIMIT 1',
                    $t_msg,
                    (int)$acc['id'],
                    $uidStr
                ));
                if ($exists) {
                    continue;
                }
                if (self::ingest_imap_uid($mbox, $acc, $uid, $shieldOn)) {
                    $newCount++;
                }
            }
        }

        @imap_close($mbox);
        if (function_exists('imap_errors')) { @imap_errors(); }
        if (function_exists('imap_alerts')) { @imap_alerts(); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update($t_acc, ['last_sync_at' => current_time('mysql'), 'last_error' => ''], ['id' => $acc['id']]);
        return [
            'ok'           => true,
            'new_count'    => $newCount,
            'total_remote' => $totalRemote,
            'message'      => sprintf('Synced %d new email(s).', $newCount),
        ];
    }

    /**
     * Server-safe progressive micro-batch backfill ("Load All") for Veltn Mail.
     * Fetches up to $batchSize missing older emails within $timeBudget seconds without blocking the server.
     */
    public static function backfill_account($accountId, $batchSize = 15, $timeBudget = 10)
    {
        global $wpdb;
        $t_acc = SMP_Lite_DB::table('accounts');
        $t_msg = SMP_Lite_DB::table('messages');

        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }

        $batchSize  = max(5, min(30, (int)$batchSize));
        $timeBudget = max(4, min(15, (int)$timeBudget));
        $startedAt  = microtime(true);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $acc = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', $t_acc, (int)$accountId), ARRAY_A);
        if (!$acc) {
            return ['ok' => false, 'message' => 'Account not found.'];
        }
        if (!function_exists('imap_open')) {
            return ['ok' => false, 'message' => 'PHP IMAP extension is not installed on this server.'];
        }

        $vHost = self::validate_mail_host($acc['imap_host'] ?? '', (int)($acc['imap_port'] ?? 993));
        if (!$vHost['ok']) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update($t_acc, ['last_error' => $vHost['message']], ['id' => $acc['id']]);
            return ['ok' => false, 'message' => $vHost['message']];
        }
        $pass = SMP_Lite_DB::decrypt_secret($acc['password_enc']);
        $enc  = strtolower((string)$acc['imap_encryption']);
        $flags = self::build_imap_flags($enc, isset($vHost['host']) ? $vHost['host'] : ($host ?? ''));
        $mboxStr = '{' . $vHost['host'] . ':' . $vHost['port'] . $flags . '}INBOX';

        $mbox = @imap_open($mboxStr, trim($acc['username'] ?: $acc['email_address']), $pass, OP_READONLY, 1);
        if (!$mbox) {
            $err = (string)(imap_last_error() ?: 'Could not open IMAP mailbox.');
            return ['ok' => false, 'message' => $err];
        }

        $uids = @imap_search($mbox, 'ALL', SE_UID);
        if (!is_array($uids) || empty($uids)) {
            @imap_close($mbox);
            return [
                'ok'           => true,
                'new_count'    => 0,
                'total_remote' => 0,
                'synced_total' => 0,
                'remaining'    => 0,
                'done'         => true,
                'elapsed_ms'   => (int)round((microtime(true) - $startedAt) * 1000),
            ];
        }

        rsort($uids);
        $totalRemote = count($uids);

        // Fetch existing UIDs in one lightweight query
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $existingRaw = $wpdb->get_col($wpdb->prepare(
            "SELECT uid_imap FROM %i WHERE account_id = %d AND uid_imap != ''",
            $t_msg,
            (int)$acc['id']
        ));
        $existingMap = array_fill_keys(array_map('strval', (array)$existingRaw), true);

        $missingUids = [];
        foreach ($uids as $u) {
            if (!isset($existingMap[(string)$u])) {
                $missingUids[] = $u;
            }
        }

        $missingBefore = count($missingUids);
        $newCount = 0;
        $shieldOn = get_option('smp_lite_privacy_shield', '1') === '1';

        foreach ($missingUids as $u) {
            if ($newCount >= $batchSize) {
                break;
            }
            if ((microtime(true) - $startedAt) >= $timeBudget) {
                break;
            }
            if (self::ingest_imap_uid($mbox, $acc, $u, $shieldOn)) {
                $newCount++;
            }
        }

        @imap_close($mbox);
        if (function_exists('imap_errors')) { @imap_errors(); }
        if (function_exists('imap_alerts')) { @imap_alerts(); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update($t_acc, ['last_sync_at' => current_time('mysql'), 'last_error' => ''], ['id' => $acc['id']]);

        $remaining = max(0, $missingBefore - $newCount);
        $syncedTotal = max(0, $totalRemote - $remaining);

        return [
            'ok'           => true,
            'new_count'    => $newCount,
            'total_remote' => $totalRemote,
            'synced_total' => $syncedTotal,
            'remaining'    => $remaining,
            'done'         => ($remaining <= 0),
            'elapsed_ms'   => (int)round((microtime(true) - $startedAt) * 1000),
        ];
    }

    private static function decode_mime($str)
    {
        if (!function_exists('imap_mime_header_decode')) {
            return (string)$str;
        }
        $elements = @imap_mime_header_decode((string)$str);
        if (!is_array($elements)) {
            return (string)$str;
        }
        $out = '';
        foreach ($elements as $el) {
            $txt = (string)($el->text ?? '');
            $cs  = strtolower((string)($el->charset ?? 'utf-8'));
            if ($cs !== 'default' && $cs !== 'utf-8' && function_exists('mb_convert_encoding')) {
                $conv = @mb_convert_encoding($txt, 'UTF-8', $cs);
                if ($conv !== false) {
                    $txt = $conv;
                }
            }
            $out .= $txt;
        }
        return trim($out);
    }

    private static function decode_body($data, $encoding)
    {
        switch ((int)$encoding) {
            case 3:
                return base64_decode((string)$data);
            case 4:
                return quoted_printable_decode((string)$data);
            default:
                return (string)$data;
        }
    }

    /**
     * Estimate decoded byte size from IMAP BODYSTRUCTURE metadata BEFORE fetching the part.
     *
     * @param object $part IMAP BODYSTRUCTURE part object.
     * @return int Estimated decoded size in bytes (0 if server omitted byte count).
     */
    private static function estimate_part_decoded_bytes($part)
    {
        $rawBytes = isset($part->bytes) ? (int)$part->bytes : 0;
        if ($rawBytes <= 0) {
            return 0;
        }
        $encoding = isset($part->encoding) ? (int)$part->encoding : 0;
        if ($encoding === 3) {
            // Base64 expands 3 bytes into 4 chars (+ CRLF line breaks).
            return (int) floor($rawBytes * 0.75);
        }
        return $rawBytes;
    }

    /**
     * Stream an IMAP attachment part directly to an opaque .bin file on disk in 64 KB chunks,
     * enforcing both per-attachment and per-email total decoded byte limits without buffering
     * the entire decoded attachment in PHP memory.
     *
     * @param resource $mbox            Open IMAP stream.
     * @param int      $msgNo           IMAP message sequence number.
     * @param string   $partNum         MIME part number (e.g. "2" or "1.2").
     * @param int      $encoding        IMAP encoding constant (3 = base64, 4 = quoted-printable).
     * @param int      $maxSingleBytes  Hard byte limit for this attachment.
     * @param int      $remainingBytes  Remaining byte budget for the current email.
     * @return array{ok:bool, path:string, size:int, error:string}
     */
    private static function stream_decode_part_to_file($mbox, $msgNo, $partNum, $encoding, $maxSingleBytes, $remainingBytes)
    {
        $attDir   = SMP_Lite_DB::get_upload_dir();
        $randHex  = bin2hex(random_bytes(8));
        $tmpRaw   = trailingslashit($attDir) . 'tmp-raw-' . $randHex . '.tmp';
        $destPath = trailingslashit($attDir) . 'att-' . time() . '-' . $randHex . '.bin';
        $hardCap  = min((int)$maxSingleBytes, (int)$remainingBytes);

        if ($hardCap <= 0) {
            return ['ok' => false, 'path' => '', 'size' => 0, 'error' => 'Email attachment total size limit exceeded.'];
        }

        // Step 1: Require disk-backed streaming via imap_savebody().
        // Never fall back to imap_fetchbody() for attachments to prevent PHP memory exhaustion.
        if (!function_exists('imap_savebody')) {
            return [
                'ok'    => false,
                'path'  => '',
                'size'  => 0,
                'error' => 'Server PHP IMAP extension does not support streaming imap_savebody(); attachment skipped to protect memory.',
            ];
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $rawWriteFp = @fopen($tmpRaw, 'wb');
        if (!$rawWriteFp) {
            return ['ok' => false, 'path' => '', 'size' => 0, 'error' => 'Could not create temporary file for streaming attachment.'];
        }
        $saved = (bool) @imap_savebody($mbox, $rawWriteFp, $msgNo, $partNum);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($rawWriteFp);

        if (!$saved) {
            if (is_file($tmpRaw)) {
                wp_delete_file($tmpRaw);
            }
            return ['ok' => false, 'path' => '', 'size' => 0, 'error' => 'Streaming attachment download failed; skipped safely without buffering in RAM.'];
        }

        // Step 2: Check raw temp file size before decoding (fast abort for servers that omitted BODYSTRUCTURE bytes).
        $rawSize = @filesize($tmpRaw);
        $rawCeiling = ($encoding === 3) ? (int) ceil($hardCap * 1.45) : (int) ceil($hardCap * 1.15);
        if ($rawSize === false || $rawSize > $rawCeiling) {
            wp_delete_file($tmpRaw);
            return ['ok' => false, 'path' => '', 'size' => 0, 'error' => 'Attachment exceeds maximum allowed size before decoding.'];
        }

        // Step 3: Stream-decode in 64 KB chunks from $tmpRaw into $destPath with strict decoded byte cap.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $inFp = @fopen($tmpRaw, 'rb');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $outFp = @fopen($destPath, 'wb');
        if (!$inFp || !$outFp) {
            if ($inFp) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($inFp);
            }
            if ($outFp) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($outFp);
            }
            if (is_file($tmpRaw)) {
                wp_delete_file($tmpRaw);
            }
            if (is_file($destPath)) {
                wp_delete_file($destPath);
            }
            return ['ok' => false, 'path' => '', 'size' => 0, 'error' => 'Could not open attachment stream files.'];
        }

        $totalWritten = 0;
        $exceeded     = false;
        $carry        = '';

        try {
            while (!feof($inFp)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
                $chunk = fread($inFp, self::STREAM_CHUNK_BYTES);
                if ($chunk === false || $chunk === '') {
                    break;
                }

                if ($encoding === 3) {
                    // Strip whitespace and preserve 4-character Base64 quantum across chunks.
                    $clean = $carry . preg_replace('/[^A-Za-z0-9+\/=]/', '', $chunk);
                    $rem   = strlen($clean) % 4;
                    $carry = $rem > 0 ? substr($clean, -$rem) : '';
                    $toDec = $rem > 0 ? substr($clean, 0, -$rem) : $clean;
                    $decoded = $toDec !== '' ? base64_decode($toDec, false) : '';
                } elseif ($encoding === 4) {
                    // Preserve trailing soft line break or incomplete =XX hex escape across chunks.
                    $buf = $carry . $chunk;
                    $carry = '';
                    $len = strlen($buf);
                    if ($len >= 1 && $buf[$len - 1] === '=') {
                        $carry = '=';
                        $buf   = substr($buf, 0, -1);
                    } elseif ($len >= 2 && $buf[$len - 2] === '=') {
                        $carry = substr($buf, -2);
                        $buf   = substr($buf, 0, -2);
                    }
                    $decoded = quoted_printable_decode($buf);
                } else {
                    $decoded = $chunk;
                }

                if (!is_string($decoded)) {
                    $decoded = '';
                }

                $dLen = strlen($decoded);
                if ($dLen > 0) {
                    if (($totalWritten + $dLen) > $hardCap) {
                        $exceeded = true;
                        break;
                    }
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                    $w = fwrite($outFp, $decoded);
                    if ($w === false) {
                        $exceeded = true;
                        break;
                    }
                    $totalWritten += $w;
                }
            }

            // Flush any remaining carry bytes after EOF.
            if (!$exceeded && $carry !== '') {
                $tail = ($encoding === 3) ? base64_decode($carry, false) : (($encoding === 4) ? quoted_printable_decode($carry) : $carry);
                if (is_string($tail) && $tail !== '') {
                    if (($totalWritten + strlen($tail)) > $hardCap) {
                        $exceeded = true;
                    } else {
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                        $w = fwrite($outFp, $tail);
                        if ($w === false) {
                            $exceeded = true;
                        } else {
                            $totalWritten += $w;
                        }
                    }
                }
            }
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($inFp);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($outFp);
            if (is_file($tmpRaw)) {
                wp_delete_file($tmpRaw);
            }
        }

        if ($exceeded) {
            if (is_file($destPath)) {
                wp_delete_file($destPath);
            }
            return ['ok' => false, 'path' => '', 'size' => 0, 'error' => 'Attachment exceeded maximum decoded size limit during streaming.'];
        }

        return ['ok' => true, 'path' => $destPath, 'size' => $totalWritten, 'error' => ''];
    }

    private static function extract_parts($mbox, $msgNo, $struct)
    {
        $res = ['plain' => '', 'html' => '', 'attachments' => [], 'skipped_attachments' => []];
        if (!$struct) {
            return $res;
        }
        if (empty($struct->parts)) {
            $estBytes = self::estimate_part_decoded_bytes($struct);
            if ($estBytes > self::MAX_BODY_PART_BYTES) {
                self::log_attachment_notice('Skipped oversized single-part message body (' . $estBytes . ' bytes).');
                return $res;
            }
            $body = self::decode_body(@imap_body($mbox, $msgNo), $struct->encoding ?? 0);
            $sub  = strtoupper((string)($struct->subtype ?? 'PLAIN'));
            if ($sub === 'HTML') {
                $res['html'] = $body;
            } else {
                $res['plain'] = $body;
            }
            return $res;
        }

        $totalAttBytes = 0;

        $walk = function ($parts, $prefix = '') use (&$walk, &$res, &$totalAttBytes, $mbox, $msgNo) {
            foreach ($parts as $idx => $part) {
                $partNum = $prefix === '' ? (string)($idx + 1) : ($prefix . '.' . ($idx + 1));
                if (!empty($part->parts)) {
                    $walk($part->parts, $partNum);
                    continue;
                }

                $filename = '';
                if (!empty($part->ifdparameters)) {
                    foreach ((array)$part->dparameters as $dp) {
                        if (strtolower((string)$dp->attribute) === 'filename') {
                            $filename = self::decode_mime($dp->value);
                        }
                    }
                }
                if ($filename === '' && !empty($part->ifparameters)) {
                    foreach ((array)$part->parameters as $pp) {
                        if (strtolower((string)$pp->attribute) === 'name') {
                            $filename = self::decode_mime($pp->value);
                        }
                    }
                }

                $isDispositionAtt = !empty($part->ifdisposition) && strtolower((string)$part->disposition) === 'attachment';
                $isAttachment     = ($filename !== '' || $isDispositionAtt);
                $encoding         = isset($part->encoding) ? (int)$part->encoding : 0;
                $estimatedBytes   = self::estimate_part_decoded_bytes($part);

                if ($isAttachment) {
                    $attName = $filename !== '' ? $filename : ('attachment-' . $partNum . '.bin');

                    // Pre-fetch size validation (both raw encoded and estimated decoded bytes) BEFORE calling imap_savebody().
                    $rawDeclaredBytes = isset($part->bytes) ? (int)$part->bytes : 0;
                    $rawMaxCeiling    = ($encoding === 3)
                        ? (int) ceil(self::MAX_ATTACHMENT_BYTES * 1.45)
                        : (int) ceil(self::MAX_ATTACHMENT_BYTES * 1.15);
                    if ($estimatedBytes > self::MAX_ATTACHMENT_BYTES || $rawDeclaredBytes > $rawMaxCeiling) {
                        $reason = sprintf('Skipped attachment "%s": estimated size (%d bytes) exceeds 25 MB limit.', sanitize_file_name($attName), $estimatedBytes);
                        $res['skipped_attachments'][] = $reason;
                        self::log_attachment_notice($reason);
                        continue;
                    }

                    $remainingBudget = self::MAX_EMAIL_ATTACHMENTS_BYTES - $totalAttBytes;
                    if ($remainingBudget <= 0 || ($estimatedBytes > 0 && $estimatedBytes > $remainingBudget)) {
                        $reason = sprintf('Skipped attachment "%s": total email attachments would exceed 50 MB limit.', sanitize_file_name($attName));
                        $res['skipped_attachments'][] = $reason;
                        self::log_attachment_notice($reason);
                        continue;
                    }

                    $streamed = self::stream_decode_part_to_file(
                        $mbox,
                        $msgNo,
                        $partNum,
                        $encoding,
                        self::MAX_ATTACHMENT_BYTES,
                        $remainingBudget
                    );

                    if (!$streamed['ok']) {
                        $reason = sprintf('Skipped attachment "%s": %s', sanitize_file_name($attName), $streamed['error']);
                        $res['skipped_attachments'][] = $reason;
                        self::log_attachment_notice($reason);
                        continue;
                    }

                    $totalAttBytes += (int)$streamed['size'];
                    $mimePrimary = 'application';
                    if (isset($part->type)) {
                        $mimeMap = [0 => 'text', 1 => 'multipart', 2 => 'message', 3 => 'application', 4 => 'audio', 5 => 'image', 6 => 'video'];
                        $mimePrimary = $mimeMap[(int)$part->type] ?? 'application';
                    }

                    $res['attachments'][] = [
                        'filename'     => $attName,
                        'mime'         => strtolower($mimePrimary . '/' . ($part->subtype ?? 'octet-stream')),
                        'file_size'    => (int)$streamed['size'],
                        'storage_path' => $streamed['path'],
                    ];
                    continue;
                }

                // Inline text/HTML body parts: guard against oversized parts before fetching.
                $sub = strtoupper((string)($part->subtype ?? ''));
                if (isset($part->type) && (int)$part->type === 0 && ($sub === 'HTML' || $sub === 'PLAIN')) {
                    if ($sub === 'HTML' && $res['html'] !== '') {
                        continue;
                    }
                    if ($sub === 'PLAIN' && $res['plain'] !== '') {
                        continue;
                    }
                    if ($estimatedBytes > self::MAX_BODY_PART_BYTES) {
                        self::log_attachment_notice('Skipped oversized inline ' . $sub . ' part (' . $estimatedBytes . ' bytes).');
                        continue;
                    }
                    $raw  = @imap_fetchbody($mbox, $msgNo, $partNum);
                    $data = self::decode_body($raw, $encoding);
                    unset($raw);
                    if ($sub === 'HTML') {
                        $res['html'] = $data;
                    } else {
                        $res['plain'] = $data;
                    }
                }
            }
        };
        $walk($struct->parts);
        return $res;
    }

    public static function send_email(array $acc, $to, $subject, $bodyHtml, $cc = '', $bcc = '')
    {
        self::$last_send_error = '';
        $toList    = self::parse_recipient_list($to);
        $subject   = self::sanitize_header_line($subject);
        $fromEmail = sanitize_email($acc['email_address'] ?? '');
        $fromName  = self::sanitize_header_line($acc['name'] ?? get_bloginfo('name'));
        if (empty($toList)) {
            self::$last_send_error = 'Please enter at least one valid recipient email address.';
            return false;
        }
        $toClean = implode(', ', $toList);

        $ccList  = self::parse_recipient_list($cc);
        $bccList = self::parse_recipient_list($bcc);
        $ccClean = implode(', ', $ccList);

        $sig = !empty($acc['signature_html']) ? ('<br><div class="smp-sig">' . wp_kses_post($acc['signature_html']) . '</div>') : '';
        $fullHtml = wp_kses_post($bodyHtml) . $sig;

        $smtpHost = trim((string)($acc['smtp_host'] ?? ''));
        $smtpPort = (int)($acc['smtp_port'] ?: 587);
        if ($smtpHost !== '') {
            $vSmtp = self::validate_mail_host($smtpHost, $smtpPort);
            if (!$vSmtp['ok']) {
                return false;
            }
            $smtpHost = $vSmtp['host'];
            $smtpPort = $vSmtp['port'];
        }

        $pass = SMP_Lite_DB::decrypt_secret($acc['password_enc'] ?? '');
        $smtpHook = function ($phpmailer) use ($acc, $pass, $fromEmail, $fromName, $smtpHost, $smtpPort) {
            if ($smtpHost !== '' && $pass !== '') {
                $phpmailer->isSMTP();
                $phpmailer->Host       = $smtpHost;
                $phpmailer->SMTPAuth   = true;
                $phpmailer->Port       = $smtpPort;
                $phpmailer->Username   = trim((string)($acc['username'] ?: $fromEmail));
                $phpmailer->Password   = $pass;
                $enc = strtolower((string)($acc['smtp_encryption'] ?? 'tls'));
                if ($enc === 'ssl') {
                    $phpmailer->SMTPSecure = 'ssl';
                } elseif ($enc === 'tls') {
                    $phpmailer->SMTPSecure = 'tls';
                } else {
                    $phpmailer->SMTPSecure = '';
                }
            }
            if ($fromEmail !== '') {
                $phpmailer->setFrom($fromEmail, $fromName, false);
            }
        };

        $headers = ['Content-Type: text/html; charset=UTF-8'];
        foreach ($ccList as $ccAddr) {
            $headers[] = 'Cc: ' . $ccAddr;
        }
        foreach ($bccList as $bccAddr) {
            $headers[] = 'Bcc: ' . $bccAddr;
        }
        $mailErr = '';
        $failHook = function ($wpError) use (&$mailErr) {
            if (is_wp_error($wpError)) {
                $mailErr = sanitize_text_field((string)$wpError->get_error_message());
            }
        };
        add_action('phpmailer_init', $smtpHook);
        add_action('wp_mail_failed', $failHook);
        $sent = wp_mail($toList, $subject, $fullHtml, $headers);
        remove_action('phpmailer_init', $smtpHook);
        remove_action('wp_mail_failed', $failHook);
        if (!$sent && $mailErr !== '') {
            self::$last_send_error = $mailErr;
        }

        if ($sent) {
            global $wpdb;
            $plainOut = html_entity_decode(wp_strip_all_tags($fullHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->insert(SMP_Lite_DB::table('messages'), [
                'account_id'  => (int)$acc['id'],
                'message_id'  => '<lite-sent-' . time() . '-' . wp_rand(1000, 9999) . '@' . wp_parse_url(home_url(), PHP_URL_HOST) . '>',
                'folder'      => 'sent',
                'from_name'   => $fromName,
                'from_email'  => $fromEmail,
                'to_email'    => sanitize_text_field($toClean),
                'cc_email'    => sanitize_text_field($ccClean),
                'subject'     => sanitize_text_field($subject),
                'snippet'     => self::substr_utf8(trim(preg_replace('/\s+/u', ' ', $plainOut)), 0, 220),
                'body_plain'  => $plainOut,
                'body_html'   => $fullHtml,
                'is_seen'     => 1,
                'is_outgoing' => 1,
                'received_at' => current_time('mysql'),
                'created_at'  => current_time('mysql'),
            ]);
        }
        return $sent;
    }
}
