ARG WORDPRESS_IMAGE=wordpress:php8.4-apache
FROM ${WORDPRESS_IMAGE}

RUN curl --fail --silent --show-error --location \
      https://github.com/wp-cli/wp-cli/releases/download/v2.12.0/wp-cli-2.12.0.phar \
      --output /usr/local/bin/wp \
    && echo 'ce34ddd838f7351d6759068d09793f26755463b4a4610a5a5c0a97b68220d85c  /usr/local/bin/wp' | sha256sum --check \
    && chmod 755 /usr/local/bin/wp
