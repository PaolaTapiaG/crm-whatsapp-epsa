
FROM php:8.2-cli

WORKDIR /var/www/html

RUN apt-get update \
        && apt-get install -y --no-install-recommends git unzip libpq-dev libsqlite3-dev python3 python3-venv \
        && docker-php-ext-install pcntl pdo_mysql pdo_pgsql pdo_sqlite \
        && rm -rf /var/lib/apt/lists/*

COPY ai-service/requirements.txt /opt/epsa-ai/requirements.txt
RUN python3 -m venv /opt/epsa-ai/venv \
        && /opt/epsa-ai/venv/bin/pip install --no-cache-dir -r /opt/epsa-ai/requirements.txt
COPY ai-service/main.py ai-service/agent_graph.py /opt/epsa-ai/

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/uploads.ini /usr/local/etc/php/conf.d/uploads.ini

COPY backend-laravel/composer.json backend-laravel/composer.lock ./
ENV COMPOSER_MAX_PARALLEL_HTTP=1 \
    COMPOSER_PROCESS_TIMEOUT=900
RUN git config --global http.version HTTP/1.1 \
    && composer install --no-dev --no-interaction --prefer-source --no-scripts \
    || (sleep 10 && composer install --no-dev --no-interaction --prefer-source --no-scripts)

COPY backend-laravel/ ./

RUN composer dump-autoload --no-dev --optimize \
        && php artisan package:discover --ansi

RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache \
        && chmod -R 775 storage bootstrap/cache

COPY docker/start-crm.sh /usr/local/bin/start-crm
ENV QUEUE_CONNECTION=database WHATSAPP_OUTBOUND_QUEUE=whatsapp-outbound WHATSAPP_AGENT_MODE=supervised

EXPOSE 10000

CMD ["bash", "/usr/local/bin/start-crm"]
