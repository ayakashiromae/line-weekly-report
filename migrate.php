<?php
/**
 * マイグレーション実行スクリプト v2
 *
 * Usage:
 *   docker compose exec --user www-data php php migrate.php          # up と同義
 *   docker compose exec --user www-data php php migrate.php up       # 未適用を全部適用
 *   docker compose exec --user www-data php php migrate.php down     # 直近1件ロールバック
 *   docker compose exec --user www-data php php migrate.php down 2   # 直近2件ロールバック
 *   docker compose exec --user www-data php php migrate.php status   # 適用状況一覧
 *
 * 規約:
 *   - マイグレーションファイルは migrations/NNN_<name>_up.sql と NNN_<name>_down.sql のペア
 *   - schema_migrations テーブルで適用済みを記録(version = "NNN_<name>")
 *
 * 後方互換:
 *   - schema_migrations テーブルが存在しない初回実行時は自動作成
 *   - 既存テーブル(chat_logs等)が既に存在する場合、001_init は適用済みとして記録
 *     (手動運用 → マイグレーション管理への移行時の救済)
 */
declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Lwr\Config;

$migrationsDir = __DIR__ . '/migrations';

// ----------------------------------------------------------------------
// コマンド引数パース
// ----------------------------------------------------------------------
$args = $argv ?? [];
$command = $args[1] ?? 'up';
$arg2 = $args[2] ?? null;

if (!in_array($command, ['up', 'down', 'status'], true)) {
    fwrite(STDERR, "Unknown command: {$command}\n");
    fwrite(STDERR, "Usage: php migrate.php [up|down [N]|status]\n");
    exit(1);
}

// ----------------------------------------------------------------------
// DB接続
// ----------------------------------------------------------------------
$config = Config::fromEnv();
$dbPath = $config->dbPath;

$dataDir = dirname($dbPath);
if (!is_dir($dataDir)) {
    mkdir($dataDir, 0755, true);
}

echo "DB Path: {$dbPath}\n";

$pdo = new PDO("sqlite:{$dbPath}");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// PRAGMAはトランザクション外で実行する必要がある(SQLite制約)
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('PRAGMA journal_mode = WAL');

// ----------------------------------------------------------------------
// schema_migrations テーブル準備
// ----------------------------------------------------------------------
$pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS schema_migrations (
    version TEXT PRIMARY KEY,
    applied_at DATETIME DEFAULT CURRENT_TIMESTAMP
)
SQL);

// ----------------------------------------------------------------------
// 後方互換: 既存運用環境への対応
// schema_migrations が空 かつ chat_logs テーブルが既に存在 → 001_init を適用済みと見なす
// ----------------------------------------------------------------------
$migrationCount = (int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
if ($migrationCount === 0) {
    $existsChatLogs = (int)$pdo->query(
        "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='chat_logs'"
    )->fetchColumn();
    if ($existsChatLogs > 0) {
        echo "  [migration] Detected existing tables. Marking 001_init as already applied.\n";
        $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')
            ->execute(['001_init']);
    }
}

// ----------------------------------------------------------------------
// マイグレーションファイル探索
// ----------------------------------------------------------------------
/**
 * @return array<string, array{up: string, down: ?string}>
 *   version => [up: path, down: path|null]
 */
function discoverMigrations(string $dir): array
{
    $upFiles = glob("{$dir}/*_up.sql");
    sort($upFiles);
    $migrations = [];
    foreach ($upFiles as $upFile) {
        $base = basename($upFile, '_up.sql');  // "001_init"
        $downFile = "{$dir}/{$base}_down.sql";
        $migrations[$base] = [
            'up'   => $upFile,
            'down' => file_exists($downFile) ? $downFile : null,
        ];
    }
    return $migrations;
}

$migrations = discoverMigrations($migrationsDir);

function getAppliedVersions(PDO $pdo): array
{
    $rows = $pdo->query('SELECT version FROM schema_migrations ORDER BY version ASC')
        ->fetchAll(PDO::FETCH_COLUMN);
    return $rows;
}

// ----------------------------------------------------------------------
// コマンド実行
// ----------------------------------------------------------------------
switch ($command) {
    case 'status':
        echo "\n## Migration Status\n";
        $applied = array_flip(getAppliedVersions($pdo));
        if (empty($migrations)) {
            echo "  (no migration files found)\n";
            break;
        }
        foreach ($migrations as $version => $files) {
            $mark = isset($applied[$version]) ? '✅ applied  ' : '⬜ pending  ';
            $hasDown = $files['down'] !== null ? 'down:yes' : 'down:NO ';
            echo "  {$mark} {$version}  ({$hasDown})\n";
        }
        $pending = array_diff(array_keys($migrations), array_keys($applied));
        $orphaned = array_diff(array_keys($applied), array_keys($migrations));
        echo "\nApplied: " . count($applied) . " / Pending: " . count($pending) . "\n";
        if (!empty($orphaned)) {
            echo "WARNING: Applied versions without files: " . implode(', ', $orphaned) . "\n";
        }
        break;

    case 'up':
        $applied = array_flip(getAppliedVersions($pdo));
        $pending = array_diff(array_keys($migrations), array_keys($applied));

        if (empty($pending)) {
            echo "  No pending migrations. Already up-to-date.\n";
            break;
        }

        echo "\n## Applying " . count($pending) . " migration(s)\n";
        foreach ($pending as $version) {
            $upFile = $migrations[$version]['up'];
            echo "  Applying: {$version} ... ";
            $sql = file_get_contents($upFile);
            try {
                // SQLite のDDLはトランザクション可能
                $pdo->beginTransaction();
                $pdo->exec($sql);
                $stmt = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');
                $stmt->execute([$version]);
                $pdo->commit();
                echo "OK\n";
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                echo "FAILED: {$e->getMessage()}\n";
                exit(1);
            }
        }
        echo "All migrations applied.\n";
        break;

    case 'down':
        $steps = (int)($arg2 ?? 1);
        if ($steps < 1) {
            fwrite(STDERR, "down: steps must be positive integer\n");
            exit(1);
        }

        $applied = getAppliedVersions($pdo);
        if (empty($applied)) {
            echo "  Nothing to roll back.\n";
            break;
        }

        // 直近から逆順に
        $toRollback = array_slice(array_reverse($applied), 0, $steps);

        echo "\n## Rolling back " . count($toRollback) . " migration(s)\n";
        foreach ($toRollback as $version) {
            if (!isset($migrations[$version])) {
                echo "  ERROR: {$version} is applied but no migration files found. Skipping.\n";
                continue;
            }
            $downFile = $migrations[$version]['down'];
            if ($downFile === null) {
                echo "  ERROR: {$version} has no _down.sql. Aborting.\n";
                exit(1);
            }
            echo "  Rolling back: {$version} ... ";
            $sql = file_get_contents($downFile);
            try {
                $pdo->beginTransaction();
                $pdo->exec($sql);
                $stmt = $pdo->prepare('DELETE FROM schema_migrations WHERE version = ?');
                $stmt->execute([$version]);
                $pdo->commit();
                echo "OK\n";
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                echo "FAILED: {$e->getMessage()}\n";
                exit(1);
            }
        }
        echo "Rollback complete.\n";
        break;
}
