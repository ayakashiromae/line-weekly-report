<?php
/**
 * LINE Webhook 受信エンドポイント。
 *
 * 責務:
 *  1) 生Bodyの取得
 *  2) 署名検証(X-Line-Signature)
 *  3) JSONパース
 *  4) WebhookParserで保存対象だけ抽出
 *  5) GroupRepository で groups テーブル自動登録(a-3方針)
 *  6) MessageRepository で chat_logs に INSERT(重複は OR IGNORE)
 *  7) 200 OK を返す(LINE側のタイムアウト/再送対策で常に200を返す方針)
 *
 * セキュリティ:
 *  - 署名検証失敗時のみ 403 を返す
 *  - JSON不正等の処理エラーでも、署名さえ正しければ 200(LINEに再送させない)
 *    -> ただしログには WARN/ERROR を残す
 */
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Lwr\Config;
use Lwr\Database;
use Lwr\GroupRepository;
use Lwr\LineSignatureVerifier;
use Lwr\Logger;
use Lwr\MessageRepository;
use Lwr\WebhookParser;

// 全例外を捕捉してログ + 500を返す(ただしLINEへの500応答は再送を招くので
// 致命的な内部エラー時のみ。署名検証以降は基本200を返す方針)
set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$logger = new Logger(logPath: '/data/webhook.log');

try {
    $config = Config::fromEnv();
} catch (Throwable $e) {
    $logger->error('Config load failed', ['error' => $e->getMessage()]);
    http_response_code(500);
    echo json_encode(['error' => 'config_error']);
    exit;
}

// 1) 生Body取得
$rawBody = file_get_contents('php://input');
if ($rawBody === false) {
    $logger->error('Failed to read request body');
    http_response_code(400);
    echo json_encode(['error' => 'cannot_read_body']);
    exit;
}

// 2) 署名検証
$signature = $_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '';
$verifier = new LineSignatureVerifier($config->lineChannelSecret);
if (!$verifier->verify($rawBody, $signature)) {
    $logger->warning('Signature verification failed', [
        'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? '',
        'has_signature' => $signature !== '',
    ]);
    http_response_code(403);
    echo json_encode(['error' => 'invalid_signature']);
    exit;
}

// 3) JSONパース
try {
    $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    $logger->error('JSON parse failed', ['error' => $e->getMessage()]);
    // 署名は正しいので200(LINEに再送させない)
    http_response_code(200);
    echo json_encode(['status' => 'json_invalid']);
    exit;
}

// 4) パース
$parser = new WebhookParser();
$result = $parser->parse($payload);
$messages = $result['messages'];
$skipped = $result['skipped'];

if (!empty($skipped)) {
    $logger->info('Some events skipped', ['skipped' => $skipped]);
}

// 5)+6) DB保存
try {
    $pdo = Database::connect($config->dbPath);
    $groupRepo = new GroupRepository($pdo);
    $messageRepo = new MessageRepository($pdo);

    $saved = 0;
    $duplicated = 0;
    $newGroups = 0;

    $pdo->beginTransaction();
    foreach ($messages as $msg) {
        if ($groupRepo->ensureExists($msg->groupId)) {
            $newGroups++;
            $logger->info('New group registered', ['group_id' => $msg->groupId]);
        }
        if ($messageRepo->save($msg)) {
            $saved++;
        } else {
            $duplicated++;
        }
    }
    $pdo->commit();

    $logger->info('Webhook processed', [
        'received'     => count($messages),
        'saved'        => $saved,
        'duplicated'   => $duplicated,
        'new_groups'   => $newGroups,
        'skipped_count'=> count($skipped),
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $logger->error('DB save failed', ['error' => $e->getMessage()]);
    // 署名は正しいので200(LINEに再送させない、再送されてもどうせ失敗する)
}

http_response_code(200);
echo json_encode(['status' => 'ok']);
