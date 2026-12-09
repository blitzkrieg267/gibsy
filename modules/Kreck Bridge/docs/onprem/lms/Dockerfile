# KRECK LMS (Moodle) application image: PHP 8.3-FPM + the tools Data & Backups uses (mariadb-dump, tar, zip).
FROM php:8.3-fpm-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends \
      libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libxml2-dev libonig-dev libxslt1-dev libcurl4-openssl-dev libsodium-dev gettext \
      mariadb-client tar zip unzip git ca-certificates \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && pecl install redis && docker-php-ext-enable redis \
 && docker-php-ext-install -j"$(nproc)" mysqli gd intl zip soap sodium exif mbstring bcmath xsl opcache \
 && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/zz-kreck.ini
# Trust the peer server's internal CA (see README: "Backend link"); harmless when the folder is empty.
COPY entrypoint.sh /usr/local/bin/kreck-entrypoint
RUN chmod +x /usr/local/bin/kreck-entrypoint
ENTRYPOINT ["kreck-entrypoint"]
CMD ["php-fpm"]
WORKDIR /var/www/html
