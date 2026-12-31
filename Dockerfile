# The RussetLeaf WordPress image (Phase 1 step 5.1).
#
# WordPress, its plugins and settings fixed at build time, served from a read-only code
# tree (/usr/src/wordpress, the official image's "Static image / updates-via-redeploy"
# pattern), as a non-root user (UID 10033) on port 8080, with the metrics listener on
# 9118. Every input is pinned: the base and the Composer image by digest, the Composer
# packages by composer.lock, and each downloaded file by its SHA-256 checksum.
#
# Stages:
#   composer  the Composer binary
#   downloads the files fetched by URL, each checked against its SHA-256 checksum
#   otel      builds the OpenTelemetry extension with PIE (no PIE or compiler in the result)
#   vendor    installs composer.lock without the development packages
#   ci        the base with the extension, Composer and the development packages' needs,
#             for PHPCS, PHPStan and PHPUnit (docker build --target ci)
#   final     the image (the default target)
#
# This program is licensed under the terms of the GNU General Public License v3.0.

FROM composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer

# The official image's Apache variant on PHP 8.5 (spec decision 1). Renovate proposes
# WordPress updates within the -php8.5-apache suffix; a PHP minor change is made by hand,
# with composer.json's config.platform and the extension's build below.
FROM wordpress:7.2.0-php8.5-apache@sha256:3c32072a5633d6bb7ecaa3ed81f55c340c591523ea72622e53a1c8ab9b4f0f07 AS base

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

########################################
# The files downloaded at build time, each checked against its SHA-256 checksum (a
# mismatch fails the build): PIE 1.6.4 and WP-CLI 3.0.1 (its release's .sha256 file), and
# AWS's RDS CA bundle for all commercial Regions (improvement I1-45), from the address in
# AWS's "Using SSL/TLS to encrypt a connection to a DB instance or cluster" page
# (https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/UsingWithRDS.SSL.html), its
# checksum taken on 2026-12-29 (114 root CA certificates). AWS changes the bundle without
# a version, so a new bundle fails the build here until the checksum is updated by hand.
########################################
FROM base AS downloads

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

WORKDIR /downloads
# PENDING step 5.1 decision 17 (the step 5.1 spec on russetleaf-docs main,
# docs/specs/phase-1/5.1-wordpress-image.md, the operator's): the rds-global-bundle.pem download
# and its checksum below, copied into the image further down.
RUN curl -fsSL -o pie.phar https://github.com/php/pie/releases/download/1.6.4/pie.phar \
  && curl -fsSL -o wp-cli.phar https://github.com/wp-cli/wp-cli/releases/download/v3.0.1/wp-cli-3.0.1.phar \
  && curl -fsSL -o rds-global-bundle.pem https://truststore.pki.rds.amazonaws.com/global/global-bundle.pem \
  && printf '%s  %s\n' \
    16e87b4e3870dc3045690afaf0b6833dab4af23b418cebd121aedb96ffe1946d pie.phar \
    9fa301a5a49818abc77f5a0c70656978487cefc53150c1abc3ac2562d733a161 wp-cli.phar \
    90a6f1a7978a1b1b096dca6c57511ca48d3b8cf052f8e704baf358f34ea2f21b rds-global-bundle.pem \
    | sha256sum --check --strict -

########################################
# The OpenTelemetry extension, built with PIE
########################################
FROM base AS otel

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

COPY --from=downloads /downloads/pie.phar /usr/local/bin/pie.phar

# PHPIZE_DEPS is a list of packages, split on purpose (SC2086); apt versions come with the
# pinned base image (DL3008).
# hadolint ignore=DL3008,SC2086
RUN apt-get update \
  && apt-get install -y --no-install-recommends ${PHPIZE_DEPS} \
  && php /usr/local/bin/pie.phar install --no-interaction open-telemetry/ext-opentelemetry:1.5.0 \
  && mkdir -p /out \
  && cp "$(php -r 'echo ini_get("extension_dir");')/opentelemetry.so" /out/opentelemetry.so

########################################
# The Composer packages, from composer.lock only
########################################
FROM composer AS vendor

# Installed at the final image's paths, since the autoloader finds the plugins' classes
# by paths relative to the vendor folder: the project at the code path, the vendor
# folder outside the web root.
ENV COMPOSER_VENDOR_DIR=/opt/russetleaf/vendor
WORKDIR /usr/src/wordpress
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --prefer-dist --optimize-autoloader

########################################
# The CI tools' environment: PHPCS, PHPStan and PHPUnit run here on the mounted repo
########################################
FROM base AS ci

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

COPY --from=otel /out/opentelemetry.so /tmp/opentelemetry.so
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
RUN mv /tmp/opentelemetry.so "$(php -r 'echo ini_get("extension_dir");')/" \
  && echo 'extension=opentelemetry' >"${PHP_INI_DIR}/conf.d/opentelemetry.ini"
ENV COMPOSER_HOME=/tmp/composer
WORKDIR /app

########################################
# The image
########################################
FROM base AS final

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

# The release version (v<major>.<minor>.<patch>), set by the build workflow; shown by
# the metrics plugin's wordpress_info.
ARG IMAGE_VERSION=dev

LABEL org.opencontainers.image.title="russetleaf-wordpress" \
  org.opencontainers.image.description="The RussetLeaf WordPress image: read-only, non-root, port 8080" \
  org.opencontainers.image.source="https://github.com/russetleaf/russetleaf-wordpress" \
  org.opencontainers.image.url="https://docs.russetleaf.dev/" \
  org.opencontainers.image.licenses="GPL-3.0-or-later" \
  org.opencontainers.image.version="${IMAGE_VERSION}"

WORKDIR /usr/src/wordpress

# The user (spec decision 5): a high UID, so the chart passes Checkov's CKV_K8S_40 with
# or without user namespaces. Apache started as non-root ignores its User directive.
RUN groupadd --gid 10033 wordpress \
  && useradd --uid 10033 --gid 10033 --no-create-home --home-dir /nonexistent \
    --shell /usr/sbin/nologin wordpress

# The OpenTelemetry extension, loaded but idle until OTEL_PHP_AUTOLOAD_ENABLED=true
COPY --from=otel /out/opentelemetry.so /tmp/opentelemetry.so
RUN mv /tmp/opentelemetry.so "$(php -r 'echo ini_get("extension_dir");')/"

# What the base image ships that the site does not use: the bundled plugins and themes
# (each would cost a WPScan call), the official config template (the project's own
# wp-config.php replaces it), the files that reveal the version, and the copy target
# /var/www/html with its world-writable wp-content.
RUN rm -rf wp-content/plugins/akismet wp-content/plugins/hello.php wp-content/themes/* \
    wp-config-docker.php wp-config-sample.php readme.html .htaccess \
  && rm -rf /var/www/html \
  && mkdir -p /var/www/html

# The Composer packages: the vendor folder outside the web root, the plugins it installs
# as must-use plugins (S3-Uploads, Redis Object Cache) under wp-content
COPY --from=vendor /opt/russetleaf/vendor /opt/russetleaf/vendor
COPY --from=vendor /usr/src/wordpress/wp-content/ wp-content/

# The project's code and settings
COPY wp-content/ wp-content/
COPY config/wp-config.php wp-config.php
COPY config/wp-cli.yml /etc/wp-cli/config.yml
COPY config/php/ ${PHP_INI_DIR}/conf.d/
COPY config/apache/ports.conf /etc/apache2/ports.conf
COPY config/apache/000-default.conf /etc/apache2/sites-available/000-default.conf
COPY config/apache/russetleaf.conf /etc/apache2/conf-available/russetleaf.conf
COPY config/apache/status.conf /etc/apache2/mods-available/status.conf
COPY config/apache/metrics.conf /etc/apache2/sites-available/metrics.conf
COPY www/ /opt/russetleaf/www/

# WP-CLI, for step 5.2's CronJob and Jobs and step 5.6's checks (step 5.2 decision 3)
COPY --from=downloads --chmod=0755 /downloads/wp-cli.phar /usr/local/bin/wp

# AWS's RDS CA bundle (improvement I1-45), owned by root and readable by all, for a
# connection straight to an RDS instance on aws.russetleaf.dev; on premises the internal
# CA stays the default. WORDPRESS_DB_SSL_CA is set by Phase 3 step 3.1's overlay when
# built (not yet specified). PENDING step 5.1 decision 17 (the step 5.1 spec on
# russetleaf-docs main, docs/specs/phase-1/5.1-wordpress-image.md, the operator's): whether
# the image carries this bundle now or from Phase 3. AWS's page notes that RDS Proxy
# uses ACM certificates rather than this bundle.
COPY --from=downloads --chown=0:0 --chmod=0644 /downloads/rds-global-bundle.pem /etc/russetleaf/rds/global-bundle.pem

# Apache: the object-cache drop-in placed now (wp redis enable would write to
# wp-content at runtime), the sites and settings enabled, the docker-php configuration
# pointed at the code path without .htaccess, and the runtime folders the chart mounts as
# emptyDirs created for the user.
RUN cp wp-content/mu-plugins/redis-cache/includes/object-cache.php wp-content/object-cache.php \
  && a2enmod status rewrite \
  && a2disconf security serve-cgi-bin other-vhosts-access-log \
  && a2enconf russetleaf \
  && a2ensite 000-default metrics \
  && sed -ri -e 's!<Directory /var/www/>!<Directory /usr/src/wordpress/>!' \
    -e 's!AllowOverride All!AllowOverride None!' /etc/apache2/conf-available/docker-php.conf \
  && mkdir -p /run/apache2 /run/lock/apache2 /var/lib/php/sessions \
  && chown 10033:10033 /run/apache2 /run/lock/apache2 /var/lib/php/sessions \
  && chmod 0755 /run/apache2 /run/lock/apache2 \
  && chmod 0700 /var/lib/php/sessions

# Ownership and permissions (spec decision 5, and question 1A): the code owned by root and
# only readable by the user, so the process cannot change its own code even if the root
# filesystem were ever mounted writable; the base image's world-writable permissions reset.
# Only the runtime folders above (and the chart's emptyDirs, such as /tmp) belong to the user.
RUN chown -R 0:0 /usr/src/wordpress /opt/russetleaf \
  && find /usr/src/wordpress /opt/russetleaf -type d -exec chmod 0755 {} + \
  && find /usr/src/wordpress /opt/russetleaf -type f -exec chmod 0644 {} +

# The file manifest step 5.6 checks: every file's SHA-256 under the plugins and
# must-use plugins and themes folders, and the two drop-ins, outside the web root.
RUN mkdir -p /opt/russetleaf/manifest \
  && find wp-content/plugins wp-content/mu-plugins wp-content/themes wp-content/db.php wp-content/object-cache.php \
    -type f -print0 | sort -z | xargs -0 sha256sum >/opt/russetleaf/manifest/plugins.sha256 \
  && chmod 0644 /opt/russetleaf/manifest/plugins.sha256

# A lean image: no compiler or build tools (the base image keeps PHPIZE_DEPS for
# docker-php-ext-install, which nothing runs after this), no download tools and no package
# managers; the package database stays, so Trivy and Syft still see the packages. The
# entrypoint and apache2-foreground need only bash and coreutils.
# PHPIZE_DEPS is a list of packages, split on purpose; its libc-dev is a virtual package,
# so the package that provides it, and its kernel headers, are named.
# hadolint ignore=SC2086
RUN apt-get purge -y --auto-remove ${PHPIZE_DEPS} libc6-dev linux-libc-dev curl \
  && rm -rf /var/lib/apt/lists/* /var/cache/apt/* \
  && rm -f /usr/bin/apt /usr/bin/apt-get /usr/bin/apt-cache /usr/bin/apt-config \
    /usr/bin/apt-mark /usr/bin/dpkg /usr/bin/dpkg-* /usr/local/bin/pecl /usr/local/bin/pear \
    /usr/local/bin/peardev /usr/bin/wget

ENV APACHE_RUN_USER=wordpress \
  APACHE_RUN_GROUP=wordpress \
  APACHE_MAX_REQUEST_WORKERS=10 \
  RUSSETLEAF_IMAGE_VERSION=${IMAGE_VERSION} \
  OTEL_PHP_AUTOLOAD_ENABLED=false \
  WP_CLI_CONFIG_PATH=/etc/wp-cli/config.yml \
  WP_CLI_CACHE_DIR=/tmp/wp-cli-cache \
  WP_CLI_PACKAGES_DIR=/tmp/wp-cli-packages

USER 10033:10033

EXPOSE 8080 9118

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
  CMD ["php", "/opt/russetleaf/www/health/healthcheck.php"]

CMD ["apache2-foreground"]
