<?php
declare(strict_types=1);

namespace Lwr;

/**
 * 設定値の不変オブジェクト。
 * 環境変数経由のみ。.envファイルはDockerが$_ENVに展開する想定だが、
 * 念のため独自パーサも備える。
 */
final class Config
{
    public function __construct(
        public readonly string $lineChannelSecret,
        public readonly string $lineChannelAccessToken,
        public readonly string $anthropicApiKey,
        public readonly string $dbPath,
        public readonly string $healthApiToken,
        public readonly string $xBearerToken,
        public readonly string $youtubeApiKey,
    ) {}

    /**
     * 環境変数からConfigを生成。
     * 必須項目が欠けている場合はRuntimeExceptionをthrow。
     * ただしテスト容易性のため、Webhook処理で使う最低限(LINE_CHANNEL_SECRET, DB_PATH)
     * 以外は空文字を許容する。
     */
    public static function fromEnv(): self
    {
        return new self(
            lineChannelSecret: self::env('LINE_CHANNEL_SECRET', required: true),
            lineChannelAccessToken: self::env('LINE_CHANNEL_ACCESS_TOKEN', required: false),
            anthropicApiKey: self::env('ANTHROPIC_API_KEY', required: false),
            dbPath: self::env('DB_PATH', required: true, default: '/data/chat_logs.db'),
            healthApiToken: self::env('HEALTH_API_TOKEN', required: false),
            xBearerToken: self::env('X_BEARER_TOKEN', required: false),
            youtubeApiKey: self::env('YOUTUBE_API_KEY', required: false),
        );
    }

    private static function env(string $key, bool $required, string $default = ''): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? '';
        }
        if ($value === '' && $default !== '') {
            $value = $default;
        }
        if ($value === '' && $required) {
            throw new \RuntimeException("Required environment variable not set: {$key}");
        }
        return (string)$value;
    }
}
