<?php
/**
 * iPhoneヘルスケアデータ受信エンドポイント。
 *
 * 認証: ヘッダ X-Health-Token と .env HEALTH_API_TOKEN を hash_equals で比較
 * 入力: JSON
 *   {
 *     "user_alias": "shiromae",
 *     "recorded_date": "2026-05-27",
 *     "metrics": { "sleep_hours": 7.5, "steps": 8243, ... }
 *   }
 * 応答: 200 + {"status":"ok","id":<挿入ID>} / 401 / 400
 */
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Lwr\Config;
use Lwr\Database;
use Lwr\HealthMetricsRepository;
use Lwr\HealthPayloadValidator;
use Lwr\SleepAnalyzer;
use Lwr\Logger;

set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$logger = new Logger(logPath: '/data/health.log');

// Config
try {
    $config = Config::fromEnv();
} catch (Throwable $e) {
    $logger->error('Config load failed', ['error' => $e->getMessage()]);
    http_response_code(500);
    echo json_encode(['error' => 'config_error']);
    exit;
}

// HEALTH_API_TOKEN 設定確認(未設定はサーバ側ミス)
if ($config->healthApiToken === '') {
    $logger->error('HEALTH_API_TOKEN not set');
    http_response_code(500);
    echo json_encode(['error' => 'server_misconfigured']);
    exit;
}

// メソッド確認
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

// 認証
$providedToken = $_SERVER['HTTP_X_HEALTH_TOKEN'] ?? '';
if (!hash_equals($config->healthApiToken, $providedToken)) {
    $logger->warning('Auth failed', [
        'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? '',
        'has_token' => $providedToken !== '',
    ]);
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized']);
    exit;
}

// Body読み込み
$rawBody = file_get_contents('php://input');
if ($rawBody === false || $rawBody === '') {
    $logger->error('Empty body');
    http_response_code(400);
    echo json_encode(['error' => 'empty_body']);
    exit;
}

// JSON parse
try {
    $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    $logger->error('JSON parse failed', ['error' => $e->getMessage()]);
    http_response_code(400);
    echo json_encode(['error' => 'invalid_json']);
    exit;
}

// バリデーション
$validator = new HealthPayloadValidator();
$result = $validator->validate($payload);
if (!$result['ok']) {
    $logger->warning('Validation failed', ['errors' => $result['errors']]);
    http_response_code(400);
    echo json_encode(['error' => 'validation_failed', 'detail' => $result['errors']]);
    exit;
}

// DB保存
try {
    $pdo = Database::connect($config->dbPath);
    $repo = new HealthMetricsRepository($pdo);

    $data = $result['data'];

    // sleep_raw があれば SleepAnalyzer で集計して metrics に統合
    $metrics = $data['metrics'];
    if (!empty($data['sleep_raw'])) {
        $analyzer = new SleepAnalyzer($logger);
        $sleepMetrics = $analyzer->analyze($data['sleep_raw'], $data['recorded_date']);
        if (!empty($sleepMetrics)) {
            // 睡眠集計を metrics にマージ(既存キーがあれば集計値を優先)
            $metrics = array_merge($metrics, $sleepMetrics);
        } else {
            $logger->warning('sleep_raw provided but analysis yielded no metrics', [
                'user_alias'    => $data['user_alias'],
                'recorded_date' => $data['recorded_date'],
            ]);
        }
    }

    $ok = $repo->save($data['user_alias'], $data['recorded_date'], $metrics);

    if (!$ok) {
        throw new RuntimeException('save returned false');
    }

    $logger->info('Health metrics saved', [
        'user_alias'    => $data['user_alias'],
        'recorded_date' => $data['recorded_date'],
        'keys'          => array_keys($metrics),
    ]);

    http_response_code(200);
    echo json_encode(['status' => 'ok']);
} catch (Throwable $e) {
    $logger->error('DB save failed', ['error' => $e->getMessage()]);
    http_response_code(500);
    echo json_encode(['error' => 'db_error']);
}
