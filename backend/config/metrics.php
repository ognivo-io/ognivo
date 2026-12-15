<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Instance Metrics Feature Flag
    |--------------------------------------------------------------------------
    |
    | Master toggle for instance metrics collection and query API.
    | When false, no hypervisor metrics requests are made and the UI tab is
    | hidden.
    |
    */
    'enabled' => (bool) env('METRICS_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Collection Interval & Hypervisor Timeout
    |--------------------------------------------------------------------------
    |
    | Interval in seconds between collection cycles (allowed: 30..300, default: 60)
    | and per-node HTTP scrape timeout in seconds (maximum: 10).
    |
    */
    'interval_seconds' => (int) env('METRICS_INTERVAL_SECONDS', 60),
    'request_timeout_seconds' => (int) env('METRICS_REQUEST_TIMEOUT_SECONDS', 10),

    /*
    |--------------------------------------------------------------------------
    | VictoriaMetrics Retention & Deletion Lifecycle
    |--------------------------------------------------------------------------
    |
    | Single-node VictoriaMetrics retention period in days (default: 35d) and
    | whether deleting a virtual machine immediately purges its TSDB series.
    |
    */
    'retention_days' => (int) env('METRICS_RETENTION_DAYS', 35),
    'purge_on_delete' => (bool) env('METRICS_PURGE_ON_DELETE', true),

    /*
    |--------------------------------------------------------------------------
    | Cross-Tenant Audit Window & Rate Limiting
    |--------------------------------------------------------------------------
    |
    | Window in seconds for deduplicating cross-tenant admin metric view audit
    | records (default 900s = 15m), and per-user query API rate limit.
    |
    */
    'audit_window_seconds' => (int) env('METRICS_AUDIT_WINDOW_SECONDS', 900),
    'rate_limit_per_minute' => (int) env('METRICS_RATE_LIMIT_PER_MINUTE', 60),

    /*
    |--------------------------------------------------------------------------
    | VictoriaMetrics HTTP Connection
    |--------------------------------------------------------------------------
    |
    | Internal Docker network endpoint and HTTP Basic Auth credentials for
    | single-node VictoriaMetrics ingestion, MetricsQL queries, and deletion.
    |
    */
    'victoriametrics' => [
        'url' => (string) env('VICTORIAMETRICS_URL', 'http://victoriametrics:8428'),
        'http_user' => (string) env('VICTORIAMETRICS_HTTP_USER', 'ognivo_metrics'),
        'http_password' => (string) env('VICTORIAMETRICS_HTTP_PASSWORD', ''),
        'timeout_seconds' => (int) env('VICTORIAMETRICS_TIMEOUT_SECONDS', 5),
    ],
];
