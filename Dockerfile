FROM php:8.4-apache

RUN docker-php-ext-install pdo_mysql

COPY index.php ambiente.php estacion.css costa-dominicana.webp nubes-caribe.webp /var/www/html/
COPY iniciar-estacion.sh simulador.php /opt/estacion/

ENV IOT_SIMULACION_AUTOMATICA=1

EXPOSE 80

CMD ["sh", "/opt/estacion/iniciar-estacion.sh"]
