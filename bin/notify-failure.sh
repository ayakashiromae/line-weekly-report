#!/bin/bash
# systemd OnFailure から呼ばれる失敗通知。引数=失敗したunit名
UNIT="${1:-unknown}"
cd /opt/line-weekly-report
docker compose exec -T -u www-data php php -r '
require "/var/www/vendor/autoload.php";
use Lwr\Config; use Lwr\LineMessenger; use Lwr\NotificationService;
$c = Config::fromEnv();
$id = getenv("LWR_NOTIFY_USER_ID") ?: null;
$m = new LineMessenger($c->lineChannelAccessToken);
$svc = new NotificationService($m, "/data/errors", $id);
$unit = $argv[1] ?? "unknown";
$svc->notifyError("systemd unit {$unit} が失敗しました。journalctl -u {$unit} で確認してください。", [], "システム障害");
' "$UNIT"
