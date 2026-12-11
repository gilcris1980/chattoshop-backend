FROM php:8.4-fpm

# Allow profile pictures up to 10 MB. post_max_size is larger so the
# multipart form fields fit alongside the file. Read by the same PHP
# runtime that serves the app via "php artisan serve" below.
RUN printf 'upload_max_filesize = 10M\npost_max_size = 16M\n' \
    > /usr/local/etc/php/conf.d/chattoshop-uploads.ini

# Install system dependencies
RUN apt-get update && apt-get install -y \
    git \
    curl \
    unzip \
    libpq-dev \
    libonig-dev \
    libzip-dev \
    zip \
    nginx \
    && docker-php-ext-install \
    pdo \
    pdo_mysql \
    pdo_pgsql \
    pgsql \
    mbstring \
    zip
# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www

# Copy app files
COPY . .

# Install dependencies
RUN composer install --no-dev --optimize-autoloader

# Laravel cache clear
RUN php artisan config:clear && \
    php artisan route:clear

# Permissions
RUN mkdir -p storage/framework/cache/data storage/framework/views storage/app/public && \
    php artisan storage:link && \
    chmod -R 775 storage bootstrap/cache

# Expose port
EXPOSE 10000

# Start Laravel
CMD php artisan serve --host=0.0.0.0 --port=10000