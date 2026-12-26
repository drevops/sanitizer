# syntax=docker/dockerfile:1
FROM mysql:8.4@sha256:dda33f32f0a2dce4cdbf3ffc3ea4db2a99d8f3fa4f22ad41986995f5b9fa46e5 AS mysql

FROM php:8.4-cli-trixie@sha256:150f2510d8d74a01a9dffa2fcaf1ec59050b9b8d6cf5c29ffa32b668f4fa0f01

RUN apt-get update \
  && apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev time \
  && rm -rf /var/lib/apt/lists/* \
  && docker-php-ext-configure gd --with-jpeg \
  && docker-php-ext-install gd pdo_mysql \
  && echo 'memory_limit = -1' > /usr/local/etc/php/conf.d/benchmark.ini

# The client packages of Debian have the "mysqldump" of MariaDB.
COPY --from=mysql /usr/bin/mysqldump /usr/local/bin/mysqldump

WORKDIR /app

ENTRYPOINT ["php", "tests/benchmark/benchmark.php"]
