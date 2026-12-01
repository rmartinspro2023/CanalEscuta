FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y libpq-dev libonig-dev unzip \
    && docker-php-ext-install pdo_pgsql mbstring \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock /app/
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
COPY . /app
EXPOSE 8080
