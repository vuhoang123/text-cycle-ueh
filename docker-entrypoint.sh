#!/bin/sh
set -eu

: "${APP_KEY:?Set APP_KEY using php artisan key:generate --show}"
export APP_URL="${APP_URL:-${RENDER_EXTERNAL_URL:-}}"
: "${APP_URL:?Set APP_URL to the public HTTPS address}"
export DB_URL="${DB_URL:-${DATABASE_URL:-}}"
: "${DB_URL:?Set DB_URL to the PostgreSQL connection URL}"

php <<'PHP'
<?php
$key = getenv('APP_KEY');
$key = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
if ($key === false || strlen($key) !== 32) {
    file_put_contents('php://stderr', "APP_KEY must be a Laravel AES-256 key. Generate it once with key:generate --show.\n");
    exit(1);
}
if (getenv('APP_ENV') === 'production' && parse_url(getenv('APP_URL'), PHP_URL_SCHEME) !== 'https') {
    file_put_contents('php://stderr', "Production APP_URL must use HTTPS.\n");
    exit(1);
}
PHP

case "${PORT:-10000}" in
    ''|*[!0-9]*) echo 'PORT must be numeric.' >&2; exit 1 ;;
esac

if [ "${RENDER:-}" = 'true' ] && [ "${FILESYSTEM_DISK:-local}" = 'local' ]; then
    echo 'Render has ephemeral files. Configure FILESYSTEM_DISK=s3 before deployment.' >&2
    exit 1
fi

if [ "${FILESYSTEM_DISK:-local}" = 's3' ]; then
    : "${AWS_ACCESS_KEY_ID:?Set the private bucket access key}"
    : "${AWS_SECRET_ACCESS_KEY:?Set the private bucket secret key}"
    : "${AWS_BUCKET:?Set the private bucket name}"
    php -r 'require "vendor/autoload.php"; if (!class_exists(League\Flysystem\AwsS3V3\AwsS3V3Adapter::class)) { fwrite(STDERR, "Install league/flysystem-aws-s3-v3 before deploying S3 storage.\n"); exit(1); }'
fi

if [ "${MAIL_MAILER:-log}" = 'smtp' ]; then
    : "${MAIL_HOST:?Set the SMTP host}"
    : "${MAIL_USERNAME:?Set the SMTP login}"
    : "${MAIL_PASSWORD:?Set the SMTP password}"
    : "${MAIL_FROM_ADDRESS:?Set the verified sender address}"
fi

sed -ri "s/^Listen [0-9]+$/Listen ${PORT:-10000}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT:-10000}>/" /etc/apache2/sites-available/000-default.conf

php artisan config:clear --no-interaction
php artisan migrate --force --no-interaction
if [ "${SEED_DATABASE:-false}" = 'true' ]; then
    php artisan db:seed --force --no-interaction
fi
php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan view:cache --no-interaction
chown -R www-data:www-data storage bootstrap/cache

exec "$@"
