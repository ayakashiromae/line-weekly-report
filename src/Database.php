<?php
declare(strict_types=1);

namespace Lwr;

/**
 * PDOインスタンス生成のファクトリ。
 * テスト時はin-memory(:memory:)も指定可能。
 */
final class Database
{
    public static function connect(string $dbPath): \PDO
    {
        $dsn = $dbPath === ':memory:' ? 'sqlite::memory:' : "sqlite:{$dbPath}";
        $pdo = new \PDO($dsn);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        // 外部キー制約有効化(SQLiteはデフォルトOFF)
        $pdo->exec('PRAGMA foreign_keys = ON');
        return $pdo;
    }

    /**
     * テスト用: in-memory DBにマイグレーション適用済みのPDOを返す。
     * `*_up.sql` のみを連番順に適用する(_down.sql は無視)。
     */
    public static function connectInMemoryWithMigrations(string $migrationsDir): \PDO
    {
        $pdo = self::connect(':memory:');
        $files = glob($migrationsDir . '/*_up.sql');
        sort($files);
        foreach ($files as $file) {
            $pdo->exec(file_get_contents($file));
        }
        return $pdo;
    }
}
