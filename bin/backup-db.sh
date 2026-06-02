#!/bin/bash
set -euo pipefail

PROJECT_DIR="/opt/line-weekly-report"
REMOTE="onedrive:shirokake_server/Backups/SQLbak"
RETAIN_DAYS=30
DATE=$(TZ=Asia/Tokyo date +%Y%m%d)
SNAP_NAME="chat_logs_${DATE}.db"
SNAP_PATH="/data/${SNAP_NAME}"
HOST_SNAP="${PROJECT_DIR}/data/${SNAP_NAME}"

cd "$PROJECT_DIR"

notify_fail() {
  local line=$1
  docker compose exec -T -u www-data php php -r '
    require "/var/www/vendor/autoload.php";
    use Lwr\Config; use Lwr\LineMessenger; use Lwr\NotificationService;
    $c = Config::fromEnv();
    $id = getenv("LWR_NOTIFY_USER_ID") ?: null;
    $m = new LineMessenger($c->lineChannelAccessToken);
    $svc = new NotificationService($m, "/data/errors", $id);
    $svc->notifyError("バックアップ処理が line: '"$line"' で失敗しました", [], "DBバックアップ失敗");
  ' || true
}
trap 'notify_fail "$LINENO"' ERR

docker compose exec -T -u www-data php sqlite3 /data/chat_logs.db ".backup '${SNAP_PATH}'"
rclone copy "$HOST_SNAP" "$REMOTE" --no-traverse
rm -f "$HOST_SNAP"
rclone delete "$REMOTE" --min-age "${RETAIN_DAYS}d"

echo "backup OK: ${SNAP_NAME} -> ${REMOTE}"
