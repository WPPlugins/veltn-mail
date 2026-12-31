=== Veltn Mail ===
Contributors: veltn
Tags: email, webmail, imap, smtp, inbox
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fast multi-account IMAP/SMTP email client inside WordPress with 13 languages, RTL support, Privacy Shield, dark mode, and SPF/DKIM/DMARC badges.

== Description ==

**Veltn Mail** brings a clean, fast, multi-account IMAP/SMTP inbox directly into your WordPress dashboard — designed for site owners and administrators who want to read, organize, and reply to business emails without leaving WordPress.

= Key Features (Free & Unlimited) =
* **Unlimited IMAP / SMTP Mailboxes**: Connect and manage as many Gmail, Outlook/Microsoft 365, Yahoo, Zoho, iCloud, or custom cPanel/Plesk mailboxes as you need. Enable, pause, edit, sync, filter, and send from each mailbox independently or view a unified inbox.
* **Smart Connection Wizard**: One-click server presets with live IMAP & SMTP connection testing before saving.
* **Privacy Shield**: Automatically strips hidden 1x1 tracking pixels from incoming HTML emails and renders messages inside a sandboxed iframe.
* **SPF / DKIM / DMARC Badges**: Instant visual authentication indicators on incoming emails.
* **Unlimited Categories & Quick-Reply Templates**: Organize emails with custom color-coded categories and reusable reply templates.
* **Memory-Safe Streaming Attachments**: Pre-checks attachment sizes via IMAP BODYSTRUCTURE and decodes attachments in 64 KB chunks directly to protected storage (25 MB per attachment, 50 MB total per email).
* **13 Languages & Full RTL Support**: Built-in support for English, Persian, Arabic, Spanish, French, German, Turkish, Russian, Chinese, Japanese, Portuguese, Italian, and Dutch.
* **Auto / Light / Dark Mode**: Matches your device theme automatically or switches manually with one click.
* **Zero Telemetry**: Connects directly from your WordPress server to your configured IMAP/SMTP servers. Credentials are encrypted locally using AES-256-GCM (with AES-256-CBC + HMAC fallback). No emails or credentials are ever sent to Veltn servers.

= Optional Commercial Editions (Separate Standalone Products) =
Organizations needing advanced team workflows can separately explore [Veltn Mail Pro & Enterprise](https://veltn.com/veltn-products/wordpress/veltn-mail/), which are independent commercial plugins offering OAuth 2.0 (Gmail/M365/Zoho/Yahoo), Multi-User Team Access & RBAC, AI Writing & Phishing Assistant, Standalone Webmail Portal with 2FA, Encrypted Cold Storage (Google Drive / S3), Scheduled Backups, and WooCommerce CRM integration. Veltn Mail Lite is fully functional on its own with no license keys, no artificial mailbox limits, and no trialware locks.

== Installation ==

1. Upload the `veltn-mail` folder to `/wp-content/plugins/`, or install directly through the WordPress Plugins screen.
2. Activate **Veltn Mail** through the **Plugins** screen in WordPress.
3. Open **Veltn Mail** in your WordPress admin sidebar, go to **Account**, pick a provider preset or enter your IMAP/SMTP details, click **Test Connection**, and save.
4. Add additional mailboxes anytime using **+ Add New Mailbox**.

== Frequently Asked Questions ==

= How many email accounts can I connect in Veltn Mail? =
As many IMAP/SMTP accounts as you need. There is no artificial mailbox limit in Veltn Mail.

= Are my emails or passwords sent to Veltn servers? =
No. Veltn Mail connects directly from your WordPress server to your own IMAP and SMTP servers. Passwords are encrypted locally in your WordPress database using AES-256-GCM (or AES-256-CBC + HMAC).

= What database tables does Veltn Mail create? =
Veltn Mail creates five tables prefixed with your WordPress table prefix: `veltn_mail_accounts`, `veltn_mail_messages`, `veltn_mail_attachments`, `veltn_mail_categories`, and `veltn_mail_templates`. Upgrading from earlier `smp_*` or `smartmailpro_*` tables is handled automatically before schema creation.

= Will my emails be preserved if I upgrade to Veltn Mail Pro or Enterprise later? =
Yes. Veltn Mail shares the same core table structure with Veltn Mail Pro and Enterprise. If Pro or Enterprise is activated, Veltn Mail Lite pauses automatically without deleting or overwriting your data.

= How do I delete all data upon uninstall? =
In **Veltn Mail → Settings**, enable **Delete all data on uninstall** before deleting the plugin. By default, your data is kept safe when you deactivate or uninstall.

== Screenshots ==

1. Unified multi-mailbox inbox with advanced search filters, 13-language switcher, and clean workspace navigation.
2. Multi-account IMAP/SMTP connection wizard with one-click provider presets, HTML signature, and live connection testing.
3. Dark Mode compose modal for sending emails directly from any connected mailbox.

== Changelog ==

= 1.0.0 =
* Initial release of Veltn Mail with unlimited multi-account IMAP/SMTP inbox, Privacy Shield, SPF/DKIM/DMARC authentication badges, unlimited categories and templates, memory-safe streaming attachment handling, validated legacy table migration, 13 languages, RTL support, and Dark Mode.

== Upgrade Notice ==

= 1.0.0 =
Initial WordPress.org release of Veltn Mail with unlimited IMAP/SMTP mailboxes and encrypted credential storage.
