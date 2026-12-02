<?php

return [
    'mode' => env('SP_SYNC_MODE', 'manifest'),
    'operational_enabled' => env('SP_SYNC_OPERATIONAL_ENABLED', false),
    'read_attempts' => (int) env('SP_SYNC_READ_ATTEMPTS', 3),
    'retry_delay_ms' => (int) env('SP_SYNC_RETRY_DELAY_MS', 1000),
    'snapshot_retention_days' => (int) env('SP_SYNC_SNAPSHOT_RETENTION_DAYS', 30),
    'report_claim_timeout_minutes' => (int) env('SP_SYNC_REPORT_CLAIM_TIMEOUT_MINUTES', 120),
    'staging_stale_minutes' => (int) env('SP_SYNC_STAGING_STALE_MINUTES', 420),
    'audit_started_at' => env('SP_SYNC_AUDIT_STARTED_AT'),
];
