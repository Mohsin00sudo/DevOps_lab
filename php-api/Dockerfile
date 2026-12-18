# PHP API gateway: Apache + PHP 8.3 (curl and pdo_sqlite are built into the official image)
FROM php:8.3-apache

# Serve only public/; every path falls back to the front controller.
COPY docker/apache-site.conf /etc/apache2/sites-available/000-default.conf
RUN mkdir -p /var/lib/ids && chown www-data:www-data /var/lib/ids

WORKDIR /var/www/html
COPY src/ ./src/
COPY public/ ./public/

ENV ML_SERVICE_URL=http://ml-service:5000 \
    HISTORY_DB=/var/lib/ids/history.sqlite \
    CORS_ORIGIN=*

EXPOSE 80
HEALTHCHECK --interval=10s --timeout=5s --retries=5 \
  CMD php -r 'exit(@file_get_contents("http://localhost/api/health") === false ? 1 : 0);'
