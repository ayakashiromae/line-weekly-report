<?php
header('Content-Type: text/html; charset=utf-8');

$phpVersion = phpversion();
$now = date('Y-m-d H:i:s');
$tz = date_default_timezone_get();
$sqliteAvailable = extension_loaded('pdo_sqlite') ? '✅ 利用可能' : '❌ 未インストール';
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <title>LINE週次レポートシステム - Health Check (職場PC)</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            max-width: 600px;
            margin: 40px auto;
            padding: 20px;
            line-height: 1.6;
        }
        h1 { color: #00B900; border-bottom: 2px solid #00B900; padding-bottom: 8px; }
        table { width: 100%; border-collapse: collapse; margin-top: 16px; }
        th, td { text-align: left; padding: 8px; border-bottom: 1px solid #eee; }
        th { width: 40%; color: #666; font-weight: normal; }
        .ok { color: #00B900; font-weight: bold; }
        .footer { margin-top: 24px; color: #999; font-size: 12px; }
    </style>
</head>
<body>
    <h1>🎉 LINE週次レポートシステム(職場PC版)</h1>
    <p class="ok">Nginx + PHP + Docker、すべて稼働中。タスク完了!</p>

    <table>
        <tr><th>PHPバージョン</th><td><?= htmlspecialchars($phpVersion) ?></td></tr>
        <tr><th>現在時刻</th><td><?= htmlspecialchars($now) ?></td></tr>
        <tr><th>タイムゾーン</th><td><?= htmlspecialchars($tz) ?></td></tr>
        <tr><th>SQLite PDO</th><td><?= $sqliteAvailable ?></td></tr>
        <tr><th>サーバー</th><td><?= htmlspecialchars($_SERVER['SERVER_SOFTWARE'] ?? '') ?></td></tr>
        <tr><th>ホスト</th><td><?= htmlspecialchars(gethostname()) ?></td></tr>
    </table>

    <p class="footer">クルーくんと殿の協働の証。 by Claude × しろまえ(職場PC)</p>
</body>
</html>
