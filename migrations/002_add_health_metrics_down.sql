-- 002_add_health_metrics_down.sql
-- health_metricsテーブル削除

DROP INDEX IF EXISTS idx_health_user_date;
DROP TABLE IF EXISTS health_metrics;
