FROM php:8.4-cli

RUN apt-get update && apt-get install -y \
    git unzip libpq-dev libsqlite3-dev libzip-dev \
    && docker-php-ext-install pdo pdo_pgsql pdo_sqlite zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY . .

RUN mkdir -p database && touch database/database.sqlite
RUN composer install --no-dev --optimize-autoloader --no-interaction
RUN php artisan storage:link

EXPOSE 10000

CMD sh -c "php artisan config:clear && php artisan migrate --force && php artisan tinker --execute='if(\App\Models\User::count() === 0) { \Artisan::call(\"db:seed\", [\"--force\" => true]); }' && php artisan serve --host=0.0.0.0 --port=\${PORT:-10000}"