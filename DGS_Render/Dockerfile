# =====================================================================
#  Plateforme DGS / DEF (MENFP) - image pour Render (ou tout hébergeur Docker)
#  PHP 8.2 + Apache ; la base MariaDB est un autre service (voir render.yaml)
# =====================================================================
FROM php:8.2-apache
RUN apt-get update \
 && apt-get install -y --no-install-recommends mariadb-client ca-certificates \
 && docker-php-ext-install pdo_mysql \
 && a2enmod rewrite headers \
 && rm -rf /var/lib/apt/lists/*
COPY render/php-dgs.ini /usr/local/etc/php/conf.d/dgs.ini
COPY render/apache-dgs.conf /etc/apache2/conf-enabled/dgs.conf
COPY dgs/ /var/www/html/dgs/
COPY render/config.php /var/www/html/dgs/api/config.php
COPY render/index.php /var/www/html/index.php
COPY render/ /opt/dgs/
RUN cp /var/www/html/dgs/sql/dgs_evaluation.sql /opt/dgs/dgs_evaluation.sql
RUN chmod +x /opt/dgs/*.sh \
 && rm -rf /var/www/html/dgs/sql/comptes_test* \
 && chown -R www-data:www-data /var/www/html/dgs/outils
ENV PORT=10000
EXPOSE 10000
ENTRYPOINT ["/opt/dgs/entrypoint.sh"]
