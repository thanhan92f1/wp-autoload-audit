#!/usr/bin/env bash
#
# Installs WP-CLI (if missing) and a throwaway WordPress site for the
# integration tests. Used by CI; expects a MySQL server reachable with the
# credentials below.
#
# Usage: install-wp.sh <path> [<wordpress-version>]

set -euo pipefail

WP_PATH="${1:?Usage: install-wp.sh <path> [<version>]}"
WP_VERSION="${2:-latest}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_NAME="${DB_NAME:-wordpress}"
DB_USER="${DB_USER:-root}"
DB_PASS="${DB_PASS:-root}"

if ! command -v wp >/dev/null 2>&1; then
    curl -fsSL --retry 5 --retry-all-errors --retry-delay 5 -o /tmp/wp-cli.phar \
        https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
    chmod +x /tmp/wp-cli.phar
    sudo mv /tmp/wp-cli.phar /usr/local/bin/wp
fi
wp --info

wp core download --path="$WP_PATH" --version="$WP_VERSION" --force
wp config create --path="$WP_PATH" --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="$DB_PASS" \
    --dbhost="$DB_HOST" --skip-check --force
wp core install --path="$WP_PATH" --url=http://example.com --title="Autoload audit test" \
    --admin_user=admin --admin_password="$(openssl rand -hex 16)" --admin_email=admin@example.com --skip-email
echo "Installed WordPress $(wp core version --path="$WP_PATH") in $WP_PATH"
