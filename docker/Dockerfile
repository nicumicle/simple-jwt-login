FROM wordpress:php8.3

RUN apt-get update

RUN apt-get -y install \
    vim \
    git \
    zip

# Install wp-cli
RUN curl -o /bin/wp-cli.phar https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
RUN chmod +x /bin/wp-cli.phar
RUN cd /bin && mv wp-cli.phar wp

# Install Composer
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

# Install Node + npx (composer run validate-openapi)
COPY --from=node:22-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:22-slim /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

# Install pcov for code coverage (composer run tests). Much faster than Xdebug; line coverage only.
# Only the plugin sources are instrumented, as in phpunit.xml.dist <source>.
RUN yes | pecl install pcov \
    && docker-php-ext-enable pcov \
    && echo "pcov.directory=/var/www/dev/simple-jwt-login/src" >> /usr/local/etc/php/conf.d/docker-php-ext-pcov.ini \
    && rm -rf /usr/local/etc/php/conf.d/opcache-recommended.ini

# PHP ini changes
RUN cp /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini

# PHP error logging configuration (overrides php.ini via conf.d)
RUN mkdir -p /var/log/php && chmod 777 /var/log/php && \
    printf '[PHP]\n\
memory_limit = 128M\n\
error_reporting = E_ALL\n\
display_errors = On\n\
display_startup_errors = On\n\
log_errors = On\n\
error_log = /var/log/php/error.log\n\
' > /usr/local/etc/php/conf.d/99-error-logging.ini
