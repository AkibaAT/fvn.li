FROM dunglas/frankenphp:1.14.2-php8.6.1@sha256:5fd550203a558a149774bc2c7e11cb5335b8f0f0942d331d13cddcadb1c978ad

ARG BUN_VERSION=1.4.5
ARG BUN_LINUX_X64_BASELINE_SHA256=dcb23a18a1c2fff12d57bcef696dbbb42eb67fde29f43816ecb595459a24c463
ARG BUN_LINUX_AARCH64_SHA256=18656a3bf0ea5641f5796ae4213b75255579a70a0fded2f337933785568cdf84
ARG BUTLER_VERSION=15.29.0
ARG BUTLER_LINUX_AMD64_SHA256=bbb2eb17747aeec5f5d7ec0f0e5ffcd595af075fb5b75336b5b6740916470fde
ARG BUTLER_LINUX_ARM64_SHA256=5268faa7dc0ac71c8137a7691a01430f21d20084759b2ed4bf2b954418b60457
ARG UNRPYC_VERSION=2.0.4
ARG UNRPYC_SHA256=bf2b176a82747bb98ece3a20c33872c9d1e448072096626ee084e805c7c8177d
ARG INSTALL_PHP_EXTENSIONS_VERSION=0.13.0
ARG INSTALL_PHP_EXTENSIONS_SHA256=a9c3350c1973815ed816c76a5f6893ec154b78d9f62f9be89e12245c02719230

# Set working directory
WORKDIR /app

COPY docker/app/python-tools-requirements.txt /tmp/python-tools-requirements.txt

# Install system dependencies
RUN apt-get update \
    && apt-get upgrade -yqq \
    && apt-get install -yqq --no-install-recommends --show-progress \
        apt-transport-https \
        apt-utils \
        ca-certificates \
        curl \
        docker-cli \
        ffmpeg \
        graphviz \
        imagemagick \
        libgl1 \
        libsodium-dev \
        nano \
        ncdu \
        postgresql-client \
        procps \
        python3-venv \
        redis-tools \
        supervisor \
        util-linux \
        unzip \
        wget \
        git \
    && python3 -m venv /opt/renpy-tools \
    && /opt/renpy-tools/bin/pip install --no-cache-dir --require-hashes -r /tmp/python-tools-requirements.txt \
    && ln -s /opt/renpy-tools/bin/unrpa /usr/local/bin/unrpa \
    && curl -fsSL --retry 5 --retry-delay 3 --retry-all-errors --connect-timeout 15 "https://github.com/CensoredUsername/unrpyc/archive/refs/tags/v${UNRPYC_VERSION}.tar.gz" -o /tmp/unrpyc.tar.gz \
    && echo "${UNRPYC_SHA256}  /tmp/unrpyc.tar.gz" | sha256sum -c - \
    && mkdir -p /opt/unrpyc \
    && tar -xzf /tmp/unrpyc.tar.gz --strip-components=1 -C /opt/unrpyc \
    && chmod 0755 /opt/unrpyc/unrpyc.py \
    && ln -s /opt/unrpyc/unrpyc.py /usr/local/bin/unrpyc \
    && rm /tmp/unrpyc.tar.gz \
    && ( \
        arch="$(dpkg --print-architecture)" \
        && case "$arch" in \
            amd64) bun_target="bun-linux-x64-baseline"; bun_sha256="$BUN_LINUX_X64_BASELINE_SHA256" ;; \
            arm64) bun_target="bun-linux-aarch64"; bun_sha256="$BUN_LINUX_AARCH64_SHA256" ;; \
            *) echo "Unsupported architecture for Bun: $arch" >&2; exit 1 ;; \
        esac \
        && curl -fsSL --retry 5 --retry-delay 3 --retry-all-errors --connect-timeout 15 "https://github.com/oven-sh/bun/releases/download/bun-v${BUN_VERSION}/${bun_target}.zip" -o /tmp/bun.zip \
        && echo "${bun_sha256}  /tmp/bun.zip" | sha256sum -c - \
        && unzip -q /tmp/bun.zip -d /tmp/bun \
        && install -m 0755 "/tmp/bun/${bun_target}/bun" /usr/local/bin/bun \
        && rm -rf /tmp/bun /tmp/bun.zip \
        && bun --version \
    ) \
    && ( \
        arch="$(dpkg --print-architecture)" \
        && case "$arch" in \
            amd64) butler_arch="amd64"; butler_sha256="$BUTLER_LINUX_AMD64_SHA256" ;; \
            arm64) butler_arch="arm64"; butler_sha256="$BUTLER_LINUX_ARM64_SHA256" ;; \
            *) echo "Unsupported architecture for butler: $arch" >&2; exit 1 ;; \
        esac \
        && curl -fsSL --retry 5 --retry-delay 3 --retry-all-errors --connect-timeout 15 "https://github.com/itchio/butler/releases/download/v${BUTLER_VERSION}/butler-linux-${butler_arch}.zip" -o /tmp/butler.zip \
        && echo "${butler_sha256}  /tmp/butler.zip" | sha256sum -c - \
        && unzip -q /tmp/butler.zip -d /tmp/butler-extract \
        && mkdir -p /opt/butler \
        && cp -a "/tmp/butler-extract/linux-${butler_arch}/." /opt/butler/ \
        && chmod 0755 /opt/butler/butler \
        && ln -sf /opt/butler/butler /usr/local/bin/butler \
        && rm -rf /tmp/butler-extract /tmp/butler.zip \
        && butler -V \
    ) \
    && curl -fsSL --retry 5 --retry-delay 3 --retry-all-errors --connect-timeout 15 "https://github.com/mlocati/install-php-extensions/releases/download/${INSTALL_PHP_EXTENSIONS_VERSION}/install-php-extensions" -o /tmp/install-php-extensions \
    && echo "${INSTALL_PHP_EXTENSIONS_SHA256}  /tmp/install-php-extensions" | sha256sum -c - \
    && install -m 0755 /tmp/install-php-extensions /usr/local/bin/install-php-extensions \
    && rm -f /tmp/install-php-extensions \
    && install-php-extensions \
        bcmath \
        bz2 \
        exif \
        gd \
        intl \
        mbstring \
        opcache \
        pcntl \
        pdo_mysql \
        pdo_pgsql \
        pgsql \
        sockets \
        zip \
    && install-php-extensions --unsupported-extensions=force 'redis:^6.4@RC' \
    && cp ${PHP_INI_DIR}/php.ini-production ${PHP_INI_DIR}/php.ini


# Copy storage directory
COPY --chown=www-data:www-data storage /app/storage

# Copy configuration files
COPY docker/app/php.ini ${PHP_INI_DIR}/conf.d/99-octane.ini
COPY docker/app/supervisor /etc/supervisor/conf.d/
COPY docker/app/Caddyfile /etc/caddy/Caddyfile

# Copy entrypoint script
COPY docker/app/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

# Set permissions and clean up
RUN apt-get -y autoremove \
    && apt-get clean \
    && docker-php-source delete \
    && mkdir -p /var/log/caddy \
    && rm -rf /var/lib/apt/lists/* /tmp/* /var/tmp/* \
    && rm -f /var/log/lastlog /var/log/faillog \
    && chown -R --from=root:root www-data:www-data /app

ENTRYPOINT ["/entrypoint.sh"]
