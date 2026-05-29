<?php
declare(strict_types=1);

namespace Lwr;

/**
 * .env ファイルを読み込んで $_ENV / getenv に反映する最小パーサ。
 *
 * 既存の Config::fromEnv() は getenv() / $_ENV を読む設計なので、
 * CLI実行(bin/export.php)時に .env をロードしておけば Config がそのまま使える。
 *
 * Docker(php-fpm)経由では env_file で環境変数が既に入るため不要だが、
 * cron や手動CLI実行・WSLでの動作確認時にシェル変数が揮発する問題への対策。
 *
 * 外部ライブラリ(vlucas/phpdotenv等)に依存しない方針。
 *
 * 仕様:
 * - `KEY=VALUE` 形式の行を読む
 * - `#` で始まる行、空行は無視
 * - 値の前後の空白はトリム
 * - 値を囲む " または ' は剥がす
 * - 既に環境変数が設定済みのキーは上書きしない(overwrite=false がデフォルト)
 */
final class EnvLoader
{
    /**
     * .env を読み込む。
     *
     * @param string $path      .env ファイルのパス
     * @param bool   $overwrite true の場合、既存の環境変数も上書きする
     * @return bool true=読み込み成功, false=ファイルが存在しない
     */
    public static function load(string $path, bool $overwrite = false): bool
    {
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return false;
        }

        foreach ($lines as $line) {
            $line = trim($line);

            // コメント行・空行をスキップ
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            // KEY=VALUE 形式でなければスキップ
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }

            $key   = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));

            if ($key === '') {
                continue;
            }

            // 値を囲むクオートを剥がす
            $value = self::stripQuotes($value);

            // 既存の環境変数を尊重(overwrite=false の場合)
            if (!$overwrite && (getenv($key) !== false || isset($_ENV[$key]))) {
                continue;
            }

            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        return true;
    }

    /**
     * 値を囲む " または ' を1組だけ剥がす。
     */
    private static function stripQuotes(string $value): string
    {
        if (strlen($value) >= 2) {
            $first = $value[0];
            $last  = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                return substr($value, 1, -1);
            }
        }
        return $value;
    }
}
