FROM php:8.3.38-cli-bookworm

COPY --from=mlocati/php-extension-installer:2.13.4 /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2.11.4 /usr/bin/composer /usr/local/bin/composer
COPY --chmod=755 install-shopware.sh /usr/local/bin/install-shopware

# Debian drops old package versions from its mirrors, so a pinned version stops building.
# hadolint ignore=DL3008
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions gd intl pdo_mysql zip \
    && echo 'memory_limit=1G' > /usr/local/etc/php/conf.d/memory.ini

ENV COMPOSER_HOME=/tmp/composer \
    COMPOSER_NO_INTERACTION=1 \
    PATH="/shop/vendor/bin:${PATH}"

WORKDIR /shop
