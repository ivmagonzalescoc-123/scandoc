#!/bin/sh
# Prepares the database, then serves the API on the port the host assigns.
set -e

port="${PORT:-10000}"
sed -ri "s/^Listen .*/Listen $port/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:$port>/" /etc/apache2/sites-available/000-default.conf

php artisan package:discover
php artisan config:cache
php artisan route:cache
php artisan migrate --force
php artisan app:create-first-admin
# Deletes activity older than the privacy policy allows, and unfinished sign-ups.
php artisan model:prune || true
chown -R www-data:www-data storage bootstrap/cache

exec apache2-foreground
