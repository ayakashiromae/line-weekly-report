<?php
/**
 * 簡易ユニットテストランナー(PHPUnit未導入の段階で動かす用)。
 *
 * Usage:
 *   docker compose exec php php /var/www/html/../tests/run_unit_tests.php
 *
 * 全テストPASSなら exit 0、いずれか失敗なら exit 1。
 */
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Lwr\Database;
use Lwr\GroupRepository;
use Lwr\LineSignatureVerifier;
use Lwr\MessageRepository;
use Lwr\ParsedMessage;
use Lwr\WebhookParser;

// ----------------------------------------------------------------------
// 簡易アサート
// ----------------------------------------------------------------------
$tests = [];
$failures = [];

function test(string $name, callable $fn): void {
    global $tests, $failures;
    try {
        $fn();
        $tests[] = ['name' => $name, 'status' => 'PASS'];
        echo "  ✅ {$name}\n";
    } catch (Throwable $e) {
        $tests[] = ['name' => $name, 'status' => 'FAIL'];
        $failures[] = ['name' => $name, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()];
        echo "  ❌ {$name}: {$e->getMessage()}\n";
    }
}

function assertEquals(mixed $expected, mixed $actual, string $msg = ''): void {
    if ($expected !== $actual) {
        $exp = var_export($expected, true);
        $act = var_export($actual, true);
        throw new AssertionError("{$msg} expected={$exp}, actual={$act}");
    }
}

function assertTrue(bool $cond, string $msg = ''): void {
    if (!$cond) {
        throw new AssertionError("{$msg} expected true, got false");
    }
}

function assertFalse(bool $cond, string $msg = ''): void {
    if ($cond) {
        throw new AssertionError("{$msg} expected false, got true");
    }
}

// ----------------------------------------------------------------------
// LineSignatureVerifier
// ----------------------------------------------------------------------
echo "\n## LineSignatureVerifier\n";

test('正しい署名を検証できる', function () {
    $secret = 'test_channel_secret_12345';
    $body = '{"events":[]}';
    $sig = base64_encode(hash_hmac('sha256', $body, $secret, true));
    $v = new LineSignatureVerifier($secret);
    assertTrue($v->verify($body, $sig));
});

test('間違った署名を弾く', function () {
    $secret = 'test_channel_secret_12345';
    $body = '{"events":[]}';
    $v = new LineSignatureVerifier($secret);
    assertFalse($v->verify($body, 'invalid_signature_xxxxx'));
});

test('空署名を弾く', function () {
    $v = new LineSignatureVerifier('test_secret');
    assertFalse($v->verify('{"events":[]}', ''));
});

test('Bodyを改竄すると検証失敗', function () {
    $secret = 'test_channel_secret_12345';
    $original = '{"events":[]}';
    $tampered = '{"events":[{"hacked":true}]}';
    $sig = base64_encode(hash_hmac('sha256', $original, $secret, true));
    $v = new LineSignatureVerifier($secret);
    assertFalse($v->verify($tampered, $sig));
});

test('空シークレットでコンストラクタが例外', function () {
    try {
        new LineSignatureVerifier('');
        throw new Exception('例外が投げられなかった');
    } catch (InvalidArgumentException $e) {
        // OK
    }
});

// ----------------------------------------------------------------------
// WebhookParser
// ----------------------------------------------------------------------
echo "\n## WebhookParser\n";

$fixturesDir = __DIR__ . '/fixtures';
$loadFixture = fn(string $name) => json_decode(file_get_contents("{$fixturesDir}/{$name}"), true);

test('text/groupイベントを抽出', function () use ($loadFixture) {
    $parser = new WebhookParser();
    $result = $parser->parse($loadFixture('sample_text.json'));
    assertEquals(1, count($result['messages']));
    $msg = $result['messages'][0];
    assertEquals('01TESTEVENT00000000000001', $msg->webhookEventId);
    assertEquals('Ca56f94637cTESTGROUP01', $msg->groupId);
    assertEquals('U4af4980629TESTUSER01', $msg->userId);
    assertEquals('【楽天】3500円 Amazon', $msg->messageText);
    assertEquals(null, $msg->quotedMessageId);
    assertEquals(1747800000000, $msg->lineTimestamp);
});

test('stickerイベントを除外', function () use ($loadFixture) {
    $parser = new WebhookParser();
    $result = $parser->parse($loadFixture('sample_sticker.json'));
    assertEquals(0, count($result['messages']));
    assertEquals(1, count($result['skipped']));
});

test('個人チャット(source.type=user)を除外', function () use ($loadFixture) {
    $parser = new WebhookParser();
    $result = $parser->parse($loadFixture('sample_personal_chat.json'));
    assertEquals(0, count($result['messages']));
    assertEquals(1, count($result['skipped']));
});

test('混在イベントからtextだけ抽出', function () use ($loadFixture) {
    $parser = new WebhookParser();
    $result = $parser->parse($loadFixture('sample_mixed.json'));
    assertEquals(2, count($result['messages']));
    assertEquals(1, count($result['skipped'])); // stickerが1件スキップ
    // 2件目は quotedMessageId が入っているはず
    $second = $result['messages'][1];
    assertEquals('468789577898262541', $second->quotedMessageId);
});

test('events配列がない場合', function () {
    $parser = new WebhookParser();
    $result = $parser->parse(['destination' => 'xxx']);
    assertEquals(0, count($result['messages']));
});

// ----------------------------------------------------------------------
// MessageRepository + GroupRepository (in-memory SQLite)
// ----------------------------------------------------------------------
echo "\n## Repository (in-memory SQLite)\n";

$migrationsDir = __DIR__ . '/../migrations';

test('chat_logs に INSERT できる', function () use ($migrationsDir) {
    $pdo = Database::connectInMemoryWithMigrations($migrationsDir);
    $repo = new MessageRepository($pdo);
    $msg = new ParsedMessage(
        webhookEventId: 'evt_001',
        groupId: 'G_TEST',
        userId: 'U_TEST',
        messageText: 'こんにちは',
        quotedMessageId: null,
        lineTimestamp: 1747800000000,
    );
    assertTrue($repo->save($msg));
    assertEquals(1, $repo->countAll());
});

test('同一 webhook_event_id は重複扱い(INSERT OR IGNORE)', function () use ($migrationsDir) {
    $pdo = Database::connectInMemoryWithMigrations($migrationsDir);
    $repo = new MessageRepository($pdo);
    $msg = new ParsedMessage(
        webhookEventId: 'evt_dup',
        groupId: 'G_TEST',
        userId: 'U_TEST',
        messageText: 'first',
        quotedMessageId: null,
        lineTimestamp: 1747800000000,
    );
    $msg2 = new ParsedMessage(
        webhookEventId: 'evt_dup',  // 同じID
        groupId: 'G_TEST',
        userId: 'U_TEST',
        messageText: 'second(再送)',
        quotedMessageId: null,
        lineTimestamp: 1747800001000,
    );
    assertTrue($repo->save($msg));
    assertFalse($repo->save($msg2));  // 重複でスキップ
    assertEquals(1, $repo->countAll());
});

test('未登録グループは自動INSERT(a-3方針)', function () use ($migrationsDir) {
    $pdo = Database::connectInMemoryWithMigrations($migrationsDir);
    $grepo = new GroupRepository($pdo);

    assertTrue($grepo->ensureExists('G_NEW'));     // 1回目: 新規
    assertFalse($grepo->ensureExists('G_NEW'));    // 2回目: 既存
    assertEquals('unknown', $grepo->findTemplate('G_NEW'));
});

test('既存グループのtemplateは保護される(自動上書きしない)', function () use ($migrationsDir) {
    $pdo = Database::connectInMemoryWithMigrations($migrationsDir);
    $grepo = new GroupRepository($pdo);

    $grepo->ensureExists('G_COUPLE');
    // 手動で template を couple に変更
    $pdo->exec("UPDATE groups SET extraction_template='couple' WHERE group_id='G_COUPLE'");
    assertEquals('couple', $grepo->findTemplate('G_COUPLE'));

    // 再度ensureExistsしてもtemplateは保持される
    $grepo->ensureExists('G_COUPLE');
    assertEquals('couple', $grepo->findTemplate('G_COUPLE'));
});

test('countByGroup でグループ別件数', function () use ($migrationsDir) {
    $pdo = Database::connectInMemoryWithMigrations($migrationsDir);
    $repo = new MessageRepository($pdo);

    foreach ([
        ['evt_a1', 'G_A'], ['evt_a2', 'G_A'], ['evt_a3', 'G_A'],
        ['evt_b1', 'G_B'], ['evt_b2', 'G_B'],
    ] as [$eid, $gid]) {
        $repo->save(new ParsedMessage(
            webhookEventId: $eid, groupId: $gid, userId: 'U',
            messageText: 't', quotedMessageId: null, lineTimestamp: 1,
        ));
    }
    assertEquals(3, $repo->countByGroup('G_A'));
    assertEquals(2, $repo->countByGroup('G_B'));
});

// ----------------------------------------------------------------------
// 統合テスト: パース→DB保存
// ----------------------------------------------------------------------
echo "\n## Integration (Parser → Repository)\n";

test('mixed.json を流すと text 2件だけ保存される', function () use ($loadFixture, $migrationsDir) {
    $pdo = Database::connectInMemoryWithMigrations($migrationsDir);
    $grepo = new GroupRepository($pdo);
    $mrepo = new MessageRepository($pdo);
    $parser = new WebhookParser();

    $result = $parser->parse($loadFixture('sample_mixed.json'));
    foreach ($result['messages'] as $msg) {
        $grepo->ensureExists($msg->groupId);
        $mrepo->save($msg);
    }
    assertEquals(2, $mrepo->countAll());
    assertEquals('unknown', $grepo->findTemplate('Ca56f94637cTESTGROUP01'));
});

// ----------------------------------------------------------------------
// migrate.php(統合テスト: 実際にコマンド実行)
// ----------------------------------------------------------------------
echo "\n## migrate.php (CLI 統合テスト)\n";

$migrateScript = __DIR__ . '/../migrate.php';
$tmpDb = sys_get_temp_dir() . '/lwr_migrate_test_' . uniqid() . '.db';

function runMigrate(string $script, string $tmpDb, string $cmd = ''): array {
    $envPrefix = "LINE_CHANNEL_SECRET=test DB_PATH={$tmpDb}";
    exec("{$envPrefix} php {$script} {$cmd} 2>&1", $output, $rc);
    return ['rc' => $rc, 'output' => implode("\n", $output)];
}

test('migrate.php up → schema_migrationsに記録', function () use ($migrateScript, $tmpDb) {
    @unlink($tmpDb);
    $r = runMigrate($migrateScript, $tmpDb, 'up');
    assertEquals(0, $r['rc'], 'rc != 0: ' . $r['output']);
    assertTrue(str_contains($r['output'], 'Applying: 001_init ... OK'));

    $pdo = new PDO("sqlite:{$tmpDb}");
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version='001_init'")->fetchColumn();
    assertEquals(1, $cnt);
});

test('migrate.php up 2回目 → 何もしない(idempotent)', function () use ($migrateScript, $tmpDb) {
    $r = runMigrate($migrateScript, $tmpDb, 'up');
    assertEquals(0, $r['rc']);
    assertTrue(str_contains($r['output'], 'Already up-to-date') || str_contains($r['output'], 'No pending'));
});

test('migrate.php down → テーブル削除 + 記録削除', function () use ($migrateScript, $tmpDb) {
    $r = runMigrate($migrateScript, $tmpDb, 'down');
    assertEquals(0, $r['rc'], 'rc != 0: ' . $r['output']);
    assertTrue(str_contains($r['output'], 'Rolling back: 001_init ... OK'));

    $pdo = new PDO("sqlite:{$tmpDb}");
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn();
    assertEquals(0, $cnt);
    // chat_logsテーブルが消えている
    $exists = (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='chat_logs'")->fetchColumn();
    assertEquals(0, $exists);
});

test('migrate.php down (適用済みなし) → nothing to roll back', function () use ($migrateScript, $tmpDb) {
    $r = runMigrate($migrateScript, $tmpDb, 'down');
    assertEquals(0, $r['rc']);
    assertTrue(str_contains($r['output'], 'Nothing to roll back'));
});

test('migrate.php status → pending/applied表示', function () use ($migrateScript, $tmpDb) {
    $r = runMigrate($migrateScript, $tmpDb, 'status');
    assertEquals(0, $r['rc']);
    assertTrue(str_contains($r['output'], '001_init'));
    assertTrue(str_contains($r['output'], 'pending'));
});

test('migrate.php 既存DB(schema_migrations無し)に対する救済機能', function () use ($migrateScript, $tmpDb) {
    @unlink($tmpDb);
    // 旧運用形式のDB を再現: chat_logsだけある、schema_migrationsない
    $pdo = new PDO("sqlite:{$tmpDb}");
    $pdo->exec('CREATE TABLE chat_logs (id INTEGER PRIMARY KEY)');
    unset($pdo);

    $r = runMigrate($migrateScript, $tmpDb, 'status');
    assertEquals(0, $r['rc']);
    assertTrue(str_contains($r['output'], 'Marking 001_init as already applied'));
    assertTrue(str_contains($r['output'], 'applied'));

    @unlink($tmpDb);
});


$passCount = count(array_filter($tests, fn($t) => $t['status'] === 'PASS'));
$failCount = count($failures);

echo "\n" . str_repeat('=', 60) . "\n";
echo "TOTAL: " . count($tests) . " / PASS: {$passCount} / FAIL: {$failCount}\n";
echo str_repeat('=', 60) . "\n";

if ($failCount > 0) {
    echo "\nFailures:\n";
    foreach ($failures as $f) {
        echo "- {$f['name']}: {$f['error']}\n";
    }
    exit(1);
}

echo "\n🎉 All tests passed.\n";
exit(0);
