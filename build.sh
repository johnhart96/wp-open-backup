#!/usr/bin/env bash
# Build an installable WordPress plugin zip: dist/wp-open-backup-<version>.zip
# Upload it via Plugins → Add New → Upload Plugin.
set -euo pipefail
cd "$(dirname "$0")"

SLUG="wp-open-backup"
VERSION=$(grep -m1 -E '^\s*\*\s*Version:' "$SLUG.php" | sed -E 's/.*Version:\s*//' | tr -d '[:space:]')
[ -n "$VERSION" ] || { echo "Could not read version from $SLUG.php" >&2; exit 1; }

# Keep the readme/stable tag and the PHP constant in step with the header.
grep -q "define( 'WPOB_VERSION', '$VERSION' )" "$SLUG.php" || { echo "WPOB_VERSION constant does not match header version $VERSION" >&2; exit 1; }
grep -q "^Stable tag: $VERSION" readme.txt || echo "warning: readme.txt Stable tag is not $VERSION" >&2

# Syntax-check PHP if a local php exists.
if command -v php >/dev/null 2>&1; then
	while IFS= read -r f; do php -l "$f" >/dev/null; done < <(find . -name '*.php' -not -path './dist/*' -not -path './.git/*')
fi

STAGE=$(mktemp -d)
trap 'rm -rf "$STAGE"' EXIT
mkdir -p "$STAGE/$SLUG" dist

# Only runtime files ship; dev files stay out.
rsync -a --delete \
	--exclude '.git' --exclude '.gitignore' --exclude '.DS_Store' \
	--exclude 'dist' --exclude 'build.sh' --exclude 'node_modules' \
	--exclude '*.zip' --exclude '*.log' \
	./ "$STAGE/$SLUG/"

OUT="dist/$SLUG-$VERSION.zip"
rm -f "$OUT"
( cd "$STAGE" && zip -qr -X "$OLDPWD/$OUT" "$SLUG" )

echo "Built $OUT ($(du -h "$OUT" | cut -f1))"
unzip -l "$OUT" | tail -1
