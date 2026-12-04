#!/bin/sh
set -e

PORT="${PORT:-8080}"

sed -ri "s/^Listen 80$/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/:80>/:${PORT}>/" /etc/apache2/sites-available/000-default.conf
echo "ServerName localhost" > /etc/apache2/conf-available/servername.conf
a2enconf servername >/dev/null 2>&1 || true

mkdir -p /var/www/html/data/lines \
         /var/www/html/data/files/jars \
         /var/www/html/data/files/py \
         /var/www/html/data/files/logo \
         /var/www/html/data/files/wallpapers \
         /var/www/html/data/calls
chown -R www-data:www-data /var/www/html/data
chmod -R 775 /var/www/html/data

echo "影视仓管理台 -> http://0.0.0.0:${PORT}/manager.php"
exec "$@"
