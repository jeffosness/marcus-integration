FROM php:8.2-apache
RUN docker-php-ext-install pdo pdo_mysql
# Apache serves /var/www/html; we bind-mount the code from the host
