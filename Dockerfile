FROM php:8.4-apache

RUN docker-php-ext-install pdo_mysql

COPY index.php estacion.css cielo-estacion.webp /var/www/html/

EXPOSE 80
