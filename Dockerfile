# syntax=docker/dockerfile:1

FROM php:8.2-cli

# System packages needed to build PHP extensions
RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        unzip \
        libzip-dev \
        libonig-dev \
        libsqlite3-dev \
    # pdo_mysql  -> MySQL (production database)
    # pdo_sqlite -> SQLite :memory: used by the test suite
    # mbstring/zip/bcmath -> framework + tooling requirements
    # pcntl      -> required by Reverb for signal handling (SIGINT/SIGTERM/SIGTSTP)
    # opcache    -> bytecode cache for faster boots
    && docker-php-ext-install pdo_mysql pdo_sqlite mbstring zip bcmath pcntl opcache \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Composer (copied from the official Composer image)
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Install PHP dependencies first to leverage Docker layer caching
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-scripts --prefer-dist

# Copy the rest of the application
COPY . .

RUN composer dump-autoload --optimize

# Entrypoint prepares the app (env, key, migrations, API docs) then runs the command
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 8000

ENTRYPOINT ["entrypoint.sh"]
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
