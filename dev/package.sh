#!/usr/bin/env bash
# bash dev/package.sh [dossier de sortie] — PHP, Composer 2, zip et unzip.
set -euo pipefail

check_only=0
if [[ ${1:-} == --check-docs ]]; then
    check_only=1
    shift
fi
output=${1:-"$PWD"}
mkdir -p -- "$output"
output=$(cd -- "$output" && pwd -P)
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."

descriptor=core/modules/modMcpServer.class.php
version=$(sed -nE "s/^[[:space:]]*[$]this->version[[:space:]]*=[[:space:]]*['\"]([0-9.]+)['\"];.*$/\1/p" "$descriptor")
if [[ ! $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "Version de module invalide dans $descriptor" >&2
    exit 1
fi

archive="module_mcpserver-$version.zip"
stage=$(mktemp -d "$output/.mcp-release.XXXXXXXX")
trap 'rm -rf -- "$stage"' EXIT
module="$stage/mcpserver"

# Partir d’un répertoire vide et ne copier que les sources distribuées.
# Ne jamais reprendre le vendor local, les sessions, la démo ou les fichiers de configuration.
for file in LICENSE README.md CHANGELOG.md docs/{CONTRATS,DEMARRAGE,CLIENTS,OAUTH,CATALOGUE,QUALITE,API-24,AUDIT-MCP,RECETTE-1.7}.md docs/V1*.md composer.json composer.lock "$descriptor" admin/*.php lib/*.php \
    langs/*/mcp*.lang mcp/*.php mcp/Tools/*Tools.php mcp/OAuth/*.php oauth/*.php sql/llx_mcpserver*.sql; do
    if [[ ! -f $file || -L $file ]]; then
        echo "Source manquante ou lien symbolique refusé pour $file" >&2
        exit 1
    fi
    mkdir -p -- "$module/$(dirname -- "$file")"
    cp -- "$file" "$module/$file"
done

php dev/docs_test.php "$module" "$version"
if (( check_only )); then
    exit 0
fi
cd -- "$module"
unset COMPOSER COMPOSER_VENDOR_DIR COMPOSER_BIN_DIR
export COMPOSER_ROOT_VERSION="$version"
composer validate --strict --no-interaction --no-plugins
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress --no-plugins --no-scripts
composer check-platform-reqs --no-dev --no-plugins

php -r '
require "vendor/autoload.php";
if (Dolibarr\McpServer\Access::VERSION !== getenv("COMPOSER_ROOT_VERSION")
    || !class_exists(Mcp\Server\Server::class)
    || !class_exists(League\OAuth2\Server\AuthorizationServer::class)
    || Composer\InstalledVersions::isInstalled("phpstan/phpstan")) {
    throw new RuntimeException("Version ou dépendances du module incohérentes.");
}'

# Dolibarr déduit le nom du répertoire racine à partir du nom du ZIP.
cd -- "$stage"
zip -q -X -9 -r "$archive" mcpserver -x '*/.git/*' '*/.github/*'
unzip -tq "$archive"
mv -f -- "$archive" "$output/$archive"
printf '%s (%s octets)\n' "$output/$archive" "$(wc -c < "$output/$archive")"
