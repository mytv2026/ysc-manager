#!/usr/bin/env bash
cd "$(dirname "$0")" || exit 1
PORT="${1:-8080}"

if ! command -v php >/dev/null 2>&1; then
  echo "未找到 php。请先安装：apt install php-cli php-curl php-mbstring  或  opkg install php8 php8-cgi php8-mod-curl php8-mod-mbstring"
  exit 1
fi

IP=$(ip route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src") print $(i+1)}')
[ -z "$IP" ] && IP=$(hostname -I 2>/dev/null | awk '{print $1}')

echo
echo "  ============================================"
echo "    影视仓管理台"
echo "  ============================================"
echo "    本机访问:   http://127.0.0.1:${PORT}/manager.php"
[ -n "$IP" ] && echo "    局域网访问: http://${IP}:${PORT}/manager.php"
echo "    激活页:     http://127.0.0.1:${PORT}/activate.php"
echo
echo "    首次打开会让你创建管理员账号。"
echo "    Ctrl+C 停止服务。"
echo "  ============================================"
echo

php -S 0.0.0.0:"${PORT}"
