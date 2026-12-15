=== WP Open Backup ===
Contributors: johnhart
Tags: backup, restore, migrate, cloud backup, scheduled backup
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

100% free, open-source backup, restore and migration. Back up to OneDrive, Google Drive, Dropbox, SharePoint, Nextcloud or FTP. No ads, no upsells.

== Description ==

**WP Open Backup is completely free. Every feature works for everyone.** There is no "Pro" version, no locked features, no upgrade banners, no ads, no nag notices, no account to create and no tracking. The code is GPL and lives on [GitHub](https://github.com/johnhart96/wp-open-backup), where contributions are welcome.

= What it does =

* **Full-site, database-only or files-only backups** as a single `.zip`.
* **Cloud storage built in:** OneDrive, Google Drive, Dropbox, SharePoint, Nextcloud (WebDAV) and FTP / FTPS. Large files upload in resumable chunks.
* **Scheduled backups:** hourly, twice daily, daily, weekly or monthly, with retention rules for this server and for each cloud.
* **One-click restore** of files and/or database from the dashboard.
* **Migration installer:** download `installer.php` with a backup and move your site to a new host or domain. No WordPress needed on the destination. URLs are rewritten safely, including inside serialized data.
* **Built for big sites:** work is split into short steps, so shared hosts with strict time limits are fine. Archives are streamed (ZIP64 supported), not held in memory.
* **Filters:** exclude folders, file types, large files or database tables.
* **Email notifications** and an activity log.
* **Browse, download and delete** backups on each cloud storage from the plugin.
* **Safe by design:** credentials are encrypted in the database, backups live in a randomly named folder that web requests cannot read, and restores never overwrite `wp-config.php` or the plugin's own settings.

= Free, forever, no strings =

* No premium tier or "upgrade to unlock" buttons
* No advertising or promotional banners in your dashboard
* No telemetry, analytics or phoning home. The plugin only contacts the storage services *you* configure.
* No registration, licence key or account

= Cloud services need your own app =

To keep the plugin free of any middleman, the plugin does not ship shared API keys. For Google Drive, Dropbox, OneDrive and SharePoint you register a (free) app with the provider and paste its ID and secret. Each storage card in the plugin contains step-by-step instructions and the exact redirect URI to use. Nextcloud and FTP only need a server address and login.

== External services ==

This plugin can send your backup archives to third-party storage services. **This happens only if you configure and use that storage; nothing is sent anywhere by default.** Data sent: the backup `.zip` files you create, plus the authentication needed to talk to the service (OAuth tokens, or the credentials you enter). Tokens and passwords are stored encrypted in your own database.

* **Google Drive** (Google LLC): uploads, lists and deletes backup files in a folder of your Drive via the Google Drive API. [Terms of Service](https://policies.google.com/terms), [Privacy Policy](https://policies.google.com/privacy).
* **Dropbox** (Dropbox, Inc.): uploads, lists and deletes backup files via the Dropbox API. [Terms](https://www.dropbox.com/terms), [Privacy Policy](https://www.dropbox.com/privacy).
* **OneDrive and SharePoint** (Microsoft Corporation): via the Microsoft Graph API and Microsoft identity platform (login.microsoftonline.com). [Services Agreement](https://www.microsoft.com/servicesagreement), [Privacy Statement](https://privacy.microsoft.com/privacystatement).
* **Nextcloud and FTP/FTPS:** connect only to the server address you enter. Their terms are those of whoever runs that server.

WP Open Backup is not affiliated with or endorsed by Google, Dropbox, Microsoft or Nextcloud. All product names are trademarks of their respective owners.

== Installation ==

1. Upload the plugin through **Plugins → Add New → Upload Plugin**, or install it from the plugin directory, then activate it.
2. Open **Open Backup** in the admin menu and click **Create backup now**.
3. (Optional) Open the **Storage** tab, set up a cloud destination and use **Test connection**.
4. (Optional) Open the **Schedule** tab to automate backups.

== Frequently Asked Questions ==

= Is it really free? Is there a paid version? =

Yes, it is really free, and there is no paid version. No feature is held back, nothing is "coming soon in Pro", and the plugin will never show ads or upgrade prompts.

= How do I move my site to a new server? =

Make a **Full site** backup. On the Backups tab download the archive and the **Installer**, upload both to the new server, create an empty database and open `installer.php` in your browser. It asks for the *installer key* shown beside the backup. Delete the installer and archive when it finishes.

= Where are backups stored? =

In `wp-content/wpob-backups-<random>/` on your server (protected from direct web access), plus any cloud storage you select.

= Will restoring log me out? =

Probably, because the database (including users) is replaced with the backup's. The plugin's own settings, `wp-config.php` and the plugin files are preserved.

= Do I need to create an app for Google Drive / Dropbox / OneDrive? =

Yes, a free developer app that only you control. This avoids shared keys and means no third party ever handles your tokens. The Storage tab walks you through it.

= Does it work on multisite? =

Backups work. Restores require that the backup and the target site are both multisite or both single-site.

= Is it production-ready? =

The backup, restore and installer engine has been tested end to end. The cloud storage drivers follow each provider's official API but have had limited real-world testing, so please test a restore before relying on any backup strategy, and report problems on GitHub.

= My host kills long requests. =

Lower **Seconds per request** under Settings → Performance.

== Changelog ==

= 1.0.0 =
* First public release.

== Upgrade Notice ==

= 1.0.0 =
First public release.
