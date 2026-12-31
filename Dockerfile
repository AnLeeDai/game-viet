FROM node:24-bookworm-slim AS node

FROM php:8.5-apache-bookworm AS runtime

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libstdc++6 libatomic1 tini \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY --from=node /usr/local/bin/node /usr/local/bin/node
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/logs storage/app/private storage/app/public

FROM runtime AS build
RUN apt-get update && apt-get install -y --no-install-recommends unzip
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-progress --no-scripts --no-autoloader
COPY package.json package-lock.json .npmrc ./
RUN npm ci --include=dev --no-audit --no-fund

# Wayfinder runs Artisan while Vite builds the React client.
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-interaction && npm run build

FROM runtime AS production
ENV APP_NAME="Game Việt" \
    APP_ENV=production \
    APP_DEBUG=false \
    PORT=10000 \
    DB_CONNECTION=pgsql \
    DB_PERSISTENT=true \
    PGCONNECT_TIMEOUT=5 \
    SESSION_DRIVER=database \
    SESSION_SECURE_COOKIE=true \
    CACHE_STORE=database \
    QUEUE_CONNECTION=sync \
    MAIL_MAILER=array \
    LOG_CHANNEL=stderr \
    INERTIA_SSR_ENABLED=false \
    CHESS_NODE_BINARY=/usr/local/bin/node \
    GAME_ENGINE_SOCKET=/var/www/html/storage/framework/board-engines.sock

COPY . .
COPY --from=build /var/www/html/vendor ./vendor
COPY --from=build /var/www/html/public/build ./public/build
# The two board games invoke Node on the server. Ship only their engines.
COPY --from=build /var/www/html/node_modules/stockfish/package.json /var/www/html/node_modules/stockfish/index.js /var/www/html/node_modules/stockfish/Copying.txt ./node_modules/stockfish/
COPY --from=build /var/www/html/node_modules/stockfish/bin/stockfish-18-lite-single.* ./node_modules/stockfish/bin/
COPY --from=build /var/www/html/node_modules/xiaokuihua-engine-xiangqi ./node_modules/xiaokuihua-engine-xiangqi

COPY deploy/apache.conf /etc/apache2/sites-available/000-default.conf
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && a2enmod rewrite headers \
    && printf '%s\n' 'opcache.enable=1' 'opcache.validate_timestamps=0' 'opcache.memory_consumption=64' 'opcache.max_accelerated_files=12000' > "$PHP_INI_DIR/conf.d/game-viet.ini" \
    && truncate -s 0 /etc/apache2/ports.conf \
    && mkdir -p /var/run/apache2 /var/lock/apache2 \
    && chown -R www-data:www-data bootstrap/cache storage /var/run/apache2 /var/lock/apache2

USER www-data
RUN bash -n deploy/start.sh && apache2-foreground -t
EXPOSE 10000
CMD ["/usr/bin/tini", "-g", "--", "bash", "deploy/start.sh"]
