FROM php:8.6.0-fpm-alpine

# Runtime packages and build dependencies for the extensions used by the app.
RUN apk add --no-cache --update nginx git unzip oniguruma libcurl \
  && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS oniguruma-dev curl-dev \
  && docker-php-ext-install mysqli mbstring curl \
  && apk del .build-deps \
  && rm -rf /var/cache/apk/* /tmp/*

# Install Composer
COPY --from=composer:2.11.4 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Copy only composer files first to leverage Docker cache
COPY composer.json composer.lock ./
# The migration classmap must exist before optimized autoload generation.
COPY migrations/ ./migrations/

# Increase timeout and install dependencies
ENV COMPOSER_PROCESS_TIMEOUT=2000
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

# Copy the rest of the application code
COPY . /var/www/html/

# Entrypoint rewrites the nginx listen port from HTTP_PORT (default 80) so the
# container can run with network_mode: host on a custom port.
COPY docker/entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

# Create nginx.conf directly in the Docker build
RUN printf '%s\n' \
  'worker_processes auto;' \
  '' \
  'events { worker_connections 1024; }' \
  '' \
  'http {' \
  '    include       mime.types;' \
  '    default_type  application/octet-stream;' \
  '' \
  '    sendfile        on;' \
  '    server_tokens   off;' \
  '    client_max_body_size 2m;' \
  '' \
  '    server {' \
  '        listen       80;' \
  '        server_name  _;' \
  '        root   /var/www/html/public;' \
  '' \
  '        index  index.php index.html;' \
  '' \
  '        location /api/ {' \
  '            try_files $uri /api.php?$query_string;' \
  '        }' \
  '' \
  '        location / {' \
  '            try_files $uri $uri/ /index.php?$query_string;' \
  '        }' \
  '' \
  '        location ~ /\.(?!well-known) {' \
  '            deny all;' \
  '        }' \
  '' \
  '        location ~ \.php$ {' \
  '            include fastcgi_params;' \
  '            fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;' \
  '            fastcgi_param HTTP_X_FORWARDED_PROTO $http_x_forwarded_proto;' \
  '            fastcgi_param HTTP_X_FORWARDED_FOR $http_x_forwarded_for;' \
  '            fastcgi_param HTTP_X_REAL_IP $http_x_real_ip;' \
  '            fastcgi_index index.php;' \
  '            fastcgi_read_timeout 600s;' \
  '            fastcgi_send_timeout 600s;' \
  '            fastcgi_pass 127.0.0.1:9000;' \
  '        }' \
  '    }' \
  '}' \
  > /etc/nginx/nginx.conf

# Harden PHP defaults, raise the FPM pool above the upstream default of 5
# workers, recycle workers periodically and make sure nginx/php-fpm can serve
# project files. The application also bounds concurrent external RDAP calls.
RUN printf '%s\n' 'expose_php=Off' 'session.use_strict_mode=1' 'session.use_only_cookies=1' \
  > /usr/local/etc/php/conf.d/security.ini \
  && printf '%s\n' \
    '[www]' \
    'pm = dynamic' \
    'pm.max_children = 20' \
    'pm.start_servers = 3' \
    'pm.min_spare_servers = 2' \
    'pm.max_spare_servers = 6' \
    'pm.max_requests = 500' \
  > /usr/local/etc/php-fpm.d/zzz-app.conf \
  && mkdir -p /var/www/html/var \
  && chown -R www-data:www-data /var/www/html

EXPOSE 80

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
CMD ["sh", "-c", "php-fpm -D && exec nginx -g 'daemon off;'"]
