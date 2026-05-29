# LINE週次レポートシステム 仕様書

**作成日**: 2026-05-20
**バージョン**: v0.4 (Phase 5実装完了、ヘルスケア指標確定、LINE簡略レポート、Obsidian Headless設計)
**ステータス**: Phase 1〜5 実装完了、ローカル疎通確認済み、VPS本番デプロイ前
**作成者**: しろまえ + クルーくん(Claude)

**v0.4 変更点(2026-05-29)**:
- Phase 5(レポート生成側)の実装が完了。新クラス一覧をセクション11.5に追加
- ヘルスケア取得指標を11項目で確定(セクション6.5)。表示名・単位マップをReportBuilderに実装
- LINE簡略レポートの仕様を確定(セクション2「簡易レポート」更新): 送り先=元LINEグループ、内容=一週間サマリ+体調要約+今週追加リスト
- Obsidianリスト管理を「データノート(マスター・チェックボックス消し込み)+ 表示ビュー(Dataview)」の6ノート構成で確定(セクション2.5新設)
- Vault書き込み設計を Obsidian Headless 前提で確定(セクション7): 全機能をVPSに集約、VPS内Vaultローカルコピー ⇔ Obsidian Sync
- VPS確定情報を ConoHa VPS 2GB + ConoHaドメイン に変更(Xserverからの変更理由も明記)
- マイグレーション運用は既存の `migrate.php`(ルート、v2)を正として継続(up/down/status、後方互換の救済ロジック内蔵)
- migration 003(weekly_reports.report_json 追加)を反映

**v0.3 変更点(2026-05-28)**:
- セクション 6.6「外部API連携」を新規追加(X API、YouTube Data API v3)
- セクション 2 に X URL の両ドメイン対応を追加
- セクション 7 を Xserver VPS に更新(v0.4でConoHaに再変更)
- 工程・未決事項の整理

---

## 1. 目的とスコープ

### 目的

LINEグループのトーク履歴を自動的に蓄積し、週次でClaude APIに解析させて以下を出力する。

- **簡易レポート**: LINE Bot経由でグループに自動投稿(目に見える形で習慣化)
- **詳細レポート**: Markdownでサーバーに蓄積(Obsidianに取り込み、長期保管)

加えて、iPhoneのヘルスケアデータを自動収集し、週次レポートの **体調レポート** の客観データとして活用する。

### 第1弾スコープ(夫婦版)

- 対象グループ: しろまえ + かけ + Bot の3者LINEグループ
- 抽出テンプレート: `couple`
- ヘルスケア連携: まずはしろまえ1人分から開始、かけさん導入は合意取得後
- 運用開始目標: 設計確定 + 構築 + 1〜2週運用 → スキル化検討

### 展開予定(将来)

| 用途 | グループ構成 | 抽出テンプレート |
|---|---|---|
| 夫婦版(第1弾) | しろまえ + かけ + Bot | `couple` |
| 会社版 | 業務LINEグループ + Bot | `company` |
| 壁打ち版 | しろまえ + Bot のみ | `task` |

---

## 2. 抽出スキーマ(夫婦版 `couple`)

### 入力(LINEトーク内容の典型例)

- TikTok / YouTube Short の料理URLと「これ食べたい」
- Twitter / X の面白ツイート共有(時に「ここ行きたくない?」付き)
- クレジットカード利用報告(手打ち定型)
- スタンプのやり取り → **抽出対象外**
- 体調報告
- 鳥の写真等 → **抽出対象外**(画像はiPhone共有フォルダ経由)
- ふと思いついたこと

### URLパターン対応(v0.3追加)

LINEトーク内に貼られる URL は以下の複数パターンを許容する:

| プラットフォーム | URLパターン |
|---|---|
| X(旧Twitter) | `https://x.com/{user}/status/{id}` |
| X(古いアプリ生成) | `https://twitter.com/{user}/status/{id}` |
| X 短縮 | `https://t.co/{hash}` (Phase 5以降の検討対象) |
| YouTube | `https://www.youtube.com/watch?v={id}` |
| YouTube Shorts | `https://youtube.com/shorts/{id}` |
| YouTube 短縮 | `https://youtu.be/{id}` |

抽出時の正規表現方針(Phase 5実装時):
```php
// X / Twitter 両ドメイン対応
$xPattern = '|https?://(?:x|twitter)\.com/\w+/status/(\d+)|';
// YouTube 各形式対応
$ytPattern = '|https?://(?:www\.)?youtube\.com/(?:watch\?v=|shorts/)([\w-]+)|';
$ytShortPattern = '|https?://youtu\.be/([\w-]+)|';
```

理由: かけさん側のアプリが古いと `twitter.com` ドメインを生成するため、システム側で両対応する方が運用上適切(かけさんにアプリアップデートを強要しない)。X API のエンドポイントは `api.x.com` 固定で問題ないため、抽出されたツイートIDをそのまま投げれば動作する(2026-05-28に動作実証済み)。

### 入力(ヘルスケア由来データ、v0.2追加 / v0.4で指標確定)

LINEトーク履歴とは別経路で `health_metrics` テーブルに蓄積される客観データ。
iPhoneショートカット(Apple Watch由来)で取得し、`metrics_json` にフラットな連想配列で保存する。

**取得指標(v0.4で11項目に確定)**:

| metricsキー | 日本語名 | 単位 | 双極性障害の体調管理での意味 |
|---|---|---|---|
| `sleep_hours` | 総睡眠時間 | 時間 | 最重要。気分エピソードの最有力前兆(躁=減、うつ=過眠/不眠) |
| `sleep_deep_min` | 深い睡眠 | 分 | 身体回復。質の低下は気分悪化の前兆 |
| `sleep_rem_min` | レム睡眠 | 分 | 記憶整理・精神回復 |
| `sleep_core_min` | コア睡眠 | 分 | 浅いノンレム |
| `sleep_awake_min` | 夜間覚醒 | 分 | 中途覚醒。睡眠の分断指標 |
| `steps` | 歩数 | 歩 | 活動量の代理。躁=増、うつ=減 |
| `resting_hr` | 安静時心拍数 | bpm | 自律神経のベースライン。躁・不安で上昇 |
| `hrv` | 心拍変動 | ms | ストレス・自律神経バランス。低下=不調傾向 |
| `weight_kg` | 体重 | kg | 食欲変動(うつ=過食/拒食)の指標 |
| `body_fat_pct` | 体脂肪率 | % | 同上、体組成変化 |
| `active_energy_kcal` | アクティブエネルギー | kcal | 運動量 |

設計上の重要点:
- **数値計算はサーバ側**(HealthMetricsAggregator)で行い、Claudeには集計済みの値(週間平均・先週比・日別)を渡す。LLMに数値計算させない。
- **指標の増減はコード非依存**: 集計・整形は存在する数値キーを動的に処理するため、ショートカット側で送る指標を変えてもPHPコードの改修は不要(表示名マップに無いキーはキー名のまま表示)。
- **睡眠の数値化はショートカット責務**: HealthKitの睡眠は時刻ペア/ステージ集合で来るため、ショートカット側で「総睡眠時間(時間)」「各ステージ時間(分)」の数値に変換して送る。

Claude API投入時には、トーク履歴 + 同期間のヘルスケア集計データを併せて渡し、**主観的な体調報告**と**客観的指標**の両面から体調レポートを生成する。

### 出力(詳細レポート Markdown)

```markdown
# 週次レポート YYYY-MM-DD 〜 YYYY-MM-DD

## 一週間サマリ
(自由記述、ざっくり3〜5行)

## 体調レポート
### しろまえ
- (主観的体調記述)
- 歩数: 平均◯◯歩/日(ヘルスケア由来)
- 睡眠: 平均◯時間(将来)
### かけ
- (主観的体調記述)
- (ヘルスケア連携導入後、同様に客観データ追記)

## 食べたいものリスト
- [料理名](URL) - 共有日 / 共有者

## 行きたいところリスト
- [場所](URL) - 共有日 / 共有者

## ほしいものリスト
- アイテム名 - 共有日 / 共有者

## クレジットカード利用履歴
| 日付 | カード | 金額 | 用途 |
|------|--------|------|------|
| 5/14 | 楽天 | 3,500 | Amazon |

## その他特記事項
- ...
```

### 出力(簡易レポート LINE投稿用、v0.4で仕様確定)

**送り先**: レポート元のLINEグループ(殿＋かけさん)に Push API で返す(`to` に `group_id` を指定)。

**構成**: ヘッダ + 一週間サマリ + 体調(メンバーごと1行)+ 今週追加リスト(カテゴリ別件数)+ Obsidian誘導。

`ReportBuilder::buildLineSummary()` が `report_json` から生成する。実出力例:

```
📊 週次レポート(5/18〜5/24)

(一週間サマリ。Claude生成のsummaryをそのまま掲載)

【体調】
しろまえ: 睡眠良好・HRVやや低下
かけ: 安定

【今週追加】
🍜食べたい: トリュフパスタ 他2件
🗺️行きたい: 古民家カフェ
🛍️ほしい: (なし)

詳細はObsidianで
```

仕様の要点:
- 体調1行は Claude が生成する `members[].line_summary`(20字以内)を使用。無ければ `observation` の先頭文で代替。
- 各カテゴリは「先頭1件 + 他N件」表記。0件は「(なし)」。
- LINE送信に失敗してもレポート生成自体は成功扱い(ファイルログに警告のみ)。
- LINEテキスト上限5000字を超える場合は末尾を切り詰め(LineMessenger)。

> 補足: クレジットカード履歴は当初構想(下記)に含まれていたが、第1弾スコープからは外し、将来拡張として保留。LINE簡易レポートからも除外。

### クレジットカード履歴の入力フォーマット

LINE上での手打ち定型:

```
【カード名】金額 用途
```

実例:
- `【楽天】3500円 Amazon`
- `【三井住友】1200円 ランチ`

抽出用正規表現:

```regex
【(?<card>[^】]+)】\s*(?<amount>[\d,]+)円?\s*(?<purpose>.+)
```

> 注: クレジットカード履歴は第1弾スコープから除外し、将来拡張として保留(v0.4)。

---

## 2.5 Obsidianリスト管理(6ノート構成、v0.4新設)

食べたい/行きたい/ほしいリストは、Obsidian上で「データ」と「表示」を分離した**6ノート構成**で管理する。殿の「項目削除が大変」という課題を、チェックボックスでの消し込み運用で解決する。

```
プライベート/リストデータ/        ← マスター(編集する、export.phpが追記)
├ 食べたいデータ.md
├ 行きたいデータ.md
└ ほしいデータ.md
プライベート/いろいろリスト/       ← 表示専用(見るだけ、iPhone最適化)
├ 食べたいものリスト.md
├ 行きたいところリスト.md
└ ほしいものリスト.md
```

**データノート(マスター)の1行フォーマット**(export.php が「## 項目リスト」見出し直後に追記):

```
- [ ] (item:: 項目名) (category:: food|place|want) (url:: https://...) (added_by:: しろまえ) (added_date:: YYYY-MM-DD)
```

- チェックボックス `[ ]` をタップして `[x]` にすると、表示ビューから自動的に消える(データ自体は履歴として残す)。
- `added_date` は必ず `YYYY-MM-DD`(Dataviewの `date()` が解釈できる形式)。
- 値に括弧 `)` が含まれるとDataviewフィールド境界を壊すため、ReportBuilderが全角 `）` に置換(sanitizeInline)。

**表示ビューのDataviewクエリ**(未完了タスクのみ、新しい順):

```dataview
LIST WITHOUT ID
  T.item + " ｜ " + T.added_by + " ｜ " + dateformat(date(T.added_date), "yyyy/MM/dd")
FROM "プライベート/リストデータ/食べたいデータ"
FLATTEN file.tasks AS T
WHERE !T.completed AND T.category = "food"
SORT T.added_date DESC
```

- `FLATTEN file.tasks AS T` でタスク行を展開し、`!T.completed` で未完了のみ表示。
- URLリンクは `link()` 不可(ノート扱いエラー)のため、Markdownリンク記法 `"[" + T.item + "](" + T.url + ")"` で組む。
- 日付表示は `dateformat(date(T.added_date), "yyyy/MM/dd")`(年小文字yyyy・月大文字MM)。
- 実機(Dataview / Tasks プラグイン)で動作確認済み(2026-05-29)。

> データノートをテーブル(Dataview TABLE)表示にする案も検討したが、Markdownテーブル内にタップ可能なチェックボックスを置けない制約があるため、チェックボックス箇条書きを維持(消し込みの手軽さを優先)。

## 3. システムアーキテクチャ

```
[LINEグループ]
   │ (text message)
   ↓ Webhook (HTTPS POST)
[公開エンドポイント: VPS or ngrok(開発時)]
   ↓ webhook.php
   │ (署名検証 → text抽出 → SQLite保存)
[SQLite: chat_logs.db]
   ↑
   │ (health_metricsテーブルに保存)
   │
[iPhone HealthKit]
   │ (歩数等、Apple Watchソース限定)
   ↓ iOSショートカット(オートメーション)
   ↓ HTTPS POST + X-Health-Token
   ↓ health.php
   ↑
   │
   ↓ cron(日曜 02:00) → export.php
   │ (1週間分抽出 + ヘルスケアデータ統合 → 全文Markdown生成)
[/exports/YYYYMMDD_full.md]
   ↓ Claude API (claude-sonnet-4-6 想定)
   │ (couple テンプレートで構造化抽出)
   ├→ 詳細レポート → [/reports/YYYYMMDD_detail.md]
   └→ 簡易レポート → LINE Push API → グループに投稿
```

### 環境構成

| 環境 | 用途 | 構成 |
|---|---|---|
| ローカル開発 | 動作確認・Docker学習 | Windows 11 Home + WSL2 + Docker Desktop + ngrok |
| 本番 | 実運用 | 格安VPS(ConoHa or Xserver 1-2GBプラン)+ Docker |

---

## 4. データベース設計(SQLite)

PostgreSQLからSQLiteに変更(Gemini案からの修正)。3人グループの週次ログにPostgresは過剰、SQLiteならファイル1個でバックアップも容易。

### スキーマ

```sql
-- メッセージ本体
CREATE TABLE chat_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    webhook_event_id TEXT UNIQUE NOT NULL,  -- 重複防止(Webhook再送対策)
    group_id TEXT NOT NULL,
    user_id TEXT NOT NULL,
    message_text TEXT NOT NULL,
    quoted_message_id TEXT,                 -- 引用元(文脈再現用)
    line_timestamp INTEGER NOT NULL,        -- LINEのtimestamp(ms)
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_group_timestamp ON chat_logs(group_id, line_timestamp);
CREATE INDEX idx_created_at ON chat_logs(created_at);

-- ユーザーマッピング(初期から組む)
CREATE TABLE users (
    user_id TEXT PRIMARY KEY,
    display_name TEXT NOT NULL,
    alias TEXT  -- "しろまえ" "かけ"等の表示用エイリアス
);

-- グループ設定
CREATE TABLE groups (
    group_id TEXT PRIMARY KEY,
    group_name TEXT NOT NULL,
    extraction_template TEXT NOT NULL,  -- "couple" / "company" / "task"
    enabled INTEGER DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- 週次レポート履歴(冪等性確保 + 再生成対応)
CREATE TABLE weekly_reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    group_id TEXT NOT NULL,
    week_start DATE NOT NULL,
    week_end DATE NOT NULL,
    detail_path TEXT,        -- /reports/YYYYMMDD_detail.md のパス
    summary_text TEXT,       -- LINE投稿した簡易レポートの本文
    status TEXT DEFAULT 'pending',  -- pending/generated/posted/failed
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(group_id, week_start)
);

-- ヘルスケアデータ(v0.2追加、マイグレーション002)
CREATE TABLE health_metrics (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_alias TEXT NOT NULL,           -- "shiromae" / "kake" 等
    recorded_date DATE NOT NULL,         -- データの日付
    metrics_json TEXT NOT NULL,          -- JSON文字列で柔軟に保存
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_alias, recorded_date)
);
CREATE INDEX idx_health_user_date ON health_metrics(user_alias, recorded_date);
```

### 設計上のポイント

- `webhook_event_id` にUNIQUE制約 → LINE側のWebhook再送による重複を防ぐ
- `users.alias` を最初から実装 → 後付けは絶対やらない
- `groups` テーブルで複数グループに対応 → スキル化展開を見据えた構造
- `weekly_reports` でレポート生成履歴を管理 → 失敗時の再実行に対応
- `health_metrics.metrics_json` は生JSONで保存 → データ項目追加(睡眠・心拍等)時にスキーマ変更不要
- `health_metrics` の `UNIQUE(user_alias, recorded_date)` + `ON CONFLICT DO UPDATE` で**同日再送は上書き**挙動

---

## 5. LINE Messaging API設定

### 仕様確認結果(2026-05-20時点、LINE Developers公式ドキュメント)

- LINE公式アカウントが追加されているグループトークでは、**Bot宛/メンション無関係に、グループ内の全メッセージがWebhookで配信される**
- 1グループにつきLINE公式アカウントは1個のみ
- 「グループ・複数人チャットへの参加を許可」設定はデフォルト無効 → **最初にONにする**
- HTTPS必須(Webhook URL)

### 設定手順

1. **LINE Developers コンソールでチャネル作成**
   - プロバイダー作成 → Messaging APIチャネル新規作成
   - LINE公式アカウントが自動生成される

2. **認証情報取得**
   - チャネルアクセストークン(ロングターム)発行
   - チャネルシークレット取得
   - 環境変数に格納(コードに直書きしない)

3. **Webhook設定**
   - Webhook URL登録(本番: `https://example.com/webhook.php`、開発: ngrok URL)
   - 「Webhookの利用」を有効化

4. **グループ参加許可**
   - LINE Official Account Manager → アカウント設定 → 機能の利用
   - 「グループ・複数人チャットへの参加を許可する」を **ON**

5. **応答メッセージOFF**
   - LINE Official Account Manager → 応答設定
   - 「応答メッセージ」を **OFF**(API応答とのコンフリクト防止)

6. **グループ作成 + Bot招待**
   - LINEアプリで対象の3者(しろまえ + かけ + Bot)を含むグループ作成

---

## 6. 実装方針

### 受信処理(`webhook.php`)実装済み(Phase 1)

責務:
- LINEからのHTTPS POSTを受信
- 署名検証(X-Line-Signature)
- text メッセージのみ抽出(`message.type === 'text'`)
- `webhookEventId` で重複チェック
- SQLite に INSERT
- 200 OK を即返却(処理は非同期推奨)

PSR-4責務分離(`Lwr\` ネームスペース)で実装。クラス構成:
- `Config` / `Database` / `Logger` / `LineSignatureVerifier` / `WebhookParser` / `ParsedMessage` / `MessageRepository` / `GroupRepository`

### マイグレーション(`migrate.php`)実装済み(Phase 2)

up / down / status 対応、`schema_migrations` テーブルで適用済み記録を管理。

### エクスポート + AI解析(`export.php`)未実装(Phase 5)

cron(日曜02:00)で起動。責務:
- 過去1週間分のログを SQLite から抽出
- **同期間の `health_metrics` も抽出して統合**(v0.2追加)
- 全文Markdownを `/exports/` に書き出し
- Claude API(claude-sonnet-4-6想定)に投げる
- 抽出テンプレート(`couple`)で構造化
- 詳細レポートを `/reports/` に保存
- 簡易レポートを LINE Push API でグループに投稿
- `weekly_reports` テーブルに記録

### Claude APIプロンプト雛形(`couple`版)

```
以下は2026年MM月DD日〜2026年MM月DD日の、しろまえとかけのLINEトーク履歴とヘルスケアデータです。
このログから、以下のスキーマで詳細レポートを抽出してください。

【出力スキーマ】
(セクション2の出力構造をそのまま)

【抽出ルール】
- URLが含まれる発言は、文脈から「食べたい」「行きたい」「ほしい」を判定
- 【カード名】金額 用途 のフォーマットはクレジットカード履歴として抽出
- 体調報告は2人それぞれ別立てで要約
- ヘルスケアデータ(歩数・睡眠等)は体調レポートの客観指標として活用
- スタンプIDや画像メッセージは入力に含まれないので考慮不要

【LINEログ】
[2026-05-13 09:32] しろまえ: ...
[2026-05-13 12:15] かけ: ...
...

【ヘルスケアデータ】
shiromae:
  2026-05-13: {"steps": 8243}
  2026-05-14: {"steps": 6512}
  ...
```

簡易レポート用は別プロンプト(詳細レポートのMarkdownを入力にして5〜10行に要約)。

---

## 6.5 ヘルスケア自動連携(v0.2追加、Phase 4完了)

### 設計判断

| 論点 | 決定 | 理由 |
|---|---|---|
| データ収集経路 | iOSショートカット → HTTPS POST → 殿のサーバ | iOS標準機能で完結、追加課金なし |
| 認証方式 | カスタムヘッダ `X-Health-Token` | ショートカット内でHMAC計算は煩雑、推測困難なランダムトークンで代替 |
| ペイロード構造 | フラット構造(`{user_alias, recorded_date, steps, ...}`) | ショートカットでネストされた辞書の組み立てが困難なため |
| 数値型処理 | サーバ側で文字列の数値を自動変換 | iOSショートカットはJSON送信時に値を文字列化することがある |
| データソース | Apple Watch のみに限定(`ソース=しろまえくんのうるとらうぉっち`) | iPhone本体・歴代Watch・歴代iPhoneの二重カウント回避 |
| Watch識別 | 同名Watch複数あるが、現役のみが今日のデータを持つので実害なし | 古いWatchは今日のサンプルがないため自動的に集計から外れる |

### 実装済みファイル(Phase 4)

```
src/HealthMetricsRepository.php   ← health_metricsテーブルへのアクセス
src/HealthPayloadValidator.php    ← 入力JSON検証 + 数値型変換
src/Config.php                     ← HEALTH_API_TOKEN追加版
public/health.php                  ← 受信エンドポイント
migrations/002_add_health_metrics_up.sql
migrations/002_add_health_metrics_down.sql
```

### iOSショートカット構成「ヘルスケア送信」

```
1. 現在の日付 → 日付の書式 (yyyy-MM-dd)
2. ヘルスケアサンプルを検索
   - 種類: Steps
   - 開始日: 今日である
   - ソース: しろまえくんのうるとらうぉっち
   - グループ分け: 日
   - 入力がありません: ON
3. リストから項目を取得 → 最初の項目
4. URLの内容を取得
   - URL: https://<公開ホスト>/health.php
   - 方法: POST
   - ヘッダ: Content-Type: application/json, X-Health-Token: <秘密>
   - 本文を要求: JSON
     - user_alias: shiromae (テキスト)
     - recorded_date: <日付の書式変数>
     - steps: <リストから項目を取得の出力>
5. クイックルックで表示(動作確認用、本運用時は通知に置換可)
```

### オートメーション設定

- iPhoneショートカット「オートメーション」タブで作成
- トリガー: 時刻(任意の時刻、例: 毎朝7:00)
- アクション: 「ヘルスケア送信」ショートカット実行
- 「実行前に尋ねる」: **OFF**
- **ロック中バックグラウンド実行: 動作確認済み(2026-05-27)**

### サーバ側 受信仕様

**エンドポイント**: `POST /health.php`

**認証**: ヘッダ `X-Health-Token` と `.env` の `HEALTH_API_TOKEN` を `hash_equals` で比較

**ペイロード(フラット構造)**:
```json
{
  "user_alias": "shiromae",
  "recorded_date": "2026-05-27",
  "steps": 1503,
  "sleep_hours": 7.5
}
```

`user_alias` と `recorded_date` 以外のキーはすべて `metrics_json` として保存される。

**レスポンス**:
- 200: `{"status":"ok"}`
- 400: `{"error":"validation_failed","detail":[...]}`
- 401: `{"error":"unauthorized"}`
- 405: `{"error":"method_not_allowed"}`
- 500: `{"error":"db_error"}` 等

### 動作確認結果(2026-05-27)

```
ヘルスケアアプリ表示: 1,512歩(今日合計)
ショートカット取得値: 1,503歩(差分9歩は実行タイミング誤差)
DB保存値:         {"steps":1503} ← クォートなし、数値型
ロック中実行:      OK
```

### 既知の制約 / 今後の課題

- **歩数以外の指標未実装**: 睡眠・心拍・アクティブエネルギー等は次フェーズ
- **かけさん側未導入**: 殿1人分のみ稼働中、かけさん側は合意取得後に同じショートカットを展開
- **当日値のみ取得**: 「昨日のデータを朝に送る」運用にしたい場合、ショートカット側で日付調整が必要
- **公開URLの安定性**: 現状はngrok依存、本番VPS移行時に固定ドメイン化必要

---

## 6.6 外部API連携(v0.3追加)

LINEトーク内に貼られた URL からコンテンツを取得するために、外部APIを利用する。本セクションでは契約済みAPI(2026-05-28時点)の情報を記録する。

### 6.6.1 X API(Twitter API v2)

**契約状態**: 契約完了(2026-05-28)、動作確認済み

**契約プラン**: Pay-Per-Use(PPU)パイロット契約
- 2026年2月6日からX APIの新規契約は PPU のみ(Free/Basic/Pro 新規不可)
- 前払い式、クレジット入金が必要(最低入金額あり)

**料金(2026-05-28時点)**:

| 操作 | 料金 |
|---|---|
| Owned reads(自分の投稿等) | $0.001/件 |
| 標準読み取り(第三者ツイート取得) | $0.005/件 |
| 標準書き込み | $0.015/件 |
| URL付き投稿 | $0.20/件 |

殿の用途(月20-50件の第三者ツイート取得)= 月 $0.10〜$0.25(15円〜38円)

**認証情報**:
- アプリ名: `LINE-WR-tweet-fetcher`
- アプリ種類: ウェブアプリ、自動化アプリまたはボット(機密クライアント)
- アプリ権限: 読む(最小権限)
- 認証方式: Bearer Token(App-only authentication)
- `.env` 保存: `X_BEARER_TOKEN=...`

**Developer Portal アプリ情報**:
- コールバックURI: `https://example.com/callback`(形だけ、OAuthフロー未使用のため意味なし)
- ウェブサイトURL: `https://github.com`(形だけ)
- 組織情報、利用規約URL、プライバシーポリシーURL: 全て空(個人趣味プロジェクトのため)

**API エンドポイント例**:
```bash
# ツイート本文取得(殿の用途のメイン)
curl -sS -X GET \
  "https://api.x.com/2/tweets/${TWEET_ID}?tweet.fields=text,author_id,created_at,public_metrics&expansions=author_id&user.fields=username,name" \
  -H "Authorization: Bearer $X_BEARER_TOKEN"
```

**規約上の重要制約**(X Developer Agreement、2026-04-27 Last Updated):
- 規約 III-A-(d): X Content の第三者再配布禁止 → 取得したツイート本文を LINE 等に**そのまま投稿しない**
- 規約 III-A-(k): LLM(基盤モデル)のファインチューニング・学習目的禁止 → Claude API への一時投入は OK(処理用)、ただしユースケース文章で「学習に使わない」明示が必要
- 規約 IV-B: 削除されたツイートは 24時間以内に削除義務 → 設計上は**原文を長期保存しない**ことで対応(Claude要約後の文章のみDB格納)
- 規約 III-L: PPU は hobbyist(趣味)向け、商用利用は Enterprise 必要 → 殿の用途は hobbyist 範囲

**動作確認結果(2026-05-28)**:
```
リクエスト: 殿のXアカウント情報取得(@ayaka_shiromae)→ 成功(Owned read)
リクエスト: 第三者ツイート取得(@if_itself ツイート、110万インプレッション)→ 成功
リクエスト: 第三者ツイート取得(@gin_114 ツイート、twitter.comドメイン経由)→ 成功
   (twitter.comドメインでも api.x.com で取得可能なことを実証)
```

### 6.6.2 YouTube Data API v3

**契約状態**: 契約完了(2026-05-28)、動作確認済み

**契約プラン**: 無料枠
- クレジットカード登録不要
- 10,000 quota units/日(太平洋時間で日次リセット)
- 無料枠を超えそうな場合のみ追加申請

**クォータコスト**:

| 操作 | コスト |
|---|---|
| 動画詳細取得(videos.list) | 1 unit ← 殿の用途のメイン |
| 検索(search.list) | 100 units |
| 動画アップロード | 100 units(2025年12月以降) |
| 書き込み(insert/update) | 50 units |

殿の用途(月20-50件の動画タイトル取得)= 月 20〜50 units = 無料枠の 0.01%

**認証情報**:
- Google Cloud プロジェクト名: `lwr-youtube-fetcher`
- 親リソース: 組織なし(個人プロジェクト)
- 認証方式: APIキー(一般公開データアクセス用、OAuth不要)
- `.env` 保存: `YOUTUBE_API_KEY=...`
- APIキー制限: 未設定(本番VPS稼働後に IP制限・API制限を追加予定)

**API エンドポイント例**:
```bash
# 動画タイトル取得(殿の用途のメイン)
curl -sS \
  "https://www.googleapis.com/youtube/v3/videos?part=snippet,statistics&id=${VIDEO_ID}&key=${YOUTUBE_API_KEY}"
```

**動作確認結果(2026-05-28)**:
```
リクエスト: YouTube Shorts 動画情報取得(`2HnZZ-AVLKs`、約183万再生)→ 成功
  取得項目: タイトル、チャンネル名、公開日時、再生回数、いいね数、コメント数
```

### 6.6.3 Claude API(未契約、Phase 6 で対応予定)

**契約状態**: 未契約(2026-05-28時点)

**想定契約日**: 2026-06-01(月)以降、本番VPS契約と同時

**用途**: 週次レポートの散文生成(主観的所見、客観的所見、サマリ等)
- ヘルスケア数値は**サーバ側で事前集計**してClaude APIへ渡す(数値計算は Claude にさせない)
- 出力形式: JSON(構造化)+ サーバ側で Markdown 整形

**料金体系**: 月曜契約前に最新情報を web で確認すること(クルーくんの2026年1月知識から変動の可能性あり)

### 6.6.4 .env ファイル構成(v0.3 更新)

```
# LINE Bot
LINE_CHANNEL_ACCESS_TOKEN=...
LINE_CHANNEL_SECRET=...

# ヘルスケア連携
HEALTH_API_TOKEN=...

# X API(v0.3追加)
X_BEARER_TOKEN=...

# YouTube Data API v3(v0.3追加)
YOUTUBE_API_KEY=...

# Claude API(Phase 6で追加予定)
# ANTHROPIC_API_KEY=...
```

### 6.6.5 シェル変数の注意点

X API / YouTube API の動作確認時、WSLターミナルを開き直すと `$TOKEN` 等のシェル変数は揮発する。`.env` の値はファイルに残るが、シェル変数として展開し直すか、PHP本実装で `vlucas/phpdotenv` 等のライブラリを使う必要がある(Phase 5実装時の論点)。

暫定対処:
```bash
# .env からシェル変数として読み込み
TOKEN=$(grep '^X_BEARER_TOKEN=' .env | cut -d= -f2-)
YOUTUBE_API_KEY=$(grep '^YOUTUBE_API_KEY=' .env | cut -d= -f2-)
```

---

## 7. インフラ選定

### 本番VPS(v0.4 で ConoHa に確定変更)

**契約予定サービス**: **ConoHa VPS 2GB プラン**

| 項目 | 内容 |
|---|---|
| プラン | ConoHa VPS 2GB |
| 月額 | 約 1,065円 |
| スペック | 2GB / SSD |
| OS | AlmaLinux + Docker |
| 契約予定日 | 2026-06-01(月)以降 |

**Xserver VPS から ConoHa VPS に変更した理由(v0.4)**:
- 当初はXserver VPSのドメイン無料特典を見込んでいたが、**無料特典が .com を対象外**と判明
- ドメインも合わせて ConoHa のドメインサービスで .com を取得し、**GMO圏(ConoHa)に統一**して管理画面を一本化
- 「将軍システム」(クルーくん複数並列稼働構想、2026-08着手予定)の拡張も見据え、ConoHa の機能(LAN接続等)に寄せておく方が将来有利と判断

### ドメイン(v0.4 確定)

**契約予定**: **ConoHaのドメインサービスで .com を取得**

- 取得タイミング: ConoHa VPS 契約と同時(2026-06-01以降)
- ConoHa(GMO圏)に統一し、VPSと同じ管理画面で扱える利点を優先
- ドメイン名候補: 月曜の契約時に殿が確定

### Vault書き込み設計(v0.4 確定: Obsidian Headless 前提)

**課題**: レポート生成側(export.php)はVPS上で動くが、Obsidian vault は殿のWindowsローカル(OneDrive外)にあり、デバイス間同期は **Obsidian Sync(公式有料)**。VPSからWindowsローカルへ直接書き込む経路がない。

**解決**: **Obsidian Headless**(2026年2月リリースの公式CLIクライアント)を使い、全機能をVPSに集約する。

```
[ConoHa VPS]
  webhook.php / health.php   ← LINE/iPhone受信、24時間稼働
  export.php (週1 cron)       ← VPS内のVaultローカルコピーに .md を直接書く
  Obsidian Headless           ← `ob sync --continuous` で VPS内Vault ⇔ Obsidian Sync
  rclone                      ← SQLite を OneDrive にバックアップ
        ↓ Obsidian Sync(クラウド)経由
[iPhone / 自宅PC]  Obsidian Sync が自動pull → 殿が閲覧・チェックボックス消し込み
```

- **Obsidian Headless**: `npm install -g obsidian-headless`、Node.js 22以降、CLIコマンド `ob`、Docker対応。Obsidian Sync の有料機能(殿は既に課金済みのため追加コストゼロ)。
- export.php の出力先(`LWR_VAULT_REPORT_DIR` / `LWR_VAULT_DATA_DIR`)は **VPS内のVaultローカルコピーのパス**を指す。コンテナからローカルパスに書くだけなので、Phase 5実装のコードはそのまま使える。
- 競合解決: VPSの書き込みと殿の手動編集が衝突した場合、Obsidian Headless の `--conflict-strategy` で制御。

**保留事項(月曜VPSデプロイ時に詰める)**:
- Obsidian Headless の Docker コンテナ組み込み方法
- rclone の OneDrive 認証フロー
- Obsidian Headless は公式リリースから日が浅いため、安定性の実地検証

### Docker構成(ローカル開発 / 本番共通)実装済み

```yaml
# docker-compose.yml(現状)
services:
  nginx:
    image: nginx:alpine
    container_name: lwr-nginx
    ports:
      - "8080:80"
    volumes:
      - .:/var/www:ro
      - ./docker/nginx/default.conf:/etc/nginx/conf.d/default.conf:ro
    depends_on:
      - php
    restart: unless-stopped

  php:
    build: ./docker/php
    container_name: lwr-php
    volumes:
      - .:/var/www
      - ./data:/data
      - ./exports:/exports
      - ./reports:/reports
    env_file: .env
    environment:
      - TZ=Asia/Tokyo
    restart: unless-stopped
```

PHP-FPM + Nginx + SQLite。SQLiteはファイル永続化のためボリュームマウント。
本番時はホストOS側Nginxによるリバースプロキシ + Let's Encrypt SSL を前段に置く構成を予定。

---

## 8. 運用設定

### cron(本番VPS導入時)

```bash
# 毎週日曜 02:00 に週次レポート生成
0 2 * * 0 /usr/bin/docker compose -f /opt/line-weekly-report/docker-compose.yml exec -T php php /var/www/export.php couple >> /var/log/weekly_report.log 2>&1

# SQLite日次バックアップ(.backupコマンド使用、整合性のあるスナップショット)
0 3 * * * docker compose -f /opt/line-weekly-report/docker-compose.yml exec -T php sqlite3 /data/chat_logs.db ".backup '/data/backups/chat_logs_$(date +\%Y\%m\%d).db'"
```

### Claude API利用想定コスト

- 入力: 1週間分のログ + ヘルスケアデータ ≒ 2〜3万トークン
- 出力: 詳細レポート + 簡易レポート ≒ 5,000トークン
- claude-sonnet-4-6 想定で1回あたり数十〜100円程度
- **月4回 × 1グループ = 月100〜400円**
- 4グループ展開時でも月1,000円以下

---

## 9. セキュリティ

### 認証情報管理

- `LINE_CHANNEL_SECRET` / `LINE_CHANNEL_ACCESS_TOKEN` / `ANTHROPIC_API_KEY` / `HEALTH_API_TOKEN` は **環境変数のみ**
- `.env` ファイルは `.gitignore` 必須
- Web公開ディレクトリ(`public/`)外に配置

### HTTPS

- 本番: Let's Encrypt + certbot(無料)
- 開発: ngrok の自動HTTPS
- HTTPなしでは LINE Webhook も health.php も動かない

### 署名検証(LINE Webhook)

すべての受信リクエストで以下を実施:

```php
$hash = base64_encode(hash_hmac('sha256', $body, $channelSecret, true));
if (!hash_equals($hash, $signature)) {
    http_response_code(403);
    exit;
}
```

### トークン認証(health.php、v0.2追加)

```php
$providedToken = $_SERVER['HTTP_X_HEALTH_TOKEN'] ?? '';
if (!hash_equals($config->healthApiToken, $providedToken)) {
    http_response_code(401);
    exit;
}
```

HMACではなく単純トークン比較(`hash_equals`でタイミング攻撃対策済み)。LINE Webhookより認証強度は弱いが、ヘルスケアデータの性質と実装コストのバランスで採用。

### プライベート会話・健康データの取り扱い

夫婦間のLINE + 個人の健康データ = 私的データ。以下を遵守:

- VPSへの保存ログは暗号化検討(SQLite Encryption Extension or filesystem-level)
- Claude APIへの送信は最低限の期間分のみ
- バックアップ先は信頼できる場所のみ
- かけさんへの **本構築の合意は取得済み**
- **かけさんのヘルスケアデータ連携は別途合意取得が必要**(v0.2追加)

---

## 10. スキル化方針

### 2層構造

**スキル①: LINE週次レポート基盤構築スキル**
- VPS構築 → Webhook受信 → DB保存 → エクスポート + ヘルスケア連携までの再利用可能テンプレ
- 新規グループ追加時に発動
- **作成タイミング: 2グループ目導入時**(夫婦版を運用1〜2週で実証後)

**スキル②: LINE週次レポート抽出スキル(用途別)**
- ①で吐き出したログを食わせて、用途別に整形させる
- バリエーション: `couple` / `company` / `task`
- **作成タイミング: 詳細レポートのスキーマが安定したら**(初週運用後)

### スキル化を急がない理由

- 机上の空論で先に作ると、運用始めてからのベントで負債化する
- easydiary初期リプレース設計と同じパターンになる懸念
- 「いつものやつ」が3回以上発生してから整理するのが筋

---

## 11. 工程計画

| フェーズ | 内容 | 想定作業時間 | 状態 |
|---|---|---|---|
| 0 | 仕様書作成(v0.1) | 〜1時間 | **完了(2026-05-20)** |
| 1 | WSL2 + Docker Desktop インストール | 1〜2時間 | **完了** |
| 2 | docker-compose.yml + Nginx/PHP/SQLite 起動 | 1〜2時間 | **完了** |
| 3 | LINE Developers設定 + ngrokで疎通確認 | 1時間 | **完了(2026-05-22)** |
| 4 | webhook.php実装(受信→DB保存) | 2〜3時間 | **完了(2026-05-21〜22)** |
| 4.5 | ヘルスケア自動連携(v0.2追加) | 1〜2時間 | **完了(2026-05-27)** |
| 4.6 | X API 契約 + 動作確認(v0.3追加) | 1〜2時間 | **完了(2026-05-28)** |
| 4.7 | YouTube Data API 契約 + 動作確認(v0.3追加) | 1時間 | **完了(2026-05-28)** |
| 5 | export.php実装(週次集計→Markdown) | 2〜3時間 | **完了(2026-05-29)** |
| 6 | Claude APIキー取得 + 連携実装 | 2〜3時間 | **完了(2026-05-29、ローカル疎通確認済み)** |
| 7 | 簡易レポート LINE Push実装 | 1時間 | **完了(2026-05-29)** |
| 8 | 本番VPS契約(ConoHa VPS 2GB)+ デプロイ | 2〜3時間 | 未着手(2026-06-01以降予定) |
| 9 | cron設定 + 本番運用開始 | 30分 | 未着手 |
| 10 | 運用1〜2週 → 改善 → スキル化 | 2週間+ | 未着手 |

**通院日前後は負荷調整。週末に集中作業、平日夜は軽い作業で分割推奨。**

---

## 11.5 Phase 5 実装一覧(v0.4 追加)

レポート生成側(export.php)の実装で追加・変更したファイル。全クラス `namespace Lwr` / `final` / `declare(strict_types=1)` / コンストラクタプロモーションで統一(既存流儀準拠)。外部ライブラリ不使用。

| ファイル | 役割 |
|---|---|
| `src/EnvLoader.php` | `.env` を `$_ENV`/`getenv` に読み込む自前パーサ(外部ライブラリ不使用) |
| `src/Config.php`(拡張) | `xBearerToken` / `youtubeApiKey` フィールド追加 |
| `src/ChatLogAggregator.php` | 週次の chat_logs 抽出、line_timestamp(ミリ秒)→JST変換、alias解決、プロンプト整形 |
| `src/HealthMetricsAggregator.php` | 週次ヘルスケア集計(週間平均 / 先週比 / 日別)。数値キーを動的処理 |
| `src/UrlExtractor.php` | X(x.com/twitter.com両対応)/ YouTube(watch/shorts/youtu.be)URL抽出 |
| `src/XApiClient.php` | X API v2 でツイート本文取得(Bearer認証) |
| `src/YouTubeApiClient.php` | YouTube Data API v3 で動画情報取得(APIキー認証) |
| `src/ClaudeApiClient.php` | Claude Messages API 呼び出し。`completeJson()` でJSON応答パース(コードフェンス除去) |
| `src/ReportBuilder.php` | JSON→Markdown整形。週次レポート本文 / データノート追記行 / LINE簡略レポート / 表示名マップ(11指標) |
| `src/ReportRepository.php` | weekly_reports CRUD(report_json含む)、レポートファイル出力、データノート追記 |
| `src/LineMessenger.php` | LINE Push API 汎用クライアント(group/user両対応) |
| `src/NotificationService.php`(リファクタ) | 失敗通知(LINE DM + ファイルログ)。LineMessenger利用形に変更 |
| `src/ExportRunner.php` | 全体オーケストレーション(集計→URL展開→Claude生成→整形→出力→データノート追記→DB保存→LINE push) |
| `bin/export.php` | cronエントリポイント。引数省略時は先週(月〜日)を自動計算 |
| `migrations/003_add_report_json_*.sql` | weekly_reports に report_json 列追加 |
| `prompts/system_couple.md` | システムプロンプト(JSON出力スキーマ、line_summaryフィールド含む) |
| `prompts/user_couple.tpl` | ユーザープロンプトテンプレート |

**動作確認状況(2026-05-29)**:
- 各クラスのユニットテスト・配線テスト 全通過
- ローカル(WSL2 + Docker)で実APIキーによるエンドツーエンド疎通確認 成功(実Claude APIでレポート生成 → test_vault出力 → weekly_reports保存)
- LINE簡略レポート生成のユニットテスト通過(実送信は本番デプロイ後に確認予定)

**環境変数(export.php / migrate.php)**:
`ANTHROPIC_API_KEY` / `X_BEARER_TOKEN` / `YOUTUBE_API_KEY` / `LINE_CHANNEL_ACCESS_TOKEN` / `DB_PATH` / `LWR_GROUP_ID` / `LWR_MEMBER_ALIASES` / `LWR_NOTIFY_USER_ID`(任意) / `LWR_VAULT_REPORT_DIR` / `LWR_VAULT_DATA_DIR` / `LWR_ERROR_LOG_DIR` / `CLAUDE_MODEL`

---

## 12. 未決事項 / 検討課題

### 残課題(v0.4 時点)

- [ ] Claude APIキーは取得・ローカル疎通済み。本番VPSの環境変数への設定が残
- [ ] ConoHaドメインで取得する .com の具体名(月曜契約時に殿が確定)
- [ ] LINE Bot のアイコン / 表示名(かけさんと相談)
- [ ] SQLite暗号化を実装するか
- [ ] 週次レポートの曜日(日曜深夜固定でいいか)
- [ ] LINE簡略レポートの一週間サマリが長すぎないか(実機で見て、必要ならプロンプトで簡潔化)

### ヘルスケア連携の今後の論点(v0.4 で大部分確定)

- [x] 取得指標を11項目で確定(セクション6.5、2026-05-29)
- [x] 心拍数は安静時心拍数 + HRV の両方を取得(2026-05-29)
- [x] 体重・体脂肪・アクティブエネルギーを追加(2026-05-29)
- [ ] 睡眠データの数値化(時刻ペア/ステージ → 時間・分)を**ショートカット側で実装**(月曜以降)
- [ ] **かけさんのショートカット展開**(合意済み、設定作業が残)
- [ ] 「昨日のデータを今朝送る」運用への切り替え

### Vault連携の論点(v0.4 で方針確定)

- [x] Vault書き込み設計を Obsidian Headless 前提で確定(2026-05-29)
- [ ] Obsidian Headless の Docker 組み込み(月曜VPS)
- [ ] rclone の OneDrive 認証フロー(月曜VPS)
- [ ] Obsidian Headless の安定性 実地検証(月曜VPS)

### Phase 5実装時の論点(v0.4 で解決)

- [x] ツイート要約結果の扱い: 原文非保存、Claude要約のみ(規約遵守、2026-05-28方針)
- [x] X URL の `x.com` / `twitter.com` 両ドメイン対応(UrlExtractorで実装・テスト済み)
- [x] `.env` 読み込み: 外部ライブラリ不使用、自前 EnvLoader で実装(既存流儀尊重、2026-05-29)
- [x] マイグレーション運用: 既存 `migrate.php`(ルート、v2)を正として継続。後方互換の救済ロジック内蔵(2026-05-29、Phase5実装時に重複作成したものはエジェクト)
- [ ] APIキー制限の本番設定(IP制限等、月曜VPS)
- [ ] X API クレジット残高監視の仕組み

### 完了済み(v0.3で解決)

- [x] X API 契約 + Bearer Token取得 + 動作確認(2026-05-28)
- [x] YouTube Data API v3 契約 + APIキー取得 + 動作確認(2026-05-28)
- [x] X URL の twitter.com / x.com 両ドメイン対応の方針確定(2026-05-28)

### 完了済み(v0.2で解決)

- [x] ngrok アカウント取得(2026-05-22)
- [x] グループ自動INSERT方針確定(2026-05-21)
- [x] ヘルスケアの数値型問題(サーバ側で自動変換、2026-05-27)
- [x] iOSショートカットのロック中バックグラウンド実行可否(動作確認OK、2026-05-27)

---

## 13. 改訂履歴

| 日付 | バージョン | 内容 |
|---|---|---|
| 2026-05-20 | v0.1 | 初版作成。Gemini案からSQLite化、スタンプ/画像除外、ユーザーマッピング初期実装、Webhook再送対策追加 |
| 2026-05-27 | v0.2 | Phase 1〜4完了反映。ヘルスケア自動連携(セクション6.5)追加、`health_metrics` テーブル追加、iOSショートカット構成記載、Apple Watch ソース限定での精度確保方針、未決事項整理 |
| 2026-05-28 | v0.3 | 外部API連携セクション(6.6)新規追加、X API + YouTube Data API v3 の契約完了・動作確認反映。URL正規表現の `x.com` / `twitter.com` 両ドメイン対応方針記載。VPS選定確定(Xserver VPS 2GB)、ドメイン選定確定(Xserverドメイン無料特典)。工程計画にPhase 4.6 / 4.7 を追加。 |
| 2026-05-29 | v0.4 | Phase 5(レポート生成側)実装完了。新クラス一覧(11.5)追加。ヘルスケア取得指標を11項目で確定(6.5)、ReportBuilderに表示名・単位マップ実装。LINE簡略レポート仕様確定(送り先=元グループ、サマリ+体調+リスト)。Obsidianリスト6ノート構成(2.5)新設。Vault書き込み設計をObsidian Headless前提で確定(7)。VPSをXserverからConoHa VPS 2GB + ConoHaドメインに変更(.com無料特典が対象外だったため)。マイグレーション運用は既存 `migrate.php`(v2、後方互換ロジック内蔵)を正として継続。migration 003(report_json)反映。ローカルで実Claude APIによるエンドツーエンド疎通確認成功。 |

---

## 14. 参考資料

- LINE Developers - グループトークと複数人トーク: https://developers.line.biz/ja/docs/messaging-api/group-chats/
- LINE Developers - メッセージ(Webhook)を受信する: https://developers.line.biz/ja/docs/messaging-api/receiving-messages/
- Anthropic Claude API: https://docs.claude.com/
- iOS Shortcuts - HealthKit連携: iOSバージョンによりUIが異なるため、現物で確認推奨
- 元仕様書(Gemini作成): チャット内添付参照

---

**End of Document**
