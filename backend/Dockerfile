# PHP CLI with the OpenSwoole extension, for running server.php.
# OpenSwoole has no Windows build, so the backend runs in this Linux image.
ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-cli

# Empty = latest stable OpenSwoole release from PECL; set e.g. 25.2.0 to pin.
ARG OPENSWOOLE_VERSION=

# openssl: TLS for wss://api.openai.com. hook-curl: curl_exec() in McpClient
# pauses only its coroutine instead of the whole server.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libssl-dev libcurl4-openssl-dev \
 && docker-php-source extract \
 && cd /tmp \
 && pecl download "openswoole${OPENSWOOLE_VERSION:+-$OPENSWOOLE_VERSION}" \
 && mkdir -p /usr/src/php/ext/openswoole \
 && tar -xf openswoole-*.tgz -C /usr/src/php/ext/openswoole --strip-components=1 \
 && docker-php-ext-configure openswoole --enable-openssl --enable-hook-curl \
 && docker-php-ext-install -j"$(nproc)" openswoole \
 && docker-php-source delete \
 && rm -rf /tmp/* /var/lib/apt/lists/* \
 && php --ri openswoole

WORKDIR /app
COPY . /app

EXPOSE 8001
CMD ["php", "server.php"]
