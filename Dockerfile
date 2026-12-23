FROM php:8.3-apache

# Slow or unstable connections: download packages over HTTPS (so nothing on the way can
# alter or cut them), one at a time, and retry a failed file instead of stopping the build.
RUN find /etc/apt -name '*.sources' -o -name '*.list' | xargs -r sed -i 's|http://deb.debian.org|https://deb.debian.org|g' \
    && printf 'Acquire::Retries "10";\nAcquire::https::Timeout "60";\nAcquire::http::Pipeline-Depth "0";\nAcquire::Queue-Mode "access";\n' > /etc/apt/apt.conf.d/80-slow-network

# PostgreSQL client files for PHP and database setup
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev postgresql-client \
    && rm -rf /var/lib/apt/lists/*

# Python 3 for the XGBoost forecast (a separate step, so a retry does not repeat the one above)
RUN apt-get update \
    && apt-get install -y --no-install-recommends python3 python3-venv python3-pip libgomp1 \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-install pdo_pgsql \
    && rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.* \
    && a2enmod mpm_prefork rewrite headers

# Isolated Python environment for ai/forecast.py. xgboost-cpu is the same XGBoost without
# the NVIDIA graphics-card files, which saves about 250 MB of download.
RUN python3 -m venv /opt/venv \
    && /opt/venv/bin/pip install --no-cache-dir --retries 10 --timeout 120 \
        numpy \
        scikit-learn==1.9.1 \
        xgboost-cpu==3.4.1 \
        psycopg2-binary==2.9.13

ENV PYTHON_BIN=/opt/venv/bin/python \
    PORT=8080

# Allow .htaccess rules in /var/www/html
RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

# Do not tell visitors which versions run here
RUN printf 'ServerTokens Prod\nServerSignature Off\nTraceEnable Off\nServerName localhost\n' > /etc/apache2/conf-enabled/zz-dara.conf \
    && printf 'expose_php=Off\n' > /usr/local/etc/php/conf.d/zz-dara.ini

WORKDIR /var/www/html
COPY . /var/www/html

# Use env-aware config.example.php as config.php inside the container (never bake local secrets)
# Strip any Windows CRLF line endings from shell scripts and ensure upload/storage dirs are writable
RUN cp /var/www/html/config.example.php /var/www/html/config.php \
    && sed -i 's/\r$//' /var/www/html/docker/start.sh /var/www/html/db/init_all.sh \
    && mkdir -p /var/www/html/assets/images/uploads /var/www/html/storage/damage_photos \
    && chown -R www-data:www-data /var/www/html/assets/images/uploads /var/www/html/storage/damage_photos \
    && chmod +x /var/www/html/docker/start.sh /var/www/html/db/init_all.sh

EXPOSE 8080
CMD ["bash", "/var/www/html/docker/start.sh"]
