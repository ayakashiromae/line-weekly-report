<?php
declare(strict_types=1);

namespace Lwr;

/**
 * X API v2 でツイート本文・投稿者情報を取得する。
 *
 * 認証: Bearer Token(App-only authentication)
 * エンドポイント: https://api.x.com/2/tweets/{id}
 *
 * 規約遵守(仕様書 v0.3 セクション6.6.1):
 * - 読み取り専用。書き込みは行わない。
 * - 取得した本文は TweetSummarizer で要約してから保存(原文は長期保存しない)。
 *
 * 2026-05-28 に curl で動作実証済みのリクエストをPHP化したもの。
 */
final class XApiClient
{
    private const ENDPOINT = 'https://api.x.com/2/tweets/';
    private const TIMEOUT_SEC = 15;

    public function __construct(
        private readonly string $bearerToken,
        private readonly ?Logger $logger = null,
    ) {}

    /**
     * ツイートIDから本文等を取得。
     *
     * @param string $tweetId
     * @return array{
     *   ok: bool,
     *   text?: string,
     *   author_name?: string,
     *   author_username?: string,
     *   created_at?: string,
     *   error?: string
     * }
     */
    public function fetchTweet(string $tweetId): array
    {
        if ($this->bearerToken === '') {
            return ['ok' => false, 'error' => 'X_BEARER_TOKEN not configured'];
        }

        $query = http_build_query([
            'tweet.fields' => 'text,author_id,created_at',
            'expansions'   => 'author_id',
            'user.fields'  => 'username,name',
        ]);
        $url = self::ENDPOINT . rawurlencode($tweetId) . '?' . $query;

        $response = $this->httpGet($url);

        if ($response['status'] === 0) {
            $this->logger?->error('X API request failed', ['tweet_id' => $tweetId, 'curl_error' => $response['error']]);
            return ['ok' => false, 'error' => 'network error: ' . $response['error']];
        }

        $data = json_decode($response['body'], true);

        if ($response['status'] !== 200 || !is_array($data)) {
            $detail = is_array($data) ? ($data['detail'] ?? $data['title'] ?? 'unknown') : 'invalid json';
            $this->logger?->warning('X API non-200', ['tweet_id' => $tweetId, 'status' => $response['status'], 'detail' => $detail]);
            return ['ok' => false, 'error' => "HTTP {$response['status']}: {$detail}"];
        }

        // 削除済みツイート等で data が無い場合
        if (!isset($data['data']['text'])) {
            return ['ok' => false, 'error' => 'tweet not found or deleted'];
        }

        // 投稿者情報(expansions の users[0])
        $authorName = '';
        $authorUsername = '';
        if (isset($data['includes']['users'][0])) {
            $authorName = $data['includes']['users'][0]['name'] ?? '';
            $authorUsername = $data['includes']['users'][0]['username'] ?? '';
        }

        return [
            'ok'              => true,
            'text'            => $data['data']['text'],
            'author_name'     => $authorName,
            'author_username' => $authorUsername,
            'created_at'      => $data['data']['created_at'] ?? '',
        ];
    }

    /**
     * 共通HTTP GET(Bearer認証)。
     *
     * @return array{status:int, body:string, error:string}
     */
    private function httpGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $this->bearerToken],
            CURLOPT_TIMEOUT        => self::TIMEOUT_SEC,
            CURLOPT_FAILONERROR    => false,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        return [
            'status' => $body === false ? 0 : $status,
            'body'   => $body === false ? '' : (string)$body,
            'error'  => $error,
        ];
    }
}
