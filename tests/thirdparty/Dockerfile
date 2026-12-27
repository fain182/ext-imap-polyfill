# The image the third-party suites run in: a PHP with no ext-imap, and the
# Dovecot their live tests talk to, inside the same throwaway container.
# Bookworm, for its Dovecot 2.3: the libraries' own setup scripts write a
# configuration that 2.4 rejects.
FROM php:8.5-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        dovecot-imapd \
        git \
        libicu-dev \
        libzip-dev \
        openssl \
        sudo \
        unzip \
    && docker-php-ext-install -j"$(nproc)" intl zip

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
