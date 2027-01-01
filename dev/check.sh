#!/usr/bin/env bash
# Vérifications reproductibles sans base de données ni identifiant Dolibarr.
set -euo pipefail
cd "$(dirname "$0")/.."
htdocs=${1:-${MCP_DEMO_HTDOCS:-../../}}
if [[ ! -f vendor/autoload.php || ! -f "$htdocs/societe/class/societe.class.php" ]]; then
    echo 'Installer les dépendances Composer puis lancer bash dev/check.sh /chemin/htdocs.' >&2
    exit 1
fi
find admin core demo dev lib mcp oauth -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null
python3 -m compileall -q dev
bash dev/package.sh --check-docs "${TMPDIR:-/tmp}"
php dev/catalog_test.php "$htdocs"
php dev/write_guard_test.php
php dev/limits_test.php "$htdocs"
php dev/audit_test.php
php dev/sales_review_test.php
php dev/preview_summary_test.php "$htdocs"
