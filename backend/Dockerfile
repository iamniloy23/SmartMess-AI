FROM php:8.2-cli
RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev libonig-dev \
    && docker-php-ext-install pdo_mysql curl mbstring \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY public/ ./public/
COPY src/ ./src/
COPY database/ ./database/
COPY scripts/ ./scripts/
ENV APP_DEBUG=false
CMD ["sh", "-c", "exec php -S 0.0.0.0:${PORT:-8080} -t public public/index.php"]
