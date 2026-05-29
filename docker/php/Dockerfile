FROM php:8.3-fpm-alpine

ENV TZ=Asia/Tokyo

# 必要なPHP拡張 + Composer
RUN apk add --no-cache \
        sqlite \
        sqlite-dev \
        tzdata \
        git \
        unzip \
        curl \
    && docker-php-ext-install pdo pdo_sqlite

# php.iniでタイムゾーン
RUN echo "date.timezone = Asia/Tokyo" > /usr/local/etc/php/conf.d/timezone.ini

# Composerインストール(公式インストーラ)
RUN curl -sS https://getcomposer.org/installer | php -- \
        --install-dir=/usr/local/bin \
        --filename=composer \
    && composer --version

WORKDIR /var/www/html

CMD ["php-fpm"]
