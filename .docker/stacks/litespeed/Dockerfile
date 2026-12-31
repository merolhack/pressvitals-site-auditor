FROM litespeedtech/openlitespeed:1.8.2-lsphp83

# Install required tools and lsphp83 extensions (PHP 8.3 security EOL 2027-12-31)
RUN apt-get update && apt-get install -y --no-install-recommends \
    curl \
    unzip \
    lsphp83-mysql \
    lsphp83-curl \
    lsphp83-imagick \
    lsphp83-intl \
    lsphp83-opcache \
    mariadb-client \
    && rm -rf /var/lib/apt/lists/*

# Download and place WordPress in /var/www/vhosts/localhost/html
ENV WORDPRESS_VERSION=6.6.2
RUN curl -o /tmp/wordpress.tar.gz -fSL "https://wordpress.org/wordpress-${WORDPRESS_VERSION}.tar.gz" \
    && tar -xzf /tmp/wordpress.tar.gz -C /var/www/vhosts/localhost/ \
    && rm /tmp/wordpress.tar.gz \
    && rm -rf /var/www/vhosts/localhost/html \
    && mv /var/www/vhosts/localhost/wordpress /var/www/vhosts/localhost/html \
    && chown -R nobody:nogroup /var/www/vhosts/localhost/html

WORKDIR /var/www/vhosts/localhost/html
EXPOSE 80 7080
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 CMD curl -fsS http://127.0.0.1/ >/dev/null || exit 1
