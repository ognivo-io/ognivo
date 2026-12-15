# Automated Testing & Static Analysis

Ognivo includes a multi-layered automated test suite covering backend unit/feature tests, real MySQL/Redis concurrency integration tests, PHPStan & Psalm static analysis, `console-proxy` tests, and Next.js frontend checks.

---

## 1. Backend Unit & Feature Tests (SQLite)

Standard unit and feature tests run out-of-the-box on in-memory SQLite (`:memory:`) without requiring external database containers:

```bash
# Via running dev container
docker exec ognivo-backend-dev php artisan test --exclude-group=integration

# Or via ephemeral container
docker run --rm -v $(pwd)/backend:/var/www/html -w /var/www/html ognivo-backend:dev vendor/bin/pest --exclude-group=integration
```

> [!NOTE]
> If MySQL/Redis test containers are not running and you run `pest` without `--exclude-group=integration`, integration tests automatically skip via `skipUnlessRealInfrastructure()`.

---

## 2. Backend Integration Tests (Real MySQL 8.4 & Redis 7)

SQLite does not exercise `SELECT ... FOR UPDATE` row locks (`lockForUpdate()`), MySQL unique constraints under multi-process concurrency, or real Redis queue worker timeout semantics. The `integration` test group validates these against real MySQL 8.4 and Redis 7.4 containers (including 8-process parallel IP allocation via `proc_open`).

### Step 1: Start Isolated Test Infrastructure
```bash
docker compose -f docker-compose.test.yml up -d
```
Starts `ognivo-test-mysql` (`:3306`), `ognivo-test-redis` (`:6379`), and `ognivo-test-victoriametrics` (`:8428`). Custom host ports can be passed via `TEST_DB_PORT`, `TEST_REDIS_PORT`, and `TEST_VM_PORT`.

### Step 2: Run Migrations & Execute Integration Suite
```bash
# 1. Migrate the test database
docker run --rm --net=host \
  -e DB_CONNECTION=mysql \
  -e DB_HOST=127.0.0.1 \
  -e DB_PORT=3306 \
  -e DB_DATABASE=ognivo_test \
  -e DB_USERNAME=root \
  -e DB_PASSWORD="" \
  -v $(pwd)/backend:/var/www/html \
  -w /var/www/html \
  ognivo-backend:dev php artisan migrate --force

# 2. Run the integration test suite
docker run --rm --net=host \
  -e DB_CONNECTION=mysql \
  -e DB_HOST=127.0.0.1 \
  -e DB_PORT=3306 \
  -e DB_DATABASE=ognivo_test \
  -e DB_USERNAME=root \
  -e DB_PASSWORD="" \
  -e REDIS_HOST=127.0.0.1 \
  -e REDIS_PORT=6379 \
  -e REDIS_CLIENT=predis \
  -e CACHE_STORE=redis \
  -e QUEUE_CONNECTION=redis \
  -v $(pwd)/backend:/var/www/html \
  -w /var/www/html \
  ognivo-backend:dev vendor/bin/pest --configuration=phpunit.integration.xml --group=integration
```

### Step 3: Tear Down Test Infrastructure
```bash
docker compose -f docker-compose.test.yml down -v
```

---

## 3. Backend Static Analysis (PHP 8.5)

### Laravel Pint (Code Style & Strict Refactored Layers)
```bash
docker exec ognivo-backend-dev vendor/bin/pint --test
docker exec ognivo-backend-dev vendor/bin/pint --test --config=pint-strict.json app/Actions app/Queries app/Pipelines app/DTO app/Services/Network/IpPoolConfigValidator.php app/Services/Network/PoolValidation app/Services/Network/ProvisioningPoolSelector.php app/Support/Network/MacAddressGenerator.php
```

### Contract & Architecture Tests
```bash
docker exec ognivo-backend-dev vendor/bin/pest tests/Contract
docker exec ognivo-backend-dev vendor/bin/pest tests/ArchTest.php
```

### PHPStan + Larastan (Level 10 — Maximum Strictness)
```bash
docker exec ognivo-backend-dev vendor/bin/phpstan analyse --memory-limit=1G
```

### Vimeo Psalm (ErrorLevel 1)
```bash
docker exec ognivo-backend-dev vendor/bin/psalm --no-cache
```

### OpenAPI Specification Analysis (Dedoc Scramble)
```bash
docker exec ognivo-backend-dev php -d memory_limit=512M artisan scramble:analyze
docker exec ognivo-backend-dev php -d memory_limit=512M artisan scramble:export --path=api.json
docker exec ognivo-backend-dev php -d memory_limit=512M artisan scramble:export --api=external --path=external-api.json
```

---

## 4. Frontend & Console Proxy Verification

Run from `frontend/` (or via `docker exec ognivo-frontend-dev <cmd>`):

```bash
# 1. Regenerate Next.js route types & run strict TypeScript check
npx next typegen && npx tsc --noEmit -p . --incremental false

# 2. Run ESLint (0 errors required)
npm run lint

# 3. Run frontend unit tests via native Node test runner (all tests/**/*.test.ts files)
npm test

# 4. Verify production Next.js Turbopack build
npm run build
```

Run `console-proxy` unit tests from `console-proxy/`:
```bash
npm test
```

---

## 5. Secret-Leak Test Harness (SecretLeakHarness)

`Tests\Support\SecretLeakHarness` (`backend/tests/Support/SecretLeakHarness.php`) is a reusable security-testing helper that verifies sensitive credentials (e.g. guest instance passwords, `$6$` SHA-512 hashes, or one-time secrets) never persist across logs, databases, queues, or replay caches.

### How Log Capture Works
Test environments typically run with `LOG_CHANNEL=null`. Calling `$harness = SecretLeakHarness::capture()` (or `(new SecretLeakHarness)->start()`) redirects Laravel's `single` and `audit_file` channels to isolated temporary spy files under `sys_get_temp_dir()` with `App\Logging\SensitiveContextTap` attached and `debug` level enabled. This executes real Monolog formatting and context scrubbing during tests. Calling `$harness->cleanup()` (or `tearDown()`, also invoked automatically in `__destruct()`) deletes the temporary spy files and restores the original logging configuration.

### Scanned Sinks & Encodings
`assertNoSecretLeaks(array $secrets)` rejects empty or `< 4`-byte strings (`InvalidArgumentException`) and expands each secret into raw, JSON-escaped, `urlencode`, `rawurlencode`, and `base64_encode` needles, then scans 6 sinks (reporting only sink locations and opaque secret indices, never echoing raw secret values):
1. **Live captured spy logs:** temporary `single` and `audit_file` Monolog streams with `SensitiveContextTap` active.
2. **Application log directory:** all readable `*.log` files under `storage/logs/`.
3. **`audit_logs` table:** rows on the default connection (and the dedicated `audit` connection when configured on MySQL).
4. **`failed_jobs` table:** `payload` and `exception` columns.
5. **`idempotency_keys` table:** `key`, `request_hash`, `response_headers`, and `response_body` columns.
6. **Queue & Redis payloads:** `jobs.payload` rows, plus Redis keys and string/list/hash/set/zset values (supporting both live Redis and `Tests\Support\FakeRedis`).

### Example Usage (PHPUnit / Pest)
```php
use Tests\Support\SecretLeakHarness;

$harness = SecretLeakHarness::capture();

try {
    $canary = 'CanaryPlainPass!9xQ#4mZ2_vR8';
    // Exercise endpoint, job, or failure handler...
    $harness->assertNoSecretLeaks([$canary]);
} finally {
    $harness->cleanup();
}
```

For manual browser verification workflows and cURL recipes, see [manual-qa.md](manual-qa.md).
