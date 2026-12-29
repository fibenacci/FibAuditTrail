#!/usr/bin/env bash
# Installs a Shopware project of ${SHOPWARE_VERSION} in /shop, around the plugin mounted below custom/plugins.
set -euo pipefail

shop=/shop
plugin="${shop}/custom/plugins/FibAuditTrail"

# Recipes and configuration belong to one version: another one starts from an empty project.
if [ "$(cat "${shop}/.shopware-version" 2>/dev/null)" != "${SHOPWARE_VERSION}" ]; then
    find "${shop}" -mindepth 1 -maxdepth 1 ! -name custom ! -name var -exec rm -rf {} +

    template="$(mktemp -d)"
    composer create-project shopware/production "${template}" --no-install --no-scripts --no-progress
    cp -a "${template}/." "${shop}/"
    rm -rf "${template}"
fi

cd "${shop}"

# Resolve afresh, so the newest patch release of the requested version is installed.
rm -f composer.lock

# The dev tools and their constraints are those of the plugin.
# The single-quoted code is PHP, not shell.
# shellcheck disable=SC2016
mapfile -t dev < <(php -r '
    foreach (json_decode(file_get_contents($argv[1]), true)["require-dev"] as $package => $constraint) {
        echo $package . ":" . $constraint . PHP_EOL;
    }
' "${plugin}/composer.json")

composer require --no-update --no-scripts \
    "shopware/core:${SHOPWARE_VERSION}" \
    "shopware/administration:${SHOPWARE_VERSION}" \
    "shopware/storefront:${SHOPWARE_VERSION}"
composer require --dev --no-update --no-scripts "${dev[@]}"
composer update --no-progress
echo "${SHOPWARE_VERSION}" > .shopware-version
