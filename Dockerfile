# Duhok Forum 3.0 - PHP + Apache (Render / Docker)
# Copyright 2026 Mohammed Saud - All Rights Reserved.
FROM php:8.2-apache

# System deps + PHP extensions (pgsql for Render Postgres, curl for OpenRouter AI)
# Notes:
#  - libonig-dev is required by mbstring
#  - libjpeg62-turbo-dev replaces the old libjpeg-dev name on Debian Bookworm
#  - pdo ships with the official image; only pdo_pgsql/pgsql are added here
RUN set -eux; \
    export DEBIAN_FRONTEND=noninteractive; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libpq-dev \
        libcurl4-openssl-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libonig-dev \
        unzip \
        ca-certificates \
    ; \
    docker-php-ext-configure gd --with-jpeg --with-freetype; \
    docker-php-ext-install -j"$(nproc)" \
        pdo_mysql \
        pdo_pgsql \
        pgsql \
        gd \
        mbstring \
        opcache \
    ; \
    a2enmod rewrite headers deflate expires; \
    # Fail the build early if a required PDO driver did not load
    php -r 'foreach (["pdo_mysql","pdo_pgsql","mbstring","gd"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "missing extension: $e\n"); exit(1); } } echo "extensions OK\n";'; \
    rm -rf /var/lib/apt/lists/*

# PHP production settings + OPcache tuned for Render's small CPU budget
RUN { \
        echo 'memory_limit = 256M'; \
        echo 'upload_max_filesize = 16M'; \
        echo 'post_max_size = 20M'; \
        echo 'max_execution_time = 60'; \
        echo 'date.timezone = Africa/Algiers'; \
        echo 'expose_php = Off'; \
        echo 'opcache.enable = 1'; \
        echo 'opcache.memory_consumption = 128'; \
        echo 'opcache.interned_strings_buffer = 16'; \
        echo 'opcache.max_accelerated_files = 4000'; \
        echo 'opcache.revalidate_freq = 60'; \
    } > /usr/local/etc/php/conf.d/duhok-forum.ini

# Document root = repository root (forum scripts live at /var/www/html)
WORKDIR /var/www/html
COPY . /var/www/html

# Writable folders for the forum (uploads, logs, cache)
RUN mkdir -p /var/www/html/photo /var/www/html/folders \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R u+rwX,g+rwX /var/www/html/photo /var/www/html/folders

# Allow clean URLs / overrides used by .htaccess
RUN sed -ri 's/AllowOverride None/AllowOverride All/g' \
        /etc/apache2/apache2.conf \
        /etc/apache2/sites-available/000-default.conf

# Render provides PORT; Apache must bind to it (default 8080)
ENV APACHE_RUN_USER=www-data \
    APACHE_RUN_GROUP=www-data \
    APACHE_LOG_DIR=/var/log/apache2 \
    APACHE_PID_FILE=/var/run/apache2/apache2.pid \
    APACHE_RUN_DIR=/var/run/apache2 \
    APACHE_LOCK_DIR=/var/lock/apache2 \
    APACHE_DOCUMENT_ROOT=/var/www/html \
    APP_ENV=production

COPY docker/entrypoint.sh /usr/local/bin/df-entrypoint.sh
RUN chmod +x /usr/local/bin/df-entrypoint.sh

EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/df-entrypoint.sh"]
