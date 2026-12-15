FROM php:8.3-fpm
RUN apt-get update && apt-get install -y git unzip libzip-dev libonig-dev libxml2-dev libpng-dev && docker-php-ext-install pdo_mysql mbstring zip pcntl dom gd && pecl install redis && docker-php-ext-enable redis && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/entrypoint.sh /usr/local/bin/unipass-entrypoint
RUN chmod 755 /usr/local/bin/unipass-entrypoint
WORKDIR /app
ENTRYPOINT ["unipass-entrypoint"]
CMD ["php-fpm"]
