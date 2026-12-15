# WP Open Backup

> ### Free. Open source. No catches.
> No paid version, no "Pro" upsell, no locked features, no ads, no banners, no nag notices, no telemetry, no account.
> Every feature works for everyone, and contributions that change that won't be merged.

Open-source backup, restore and migration plugin for WordPress (GPL-2.0-or-later).
A Duplicator-style feature set with cloud destinations built in:

**OneDrive · Google Drive · Dropbox · SharePoint · Nextcloud · FTP/FTPS**

## Features

- Full-site, database-only or files-only backups as a single `.zip`
- Runs in short resumable steps (progress bar in the admin; survives timeouts and closed tabs via WP-Cron)
- Own streaming ZIP writer (ZIP64, append-only), so large sites don't hit ZipArchive's rewrite cost
- One-click **restore** from the admin (files and/or database, URL/prefix fix-ups)
- **Migration installer** (`installer.php`): extract + import + URL rewrite on a fresh server, no WordPress needed
- Serialization-safe search & replace (never `unserialize()`s your data)
- Schedules (hourly → monthly), retention locally and per cloud, delete-local-after-upload
- Exclude paths/extensions/tables, max file size, compression level
- Email notifications, activity log
- Browse / download / delete backups directly on each cloud storage
- Credentials encrypted at rest; backups live in a randomly-named, access-denied folder

## Install

Copy this folder to `wp-content/plugins/wp-open-backup` and activate. Requires WordPress 5.9+, PHP 7.4+;
`ZipArchive` is needed for restore/installer, the PHP `ftp` extension for FTP.

## Setting up storage

OAuth services need **your own app** (the plugin ships no secrets). Each card on *Open Backup → Storage* has
step-by-step instructions and shows the exact redirect URI
(`…/wp-admin/admin-post.php?action=wpob_oauth_callback`).

| Service | You need |
|---|---|
| Google Drive | Cloud Console OAuth client (Drive API, scope `drive.file`) |
| Dropbox | Dropbox app (files.content.read/write) |
| OneDrive | Entra app registration (`Files.ReadWrite`, `offline_access`) |
| SharePoint | Entra app (`Sites.ReadWrite.All`, `Files.ReadWrite.All`), site URL, optional library |
| Nextcloud | URL, username, **app password** (WebDAV; chunked uploads for big files) |
| FTP / FTPS | host, credentials, folder (FTPS strongly recommended) |

## Migrating to a new server

1. Create a **Full site** backup. Note its *Installer key*.
2. Download the archive and the **Installer** and upload both to the new server's web root.
3. Create an empty database, open `https://new-site/installer.php`, fill in the form.
4. Delete the installer and archive when prompted.

## Releasing

1. Bump the version in `wp-open-backup.php` (header **and** `WPOB_VERSION`) and `readme.txt` (Stable tag + changelog).
2. `git tag v1.0.1 && git push --tags`: the *Release* workflow builds the zip and attaches it to a GitHub release.
3. WordPress.org: after the plugin is approved, set repo variable `WPORG_DEPLOY=true` and secrets `SVN_USERNAME` / `SVN_PASSWORD`;
   publishing a GitHub release then deploys to the directory. Directory images (icon, banner, screenshots) go in `.wordpress-org/`.

## Layout

```
wp-open-backup.php      bootstrap + autoloader
includes/               engine (jobs, zip writer, db dump/import, search-replace, scheduler, admin, ajax)
includes/storage/       one class per destination (+ OAuth and Microsoft Graph bases)
installer/installer.php.txt standalone migration installer (served as installer.php on download; kept as .txt so it isn't web-executable inside the plugin)
admin/views, assets/    UI
```

Adding a destination: extend `WPOB_Storage` (implement `fields()`, resumable `upload()`, `list_files()`,
`delete()`, `download()`) and register it in `WPOB_Storage::get_instance()` / `ids()`.

## Known limitations

- Single-site only for restore across multisite/non-multisite mismatches (multisite backups are taken, restore needs the same mode).
- Content outside `ABSPATH` (e.g. relocated `wp-content`) is not archived.
- The installer runs in one request; very large sites on hosts with hard request limits may need a manual import.
- Restore replaces the users table, so you are logged out afterwards; `wp-config.php` and this plugin's own settings are preserved.
- Cloud providers could not be exercised against live accounts during development (see below).

## Testing status

Verified in a real WordPress 6.x + MariaDB container: full backup, restore (files + DB), the HTTP AJAX/token flow,
and migration with `installer.php` to another directory/URL/database (incl. serialized URL rewrite).
The ZIP writer is validated with `unzip -t` and ZipArchive, including resume and ZIP64 entries.
The six storage drivers are written against each provider's documented API but are **untested against live services**;
please report issues.
