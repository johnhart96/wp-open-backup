# Contributing

Thanks for helping! WP Open Backup is, and will stay, **free software: no ads, upsells, paid tiers or telemetry**.
Contributions that add any of those will not be merged.

## Good first contributions
- Test a storage provider with a real account and report or fix problems (the cloud drivers have had limited live testing)
- New storage drivers: extend `WPOB_Storage` (see `includes/storage/`)
- Translations, documentation, bug reports with logs

## Development
```
git clone https://github.com/johnhart96/wp-open-backup
./build.sh                       # builds dist/wp-open-backup-<version>.zip
```
Run the checks used in CI (WordPress coding standards for security/DB/i18n):
```
composer global config --no-plugins allow-plugins.dealerdirect/phpcodesniffer-composer-installer true
composer global require wp-coding-standards/wpcs dealerdirect/phpcodesniffer-composer-installer
phpcs
```
A throwaway WordPress with Docker is the easiest way to test (mariadb + `wordpress:php-apache`, copy the plugin into `wp-content/plugins`).

## Guidelines
- Escape output, verify nonces and capabilities, prepare SQL; keep credentials out of logs
- Keep the engine resumable: every step must be safe to re-run after a crash
- Prefer small PRs with a note on how you tested
