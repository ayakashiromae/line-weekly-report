<?php
declare(strict_types=1);

namespace Lwr;

/**
 * Claude API(Messages API)を呼び出す。
 *
 * 認証: x-api-key ヘッダ
 * エンドポイント: https://api.anthropic.com/v1/messages
 *
 * 用途: 週次レポートの散文生成。
 * - 推奨モデル: claude-sonnet-4-6(月次レポートのみ opus-4-7 に格上げ可)
 * - temperature: 0.4(構造化出力寄り、わずかに自然さ)
 * - レスポンスはJSON文字列を期待し、パースして返す(structured output)
 *
 * 2026-05-28 に curl で動作実証済み(「クルーくん、接続成功」)のリクエストをPHP化。
 */
final class ClaudeApiClient
{
    private const ENDPOINT = 'https://api.anthropic.com/v1/messages';
    private const API_VERSION = '2023-06-01';
    private const TIMEOUT_SEC = 120; // レポート生成は長め

    public function __construct(
        private readonly string $apiKey,
        private readonly ?Logger $logger = null,
        private readonly string $model = 'claude-sonnet-4-6',
    ) {}

    /**
     * システムプロンプト + ユーザープロンプトを送り、テキスト応答を得る。
     *
     * @param string $systemPrompt
     * @param string $userPrompt
     * @param int    $maxTokens
     * @param float  $temperature
     * @return array{ok: bool, text?: string, usage?: array, error?: string}
     */
    public function complete(
        string $systemPrompt,
        string $userPrompt,
        int $maxTokens = 4096,
        float $temperature = 0.4,
    ): array {
        if ($this->apiKey === '') {
            return ['ok' => false, 'error' => 'ANTHROPIC_API_KEY not configured'];
        }

        $payload = [
            'model'       => $this->model,
            'max_tokens'  => $maxTokens,
            'temperature' => $temperature,
            'system'      => $systemPrompt,
            'messages'    => [
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];

        $response = $this->httpPost(self::ENDPOINT, $payload);

        if ($response['status'] === 0) {
            $this->logger?->error('Claude API request failed', ['curl_error' => $response['error']]);
            return ['ok' => false, 'error' => 'network error: ' . $response['error']];
        }

        $data = json_decode($response['body'], true);

        if ($response['status'] !== 200 || !is_array($data)) {
            $detail = is_array($data) ? ($data['error']['message'] ?? 'unknown') : 'invalid json';
            $this->logger?->warning('Claude API non-200', ['status' => $response['status'], 'detail' => $detail]);
            return ['ok' => false, 'error' => "HTTP {$response['status']}: {$detail}"];
        }

        // content[] から type=text を結合
        $text = '';
        foreach (($data['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'] ?? '';
            }
        }

        if ($text === '') {
            return ['ok' => false, 'error' => 'empty response text'];
        }

        return [
            'ok'    => true,
            'text'  => $text,
            'usage' => $data['usage'] ?? [],
        ];
    }

    /**
     * JSON応答を期待するレポート生成。
     * Claudeの応答からJSON部分を抽出してデコードする。
     * (```json フェンスが付く場合も剥がす)
     *
     * @return array{ok: bool, json?: array, raw?: string, usage?: array, error?: string}
     */
    public function completeJson(
        string $systemPrompt,
        string $userPrompt,
        int $maxTokens = 4096,
        float $temperature = 0.4,
    ): array {
        $result = $this->complete($systemPrompt, $userPrompt, $maxTokens, $temperature);
        if (!$result['ok']) {
            return $result;
        }

        $raw = $result['text'];
        $jsonText = $this->stripCodeFence($raw);
        $decoded = json_decode($jsonText, true);

        if (!is_array($decoded)) {
            $this->logger?->warning('Claude response not valid JSON', ['raw_head' => mb_substr($raw, 0, 200)]);
            return ['ok' => false, 'error' => 'response is not valid JSON', 'raw' => $raw];
        }

        return [
            'ok'    => true,
            'json'  => $decoded,
            'raw'   => $raw,
            'usage' => $result['usage'] ?? [],
        ];
    }

    /**
     * ```json ... ``` のフェンスを剥がす。フェンスが無ければそのまま返す。
     */
    private function stripCodeFence(string $text): string
    {
        $text = trim($text);
        // ```json または ``` で始まるフェンスを除去
        if (preg_match('/^```(?:json)?\s*\n(.*)\n```$/s', $text, $m)) {
            return trim($m[1]);
        }
        return $text;
    }

    /**
     * 共通HTTP POST(JSON)。
     *
     * @param array<string,mixed> $payload
     * @return array{status:int, body:string, error:string}
     */
    private function httpPost(string $url, array $payload): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'x-api-key: ' . $this->apiKey,
                'anthropic-version: ' . self::API_VERSION,
                'content-type: application/json',
            ],
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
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
