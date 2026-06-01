<?php
declare(strict_types=1);

namespace Lwr;

/**
 * health.php エンドポイントが受信するJSONの検証。
 *
 * 期待スキーマ(フラット構造):
 *   {
 *     "user_alias": "shiromae",        // 必須、空文字不可
 *     "recorded_date": "2026-05-27",   // 必須、YYYY-MM-DD形式
 *     "steps": 1503,                   // 任意、metricsとして扱う
 *     "sleep_hours": 7.5,              // 任意、metricsとして扱う
 *     "sleep_raw": "{...}{...}",        // 任意、睡眠生サンプル(SleepAnalyzerで集計、metricsに直接含めない)
 *     ...                              // 予約キー以外は全部metricsへ
 *   }
 *
 * iOSショートカットでネストされた辞書を組むのが煩雑なため、
 * フラット構造を採用。サーバ側で user_alias / recorded_date / sleep_raw を分離して
 * 残りを metrics として保存する。sleep_raw は別途 SleepAnalyzer で解析する。
 */
final class HealthPayloadValidator
{
    /** @var string[] 予約キー(metricsに含めない) */
    private const RESERVED_KEYS = ['user_alias', 'recorded_date', 'sleep_raw'];

    /**
     * @param mixed $payload json_decode済みのデータ
     * @return array{ok: bool, errors: string[], data: ?array}
     */
    public function validate(mixed $payload): array
    {
        $errors = [];

        if (!is_array($payload)) {
            return ['ok' => false, 'errors' => ['payload is not an array'], 'data' => null];
        }

        // user_alias
        $userAlias = $payload['user_alias'] ?? null;
        if (!is_string($userAlias) || $userAlias === '') {
            $errors[] = 'user_alias missing or empty';
        }

        // recorded_date
        $recordedDate = $payload['recorded_date'] ?? null;
        if (!is_string($recordedDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $recordedDate)) {
            $errors[] = 'recorded_date missing or invalid format (expected YYYY-MM-DD)';
        } else {
            [$y, $m, $d] = array_map('intval', explode('-', $recordedDate));
            if (!checkdate($m, $d, $y)) {
                $errors[] = 'recorded_date is not a valid date';
            }
        }

        // 予約キー以外をmetricsとして抽出
        // 数値文字列は数値型に変換する(iOSショートカットからの値は文字列で来るため)
        $metrics = [];
        foreach ($payload as $key => $value) {
            if (in_array($key, self::RESERVED_KEYS, true)) {
                continue;
            }
            $metrics[$key] = self::coerceNumericIfPossible($value);
        }

        // metricsが空でも、sleep_raw があれば許容(睡眠だけ送るケース)
        $sleepRaw = $payload['sleep_raw'] ?? null;
        $hasSleepRaw = is_string($sleepRaw) && $sleepRaw !== '';

        if (empty($metrics) && !$hasSleepRaw) {
            $errors[] = 'no metrics found (need at least one metric key or sleep_raw)';
        }

        if (!empty($errors)) {
            return ['ok' => false, 'errors' => $errors, 'data' => null];
        }

        return [
            'ok' => true,
            'errors' => [],
            'data' => [
                'user_alias'    => $userAlias,
                'recorded_date' => $recordedDate,
                'metrics'       => $metrics,
                'sleep_raw'     => $hasSleepRaw ? $sleepRaw : null,
            ],
        ];
    }

    /**
     * 値が数値文字列であれば数値型(int/float)に変換する。
     * それ以外(既に数値、配列、非数値文字列等)はそのまま返す。
     *
     * iOSショートカットからのJSON POSTでは、HealthKitの数値が文字列として
     * シリアライズされて届くことがあるため、サーバ側で正規化する。
     *
     * 例:
     *   "1503"  → 1503 (int)
     *   "7.5"   → 7.5 (float)
     *   "active" → "active" (そのまま)
     *   1503    → 1503 (そのまま)
     *   ["1503", "0"] → そのまま(配列はクライアント側のバグなので保留)
     */
    private static function coerceNumericIfPossible(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        if (!is_numeric($value)) {
            return $value;
        }
        // 小数点を含むかで int/float を判別
        if (str_contains($value, '.') || str_contains($value, 'e') || str_contains($value, 'E')) {
            return (float)$value;
        }
        return (int)$value;
    }
}
