# Imagen del sistema de inventario Astazou — PHP + Apache
FROM php:8.3-apache

# Extensiones: GD (redimensionar fotos) y soporte SQLite (viene con pdo_sqlite)
RUN apt-get update && apt-get install -y \
        libjpeg-dev libpng-dev libfreetype-dev sqlite3 libsqlite3-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install gd pdo pdo_sqlite \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# El código del sitio va al docroot de Apache
COPY public/ /var/www/html/
COPY src/    /var/www/src/

# Subida de fotos: permitir archivos grandes desde el celular
RUN { \
      echo 'upload_max_filesize = 20M'; \
      echo 'post_max_size = 25M'; \
      echo 'memory_limit = 256M'; \
    } > /usr/local/etc/php/conf.d/inventario.ini

# Carpeta de datos (base + fotos). Se monta como volumen para que persista.
RUN mkdir -p /data/fotos && chown -R www-data:www-data /data
VOLUME ["/data"]

ENV DB_PATH=/data/inventario.db
ENV FOTOS_DIR=/data/fotos

# Apache escucha internamente en 80; afuera lo publicamos en 2431 (ver comando run)
EXPOSE 80

# Asegurar permisos al arrancar (por si el volumen viene vacío)
CMD ["bash","-c","mkdir -p /data/fotos && chown -R www-data:www-data /data && apache2-foreground"]
