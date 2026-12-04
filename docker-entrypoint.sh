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

# 保活：Render 免费实例空闲 15 分钟会休眠并清空磁盘，这里每 4 分钟自访问一次
if [ -n "$RENDER_EXTERNAL_HOSTNAME" ]; then
  (
    while true; do
      sleep 240
      curl -sk -m 30 -o /dev/null "https://${RENDER_EXTERNAL_HOSTNAME}/manager.php" || true
    done
  ) &
  echo "[keepalive] 已启用自访问: https://${RENDER_EXTERNAL_HOSTNAME}/manager.php"
fi

echo "影视仓管理台 -> http://0.0.0.0:${PORT}/manager.php"
exec "$@"
