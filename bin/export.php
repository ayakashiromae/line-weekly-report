<?php
declare(strict_types=1);

/**
 * 週次レポート生成のエントリポイント。
 * cron から週1回起動される想定。
 *
 * 使い方:
 *   php bin/export.php [週開始日 YYYY-MM-DD] [週終了日 YYYY-MM-DD]
 *   引数省略時は「先週の月曜〜日曜」を自動計算。
 *
 * 環境変数(.env):
 *   ANTHROPIC_API_KEY, X_BEARER_TOKEN, YOUTUBE_API_KEY,
 *   LINE_CHANNEL_ACCESS_TOKEN, DB_PATH,
 *   LWR_GROUP_ID            … 対象LINEグループID
 *   LWR_MEMBER_ALIASES      … カンマ区切りのメンバーalias(例: "しろまえ,かけ")
 *   LWR_NOTIFY_USER_ID      … 失敗通知先のLINE userId(任意)
 *   LWR_VAULT_REPORT_DIR    … 週次レポート出力先
 *   LWR_VAULT_DATA_DIR      … データノートのディレクトリ
 *   LWR_ERROR_LOG_DIR       … エラーログ出力先(default: /data/errors)
 *   CLAUDE_MODEL            … 使用モデル(default: claude-sonnet-4-6)
 */

require __DIR__ . '/../src/EnvLoader.php';
require __DIR__ . '/../src/Config.php';
require __DIR__ . '/../src/Database.php';
require __DIR__ . '/../src/Logger.php';
require __DIR__ . '/../src/ChatLogAggregator.php';
require __DIR__ . '/../src/HealthMetricsAggregator.php';
require __DIR__ . '/../src/UrlExtractor.php';
require __DIR__ . '/../src/XApiClient.php';
require __DIR__ . '/../src/YouTubeApiClient.php';
require __DIR__ . '/../src/ClaudeApiClient.php';
require __DIR__ . '/../src/ReportBuilder.php';
require __DIR__ . '/../src/ReportRepository.php';
require __DIR__ . '/../src/LineMessenger.php';
require __DIR__ . '/../src/NotificationService.php';
require __DIR__ . '/../src/ExportRunner.php';

use Lwr\EnvLoader;
use Lwr\Config;
use Lwr\Database;
use Lwr\Logger;
use Lwr\ChatLogAggregator;
use Lwr\HealthMetricsAggregator;
use Lwr\UrlExtractor;
use Lwr\XApiClient;
use Lwr\YouTubeApiClient;
use Lwr\ClaudeApiClient;
use Lwr\ReportBuilder;
use Lwr\ReportRepository;
use Lwr\LineMessenger;
use Lwr\NotificationService;
use Lwr\ExportRunner;

// .env をロード(CLI実行時。Docker env_file 経由なら既存環境変数が優先される)
EnvLoader::load(__DIR__ . '/../.env');

$config = Config::fromEnv();
$logger = new Logger(getenv('LWR_RUN_LOG') ?: null);

// 週の範囲を決定(引数優先、なければ先週の月〜日)
[$weekStart, $weekEnd] = resolveWeekRange($argv);

// 設定値の取得
$groupId       = envOrDie('LWR_GROUP_ID');
$memberAliases = array_filter(array_map('trim', explode(',', getenv('LWR_MEMBER_ALIASES') ?: '')));
$notifyUserId  = getenv('LWR_NOTIFY_USER_ID') ?: null;
$reportDir     = envOrDie('LWR_VAULT_REPORT_DIR');
$dataDir       = envOrDie('LWR_VAULT_DATA_DIR');
$errorLogDir   = getenv('LWR_ERROR_LOG_DIR') ?: '/data/errors';
$model         = getenv('CLAUDE_MODEL') ?: 'claude-sonnet-4-6';

// プロンプトファイル読み込み
$systemPrompt = file_get_contents(__DIR__ . '/../prompts/system_couple.md');
$userPromptTpl = file_get_contents(__DIR__ . '/../prompts/user_couple.tpl');
if ($systemPrompt === false || $userPromptTpl === false) {
    fwrite(STDERR, "prompt files not found\n");
    exit(1);
}

// DB接続
$pdo = Database::connect($config->dbPath);

// 依存組み立て
$logger2 = $logger;
$messenger = new LineMessenger($config->lineChannelAccessToken, $logger2);
$runner = new ExportRunner(
    chatAgg:            new ChatLogAggregator($pdo),
    healthAgg:          new HealthMetricsAggregator($pdo),
    urlExtractor:       new UrlExtractor(),
    xClient:            new XApiClient($config->xBearerToken, $logger2),
    ytClient:           new YouTubeApiClient($config->youtubeApiKey, $logger2),
    claude:             new ClaudeApiClient($config->anthropicApiKey, $logger2, $model),
    builder:            new ReportBuilder(),
    repo:               new ReportRepository($pdo, $reportDir, $dataDir, $logger2),
    notifier:           new NotificationService($messenger, $errorLogDir, $notifyUserId, $logger2),
    messenger:          $messenger,
    logger:             $logger2,
    memberAliases:      $memberAliases,
    systemPrompt:       $systemPrompt,
    userPromptTemplate: $userPromptTpl,
);

$result = $runner->run($groupId, $weekStart, $weekEnd);

if ($result['ok']) {
    echo "OK: {$result['report_path']}\n";
    exit(0);
}
echo "FAILED: {$result['error']}\n";
exit(1);


// ---- ヘルパ関数 ----

/**
 * 週範囲を決定。argv[1], argv[2] があればそれ、なければ先週(月〜日)。
 *
 * @param string[] $argv
 * @return array{0:string,1:string}
 */
function resolveWeekRange(array $argv): array
{
    if (isset($argv[1], $argv[2])
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $argv[1])
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $argv[2])) {
        return [$argv[1], $argv[2]];
    }

    $jst = new \DateTimeZone('Asia/Tokyo');
    $today = new \DateTimeImmutable('now', $jst);
    // 今週の月曜
    $thisMonday = $today->modify('monday this week');
    // 先週の月曜〜日曜
    $lastMonday = $thisMonday->modify('-7 days');
    $lastSunday = $thisMonday->modify('-1 day');
    return [$lastMonday->format('Y-m-d'), $lastSunday->format('Y-m-d')];
}

/**
 * 必須環境変数を取得。無ければ終了。
 */
function envOrDie(string $key): string
{
    $v = getenv($key);
    if ($v === false || $v === '') {
        $v = $_ENV[$key] ?? '';
    }
    if ($v === '') {
        fwrite(STDERR, "Required env not set: {$key}\n");
        exit(1);
    }
    return (string)$v;
}
