# LINE週次レポートシステム

LINEグループのトーク履歴とiPhoneのヘルスケアデータを蓄積し、週次で Claude API に解析させて自動レポートを生成するシステム。

体調管理(睡眠・活動量・心拍などの客観指標)と、トーク内で話題に出た「食べたい / 行きたい / ほしい」リストの蓄積を、週に一度まとめて出力する。出力先は LINE(簡略版)と Obsidian(詳細版)。

> 個人・夫婦向けの私的な週次レポート自動化を目的とした実装です。実データ・認証情報はリポジトリに含めていません(`.env` および `data/` は除外)。

## できること

- **LINEトーク蓄積**: Webhook で受信したグループのメッセージを SQLite に保存
- **ヘルスケア蓄積**: iPhoneショートカットから送られる健康指標(睡眠ステージ・歩数・安静時心拍・HRV・体重・体脂肪・アクティブエネルギー等)を日次で保存
- **URL展開**: トーク内の X(Twitter)/ YouTube URL を各API で展開し、内容を要約材料に利用
- **週次レポート生成**: 上記を集計し、Claude API で文章化
  - **LINE簡略レポート**: 一週間サマリ + メンバー別の体調一言 + 今週追加リストの件数を、元グループへ Push
  - **Obsidian詳細レポート**: 体調レポート(主観所見 + 客観所見 + ヘルスケアの週間平均/先週比/日別)を Markdown 出力
  - **データノート追記**: 食べたい/行きたい/ほしいを Obsidian のチェックボックス付きリストへ追記

## アーキテクチャ

```
[LINEグループ] ──webhook──┐
                          ├─→ [PHP/Nginx (Docker)] ─→ [SQLite]
[iPhone ショートカット] ──┘         │
   (ヘルスケア → health.php)        │ 週次 cron (export.php)
                                    ▼
              [Claude API] ← 集計データ + URL展開(X / YouTube API)
                                    │
                  ┌─────────────────┼─────────────────┐
                  ▼                 ▼                 ▼
        [LINE簡略レポート]  [Obsidian詳細レポート]  [データノート追記]
          (元グループへ)      (週次レポート.md)    (食べたい/行きたい/ほしい)
```

数値計算(週間平均・先週比)は **サーバ側**で行い、Claude には集計済みの値を渡す(LLMに計算させない方針)。

## 技術スタック

- **言語/実行**: PHP 8.3-fpm-alpine
- **Web**: Nginx
- **DB**: SQLite3 (PDO)
- **外部API**: Claude (Anthropic) / X API v2 / YouTube Data API v3 / LINE Messaging API
- **設計**: PSR-4 オートロード(`Lwr\` → `src/`)、外部ライブラリ非依存(標準拡張のみ)、全クラス `final` + `declare(strict_types=1)`
- **配信先連携**: Obsidian(本番は Obsidian Headless で VPS ⇔ Obsidian Sync)
- **TZ**: Asia/Tokyo

## セットアップ

```bash
# 1. 環境変数準備
cp .env.example .env
# .env を編集して各APIキー等を設定(.env.example のコメント参照)
# ローカルテストだけなら LINE_CHANNEL_SECRET=test_local_secret_xxx 等で動く

# 2. コンテナ起動
docker compose up -d --build

# 3. Composer install(初回のみ)
docker compose exec php composer install

# 4. マイグレーション(001〜003を適用)
docker compose exec php php migrate.php
docker compose exec php php migrate.php status   # 適用状況の確認

# 5. ヘルスチェック
# ブラウザで http://localhost:8080
```

## 週次レポート生成(手動実行)

```bash
# 引数省略時は「先週の月〜日」を自動対象
docker compose exec php php bin/export.php

# 期間を明示する場合
docker compose exec php php bin/export.php 2026-05-18 2026-05-24
```

cron では週1回 `bin/export.php` を実行する想定。

## ローカルテスト

```bash
# ユニットテスト
docker compose exec php php tests/run_unit_tests.php

# Webhook擬似POST
./tests/test_webhook.sh                    # 全フィクスチャ
./tests/test_webhook.sh sample_text.json   # 個別

# DB確認
docker compose exec php sqlite3 /data/chat_logs.db "SELECT * FROM chat_logs;"
docker compose exec php sqlite3 /data/chat_logs.db "SELECT * FROM groups;"
```

### グループのテンプレート設定(運用時)

新規グループは自動で `extraction_template='unknown'` で登録される。夫婦版グループのテンプレートを `couple` に変更:

```bash
docker compose exec php sqlite3 /data/chat_logs.db \
  "UPDATE groups SET extraction_template='couple', group_name='夫婦版' WHERE group_id='<GROUP_ID>';"
```

## ファイル構成

```
line-weekly-report/
├── public/                     # Webルート(Nginx公開)
│   ├── index.php               # ヘルスチェック
│   ├── webhook.php             # LINE Webhook受信
│   └── health.php              # ヘルスケアデータ受信(iPhoneショートカット)
├── src/                        # アプリケーションコード(PSR-4)
│   ├── Config.php / Database.php / Logger.php
│   ├── WebhookParser.php / LineSignatureVerifier.php / ParsedMessage.php
│   ├── MessageRepository.php / GroupRepository.php / HealthMetricsRepository.php
│   ├── HealthPayloadValidator.php / EnvLoader.php
│   ├── ChatLogAggregator.php / HealthMetricsAggregator.php   # 週次集計
│   ├── UrlExtractor.php                                      # X/YouTube URL抽出
│   ├── XApiClient.php / YouTubeApiClient.php / ClaudeApiClient.php
│   ├── ReportBuilder.php                                     # JSON→Markdown整形
│   ├── ReportRepository.php                                  # レポート保存・データノート追記
│   ├── LineMessenger.php / NotificationService.php           # LINE Push・通知
│   └── ExportRunner.php                                      # 週次レポート オーケストレーション
├── bin/
│   └── export.php              # 週次レポート生成エントリポイント(cron)
├── prompts/                    # Claude プロンプト(system/user)
├── migrations/                 # SQLiteマイグレーション(001〜003)
├── tests/                      # ユニットテスト・Webhookフィクスチャ
├── docker/                     # Docker設定(php/Dockerfile, nginx/default.conf)
├── docs/                       # 仕様書
├── data/                       # SQLite + ログ(gitignore)
├── exports/ reports/           # レポート出力(gitignore)
├── composer.json / docker-compose.yml
├── migrate.php                 # マイグレーション実行(up/down/status)
└── .env.example                # 環境変数サンプル(.env は gitignore)
```

## 詳細仕様

`docs/line_weekly_report_spec_v0_4.md` を参照。
