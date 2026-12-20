FROM composer:2
RUN --mount=type=secret,id=ca,target=/etc/ssl/certs/ca-certificates.crt apk add --no-cache php84-cli php84-pcntl php84-pdo_pgsql php84-mbstring php84-tokenizer php84-ctype php84-openssl
WORKDIR /lab
COPY composer.* ./
RUN --mount=type=secret,id=ca,target=/etc/ssl/certs/ca-certificates.crt composer install --no-dev --no-interaction --prefer-dist
COPY lab.php .
ENTRYPOINT ["php84", "lab.php"]
