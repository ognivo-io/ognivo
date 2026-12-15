# API Idempotency

Mutating API integrations (such as provisioning workflows, plan changes, billing hooks, or automated retries after network timeouts) can supply the `Idempotency-Key` HTTP header handled by `App\Http\Middleware\IdempotencyMiddleware` (`backend/app/Http/Middleware/IdempotencyMiddleware.php`), registered under the `'idempotency'` middleware alias in `backend/bootstrap/app.php`.

Currently attached endpoints:
- `POST /api/v1/vms` (`vms.store`) — with `idempotency:redact=generated_password`
- `POST /api/v1/vms/{virtualMachine}/action` (`vms.action`) — with `idempotency:redact=generated_password`
- `POST /api/v1/vms/{vm}/plan-change` (`vms.plan-change.store`)
- `POST /api/v1/vms/{virtualMachine}/access/password` (`vms.access.password`) — with `idempotency:redact=generated_password`
- `POST /api/v1/vms/{virtualMachine}/access/retry` (`vms.access.retry`) — with `idempotency:redact=generated_password`
- `POST /api/v1/external/vms`, `POST /api/v1/external/vms/{virtualMachine}/action`, `POST /api/v1/external/vms/{virtualMachine}/access/password` — scoped by `(service_token_id, key)`

---

## Per-Actor Scoping

Idempotency keys are scoped by authenticated actor (`user_id` resolved from `$request->user()`, or `service_token_id` resolved from `$request->attributes->get('service_token')`) and the `Idempotency-Key` value:

- Interactive user requests match `(user_id, key)` and external integration requests match `(service_token_id, key)`. Two different users or service tokens sending the same `Idempotency-Key` do not collide or replay each other's responses.
- Unauthenticated requests are **not stored**; the middleware passes them directly through `$next($request)` without reading or writing `idempotency_keys`.
- Record creation is atomic against the composite unique indexes `idempotency_keys_user_id_key_unique` and `idempotency_keys_service_token_id_key_unique` so concurrent duplicate requests cannot race into double execution.

---

## Request Header

```http
Idempotency-Key: 7d8f3c2e-9b1a-4f0c-8e12-1a2b3c4d5e6f
```

- Maximum length: **128 characters** (enforced by the `idempotency_keys.key` column).
- If the `Idempotency-Key` header is absent or empty, `IdempotencyMiddleware` passes the request through normally without reading or writing `idempotency_keys`.

---

## Request Fingerprinting

When `Idempotency-Key` is present on an authenticated request, the middleware computes an HMAC-SHA256 checksum keyed by `app.key` over the HTTP method, request path, and normalized request body:

- If the request body is valid JSON decoding to an array/object, `password_confirmation` and `generated_password` are stripped recursively (case-insensitively) and associative key order is canonicalized via recursive `ksort` before encoding (`password` itself is included in the HMAC fingerprint so distinct custom passwords do not replay a prior key).
- Non-JSON or empty bodies use the raw content as-is.

```php
$checksum = hash_hmac(
    'sha256',
    $request->getMethod() . '|' . $request->path() . '|' . $normalizedContent,
    (string) config('app.key')
);
```

This binds the idempotency key to the application key, target endpoint, and non-secret request payload without storing or leaking plaintext passwords in checksum derivation.

---

## Secret Redaction & Header Sanitization

Endpoints that return one-time generated credentials configure the middleware with `idempotency:redact=<field>` (comma-separated and dot-notation field paths supported, e.g. `idempotency:redact=generated_password`):

- **Live response:** Returned untouched to the caller on the initial request so the one-time credential is revealed once.
- **Database persistence:** Any configured redacted field present (and non-null) in the JSON response body is replaced with `null` before writing `response_body`, and `secrets_redacted` is recorded as `true`. Plaintext one-time secrets are never persisted in `idempotency_keys`.
- **Replay response:** When replaying a record with `secrets_redacted = true`, the cached JSON body retains `null` for redacted fields and adds `"password_already_revealed": true`.
- **Header sanitization:** Credential-bearing headers (`Set-Cookie`, `Authorization`, `WWW-Authenticate`, `Proxy-Authenticate`, matched case-insensitively) are stripped from `response_headers` prior to storage and excluded on replay.
- **5xx & exception exclusion:** Responses with HTTP status `>= 500` (or unhandled exceptions) delete the in-flight `idempotency_keys` lock row immediately and are never cached, allowing callers to retry immediately.

---

## Response Behavior Matrix

| Scenario | HTTP Status | Response & Headers |
| --- | --- | --- |
| **First request with key (`< 500`)** | Handler status | Executes the route handler, strips credential headers, redacts configured secret fields in `response_body`, persists the record, clears `locked_at`, and returns the live response. |
| **First request with key (`>= 500` or exception)** | Handler status | Deletes the in-flight lock row and returns the error response without caching so retries execute fresh. |
| **Identical completed request** | Cached status | Replays the cached `response_body` (adding `"password_already_revealed": true` when `secrets_redacted` is `true`), `response_status`, and sanitized `response_headers`, adding `X-Idempotent-Replay: true` without re-executing the handler. |
| **Concurrent in-flight request** | `409 Conflict` | Returned while another request with the same key holds an active lock (`response_status === null` and `locked_at` within the last 30 seconds). Body: `{"message": "A request with this idempotency key is currently being processed."}` |
| **Same key, different method/path/payload** | `422 Unprocessable Entity` | Returned when constant-time comparison (`hash_equals`) of `request_hash` fails. Body: `{"message": "Idempotency key payload mismatch"}` |

---

## Lock Lifecycle, Expiration & Pruning

- **Active Lock Window:** When a request starts, `locked_at` is set to `now()`. `IdempotencyKey::isLocked()` returns `true` when `response_status === null`, `locked_at !== null`, and `locked_at` is within the last **30 seconds**.
- **Stale Lock Recovery:** If a prior in-flight request crashed before recording a response and more than 30 seconds have elapsed, a retry with the same key and matching checksum atomically re-acquires `locked_at`, refreshes `expires_at`, and executes the handler.
- **Expiration TTL & Check on Read:** `expires_at` is set to **24 hours** (`now()->addHours(24)`) when the record is created or re-locked. On read, any expired record (`expires_at <= now()`) for the authenticated actor (`(user_id, key)` or `(service_token_id, key)`) is purged immediately so the request executes fresh.
- **Scheduled Pruning:** The `php artisan idempotency:prune` command deletes expired records (`expires_at <= now()`) in bounded chunks of 1,000 rows and runs **hourly** via the Laravel scheduler (`withoutOverlapping()`).

---

## Database Schema (`idempotency_keys`)

Defined in `backend/database/migrations/2026_11_25_000003_create_idempotency_keys_table.php`, `backend/database/migrations/2026_11_27_000001_add_user_id_to_idempotency_keys_table.php`, `backend/database/migrations/2026_12_04_000002_add_secrets_redacted_to_idempotency_keys_table.php`, and `backend/database/migrations/2026_12_10_000001_enhance_service_tokens_and_idempotency_tables.php`, modeled by `App\Models\IdempotencyKey`:

| Column | Type | Nullable | Notes |
| --- | --- | --- | --- |
| `id` | `BIGINT UNSIGNED` | No | Primary key (`bigIncrements`). |
| `user_id` | `BIGINT UNSIGNED` | Yes | Foreign key to `users.id` (`nullOnDelete`); part of composite unique index `idempotency_keys_user_id_key_unique` on `(user_id, key)`. |
| `service_token_id` | `BIGINT UNSIGNED` | Yes | Foreign key to `service_tokens.id` (`cascadeOnDelete`); part of composite unique index `idempotency_keys_service_token_id_key_unique` on `(service_token_id, key)`. |
| `key` | `VARCHAR(128)` | No | Stores the `Idempotency-Key` header value; unique per `user_id` or `service_token_id`. |
| `request_hash` | `VARCHAR(64)` | No | Hex HMAC-SHA256 checksum of `METHOD\|path\|normalized_body` keyed by `app.key`. |
| `response_status` | `SMALLINT UNSIGNED` | Yes | Cached HTTP status code (`null` while in-flight). |
| `response_headers` | `JSON` | Yes | Cached sanitized response headers map (credential headers excluded). |
| `response_body` | `LONGTEXT` | Yes | Cached response body with configured secret fields redacted (`null` if empty). |
| `secrets_redacted` | `BOOLEAN` | No | Defaults to `false`; `true` when one-time secret fields were redacted prior to storage. |
| `locked_at` | `TIMESTAMP` | Yes | In-flight lock acquisition timestamp (`null` once completed). |
| `expires_at` | `TIMESTAMP` | No | Expiration timestamp (`now() + 24 hours`), indexed by `idempotency_keys_expires_at_index`. |
| `created_at` / `updated_at` | `TIMESTAMP` | Yes | Standard Eloquent timestamps. |
