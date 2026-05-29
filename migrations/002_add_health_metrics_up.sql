-- 002_add_health_metrics_up.sql
-- iPhoneヘルスケアデータ受信用テーブル

CREATE TABLE IF NOT EXISTS health_metrics (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_alias TEXT NOT NULL,
    recorded_date DATE NOT NULL,
    metrics_json TEXT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_alias, recorded_date)
);

CREATE INDEX IF NOT EXISTS idx_health_user_date ON health_metrics(user_alias, recorded_date);
