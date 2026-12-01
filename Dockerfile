#   docker build -t rssman .
#   docker run -p 8000:8000 -v rssman-channels:/app/channels -v rssman-data:/app/data rssman
FROM php:8.4-apache

# Production settings (no error output in responses), enough memory to parse 20 MB feeds,
# and a fixed UID 1000 so bind-mounted host directories (usually owned by UID 1000) are writable.
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'memory_limit = 256M\nexpose_php = Off\n' > "$PHP_INI_DIR/conf.d/rssman.ini" \
    && usermod --uid 1000 www-data \
    && groupmod --gid 1000 www-data \
    && a2enmod rewrite \
    && sed -i 's/^Listen 80$/Listen 8000/' /etc/apache2/ports.conf \
    && echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername

COPY apache.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /app
COPY rssman rssman
COPY public public

RUN mkdir -p /app/channels /app/data && chown www-data:www-data /app/channels /app/data

# Channel files live here; mount a volume or host directory to keep them across restarts,
# e.g. `docker run -v rssman-channels:/app/channels ...` or `-v ./channels:/app/channels`.
ENV RSSMAN_CHANNELS_DIR=/app/channels
VOLUME /app/channels

# Saved filters (filters.json), in a directory so the file can be replaced atomically.
ENV RSSMAN_FILTERS_FILE=/app/data/filters.json
VOLUME /app/data

EXPOSE 8000
