<?php
namespace ReplicaWP;

if (!defined('ABSPATH')) exit;

class DockerGenerator {
public function generate(string $projectDir, array $manifest, array $opts = []): void {
  $phpVer  = $this->phpMajorMinor($manifest['php']['version'] ?? PHP_VERSION);
  $dbImage = 'mariadb:10.6';

  // Safer default than 8080 (avoids LocalWP most of the time)
  $localPort = (int)($opts['local_port'] ?? 8082);

  // Basic validation
  if ($localPort < 1024 || $localPort > 65535) {
    $localPort = 8082;
  }

  // Avoid Chrome blocked/unsafe ports (minimal set; you can expand later)
  $blocked = [10080, 6000, 6666, 6667, 6668, 6669];
  if (in_array($localPort, $blocked, true)) {
    $localPort = 8082;
  }

  $localUrl = "http://localhost:{$localPort}";

  // Ensure folders exist
  @mkdir($projectDir . '/nginx', 0775, true);

  file_put_contents($projectDir . '/docker-compose.yml', $this->compose($dbImage, $localPort));
  file_put_contents($projectDir . '/Dockerfile.php', $this->dockerfilePhp($phpVer, $manifest));
  file_put_contents($projectDir . '/nginx/default.conf', $this->nginxConf());
  file_put_contents($projectDir . '/init.sh', $this->initSh($manifest, $opts));   // 👈 root init
  file_put_contents($projectDir . '/README.md', $this->readme($manifest, $localUrl));

  @chmod($projectDir . '/init.sh', 0755);
}

  private function phpMajorMinor(string $v): string {
    $p = explode('.', $v);
    return ($p[0] ?? '8') . '.' . ($p[1] ?? '2');
  }

private function compose(string $dbImage, int $localPort): string {
  return <<<YAML
services:
  db:
    image: {$dbImage}
    environment:
      MYSQL_DATABASE: wordpress
      MYSQL_USER: wp
      MYSQL_PASSWORD: wp
      MYSQL_ROOT_PASSWORD: root
    volumes:
      - db_data:/var/lib/mysql

  php:
    build:
      context: .
      dockerfile: Dockerfile.php
    volumes:
      - ./wp:/var/www/html
      - ./scripts:/scripts
    depends_on:
      - db

  web:
    image: nginx:alpine
    ports:
      - "{$localPort}:80"
    volumes:
      - ./wp:/var/www/html
      - ./nginx/default.conf:/etc/nginx/conf.d/default.conf:ro
    depends_on:
      - php

volumes:
  db_data:
YAML;
}

private function dockerfilePhp(string $phpVer, array $manifest): string {
  $liveMem = (string)($manifest['php']['ini']['memory_limit'] ?? '128M');
  $liveMem = trim($liveMem) ?: '128M';

  return <<<DOCKER
FROM php:{$phpVer}-fpm

RUN apt-get update && apt-get install -y \\
    libzip-dev libpng-dev libjpeg-dev libfreetype6-dev \\
    libicu-dev libxml2-dev unzip git curl \\
 && docker-php-ext-configure gd --with-freetype --with-jpeg \\
 && docker-php-ext-install -j\$(nproc) mysqli pdo_mysql zip intl gd opcache \\
 && rm -rf /var/lib/apt/lists/*

# ✅ Match live site's memory_limit for runtime
RUN echo "memory_limit={$liveMem}" > /usr/local/etc/php/conf.d/zz-replicawp-runtime.ini

# wp-cli
RUN curl -sSLo /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar \\
 && chmod +x /usr/local/bin/wp

WORKDIR /var/www/html
DOCKER;
}

private function nginxConf(): string {
  return <<<CONF
server {
  listen 80;
  server_name localhost;
  root /var/www/html;
  index index.php index.html;

  access_log /dev/stdout;
  error_log  /dev/stderr notice;

  location / {
    try_files \$uri \$uri/ /index.php?\$args;
  }

  location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;

    # preserve Host header including port
    fastcgi_param HTTP_HOST \$http_host;
    fastcgi_param SERVER_PORT \$server_port;

    fastcgi_pass php:9000;
  }

  client_max_body_size 128M;
}
CONF;
}

private function initSh(array $manifest, array $opts = []): string {
  $liveUrl   = rtrim((string)($manifest['site']['home'] ?? ''), '/');
  $wpVersion = trim((string)($manifest['site']['wp_version'] ?? 'latest')) ?: 'latest';
  $dbPrefix  = (string)($manifest['db']['prefix'] ?? 'wp_');
  $runtimeMem = trim((string)($manifest['php']['ini']['memory_limit'] ?? '128M')) ?: '128M';

  $localPort = (int)($opts['local_port'] ?? 8080);
  if ($localPort < 1024 || $localPort > 65535) $localPort = 8080;

  return
"#!/usr/bin/env bash
set -euo pipefail

WP_PATH=\"/var/www/html\"
LIVE_URL=\"" . addslashes($liveUrl) . "\"
LOCAL_PORT=\"" . addslashes($localPort) . "\"
LOCAL_URL=\"http://localhost:\${LOCAL_PORT}\"
WP_VERSION=\"" . addslashes($wpVersion) . "\"
DB_NAME=\"wordpress\"
DB_USER=\"wp\"
DB_PASS=\"wp\"
DB_HOST=\"db\"
DB_PREFIX=\"" . addslashes($dbPrefix) . "\"

# Runtime PHP memory should match production
RUNTIME_MEM=\"" . addslashes($runtimeMem) . "\"

# Bootstrap memory for wp-cli (download/extract/import)
BOOTSTRAP_MEM=\"512M\"

# Use an array to avoid quoting/word-splitting issues
WPCLI=(php -d memory_limit=\"\${BOOTSTRAP_MEM}\" /usr/local/bin/wp --allow-root --path=\"\${WP_PATH}\")

echo \"Starting containers...\"
docker compose up -d

echo \"Waiting for DB...\"
until docker compose exec -T db mysqladmin ping -uroot -proot --silent; do
  sleep 1
done

echo \"Ensuring WordPress core exists (version: \${WP_VERSION})...\"
if [ ! -f \"\${WP_PATH}/wp-load.php\" ]; then
  if [ \"\${WP_VERSION}\" = \"latest\" ] || [ -z \"\${WP_VERSION}\" ]; then
    docker compose exec -T php \"\${WPCLI[@]}\" core download || true
  else
    docker compose exec -T php \"\${WPCLI[@]}\" core download --version=\"\${WP_VERSION}\" || true
  fi
else
  echo \"WordPress core already present.\"
fi

echo \"Ensuring wp-config.php exists...\"
if [ ! -f \"\${WP_PATH}/wp-config.php\" ]; then
  docker compose exec -T php \"\${WPCLI[@]}\" config create \\
    --dbname=\"\${DB_NAME}\" \\
    --dbuser=\"\${DB_USER}\" \\
    --dbpass=\"\${DB_PASS}\" \\
    --dbhost=\"\${DB_HOST}\" \\
    --dbprefix=\"\${DB_PREFIX}\" \\
    --skip-check
fi

# Force local URL (avoids port stripping / weird redirects)
docker compose exec -T php \"\${WPCLI[@]}\" config set WP_HOME \"\${LOCAL_URL}\" --type=constant || true
docker compose exec -T php \"\${WPCLI[@]}\" config set WP_SITEURL \"\${LOCAL_URL}\" --type=constant || true

DUMP_FILE=\"./db/dump.sql.gz\"
if [ -f \"\${DUMP_FILE}\" ]; then
  echo \"Importing database from \${DUMP_FILE}...\"
  gunzip -c \"\${DUMP_FILE}\" | docker compose exec -T db mysql -uroot -proot \"\${DB_NAME}\"
else
  echo \"No DB dump found at \${DUMP_FILE} — skipping DB import.\"
fi

echo \"Verifying WordPress tables...\"
TABLE_CHECK=\$(docker compose exec -T db mysql -uroot -proot -N -e \"SHOW TABLES LIKE '\${DB_PREFIX}options';\" \"\${DB_NAME}\" || true)

if [ -z \"\${TABLE_CHECK}\" ]; then
  echo \"ERROR: WordPress tables not found after import (prefix: \${DB_PREFIX}).\"
  exit 1
fi

echo \"Rewriting URLs to localhost...\"
docker compose exec -T php \"\${WPCLI[@]}\" search-replace \"\${LIVE_URL}\" \"\${LOCAL_URL}\" --all-tables --precise || true
docker compose exec -T php \"\${WPCLI[@]}\" option update home \"\${LOCAL_URL}\" || true
docker compose exec -T php \"\${WPCLI[@]}\" option update siteurl \"\${LOCAL_URL}\" || true

echo \"ReplicaWP local environment ready.\"
echo \"Open: \${LOCAL_URL}\"
echo \"Runtime PHP memory_limit (matches live): \${RUNTIME_MEM}\"
";
}

private function readme(array $manifest, string $localUrl): string {
  $home = $manifest['site']['home'] ?? '';
  $php  = $manifest['php']['version'] ?? '';

  return <<<MD
# ReplicaWP export

Source site: {$home}  
Detected PHP: {$php}

## Run locally
1) Install Docker Desktop  
2) In this folder, run:
```bash
./init.sh
3) Open {$localUrl} in your browser
MD;
}
}