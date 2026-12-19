FROM php:8.4-apache-bookworm

# #945: az `exif` a feltöltött képek tájolásához kell (Photo::exifOrientation()).
RUN apt-get update && apt-get install -y \
        git \
        unzip \
        python3 \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) gd mysqli pdo pdo_mysql zip exif \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

# Install Composer (kept here so it's security-updated weekly)
RUN php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');" \
 && php composer-setup.php --install-dir=/usr/local/bin --filename=composer \
 && php -r "unlink('composer-setup.php');"
