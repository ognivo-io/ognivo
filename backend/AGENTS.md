# Backend Agent Guide

## 1. Tech Stack & Runtime
- **Language & Framework:** PHP `8.5` (`declare(strict_types=1)` across all files), Laravel `13`
- **Authentication & RBAC:** Laravel Sanctum `4` stateful SPA cookie sessions (`HttpOnly`, `Secure` in production, `SameSite=Strict`, `Path=/`, no `Domain`; `__Host-ognivo_session` in prod, `ognivo_session` otherwise) with CSRF (`X-XSRF-TOKEN`) and same-origin verification, session-based tenant impersonation (30-minute cap), `spatie/laravel-permission` (`admin` / `customer` roles), and scoped `srv_` `ServiceToken` (`AuthenticateServiceToken` / `EnsureServiceTokenAbility`) strictly for `/api/v1/external/*`. Personal Sanctum Bearer token authentication is disabled (`401`).
- **Routing & OpenAPI:** `spatie/laravel-route-attributes` (PHP 8 attributes on Controllers), Dedoc Scramble (`/docs/api` and `/docs/external-api`)
- **State Machine & Async:** `spatie/laravel-model-states` (`VmState`), Redis queues/locks (`predis`), Laravel Reverb `1.12` WebSockets
- **Code Style, Static Analysis & Testing:** Laravel Pint, Larastan / PHPStan (**Level 10**), Vimeo Psalm (**ErrorLevel 1**), both with baseline files, Pest PHP `5` / PHPUnit `13` (SQLite unit/feature suite + MySQL 8.4/Redis 7 integration suite)

---

## 2. Routing & Request Pipeline Architecture

API routes are **never** defined in `routes/api.php`. All HTTP endpoints are registered via PHP 8 attributes (`#[Get]`, `#[Post]`, `#[Put]`, `#[Patch]`, `#[Delete]`, `#[Prefix]`, `#[Middleware]`) directly on Controller classes under `app/Http/Controllers/Api/V1/` (auto-prefixed with `/api/v1` via `config/route-attributes.php`).

```text
HTTP Request (/api/v1/*)
  └── Middleware (configured in bootstrap/app.php)
        ├── Global:           SetLocaleMiddleware
        ├── API group:        SetAuditContext, SetImpersonationContext (prepended); ForbidImpersonationActions (appended)
        └── Route level:      auth:sanctum, active (EnsureUserIsActive), admin (EnsureUserIsAdmin) via #[Middleware]
              └── FormRequest (app/Http/Requests/**) -> Validation & Authorization
                    └── Controller (app/Http/Controllers/Api/V1/**) -> Maps FormRequest to readonly DTO
                          └── Domain Service (app/Services/**) -> Business logic, DB transactions, Redis locks, AuditLogger
                                └── JsonResource (app/Http/Resources/**) -> Standardized API response
```

### Routing & Controller Rules
- **Attribute-Only Routing:** Keep `routes/api.php` empty. Declare routes with `Spatie\RouteAttributes\Attributes\*` on `final` controller classes.
- **Thin Controllers:** Controllers must only authorize requests, convert validated input into a typed `readonly` DTO (`app/DTO/**`), invoke a domain Service, and return an Eloquent `JsonResource` or `JsonResponse`.
- **Tenant vs. Admin Separation:**
  - Admin-only controllers live in `app/Http/Controllers/Api/V1/Admin/` and must enforce `EnsureUserIsAdmin` (`admin` middleware).
  - Never expose admin fields (e.g., hypervisor internal endpoints, tokens, audit HMAC metadata, or cross-tenant records) in tenant resources; use dedicated resource classes (`TenantHostResource` vs. `HostNodeResource`, `TenantIpPoolResource` vs. `IpPoolResource`, `AuditEntryResource` vs. `AdminAuditEntryResource`).

---

## 3. Directory & Domain Organization (`app/`)

```text
app/
├── Actions/                          # Single-use-case write Actions grouped by domain (final, single public handle() method)
├── Audit/                            # Tamper-evident audit subsystem (AuditLogger, AuditContext, AuditAction, AuditOutcome, AuditEntry, AuditRedactor, Auditable, AuditConfigValidator)
├── Console/Commands/                 # Artisan CLI commands (admin:create, app:check-production-config, app:reencrypt-secrets, incus:generate-cert, incus:listen, snapshots:sync, vm:reconcile, vm:sweep-stale-provisioning, hosts:sync-resources, hosts:backfill-pins, hypervisor:cleanup-cert-keys, audit:grants|seal|verify|prune|pseudonymise)
├── Contracts/                        # Core service interfaces (BackupTargetInterface, BillingProviderInterface, DnsProviderInterface, NotificationChannelInterface, VpsPlanChangeAuthorizerInterface, VpsProvisioningAuthorizerInterface) + Contracts/Data/ (@experimental authorization request/result payloads)
├── DTO/                              # Strictly final readonly *DTO classes grouped by domain (Audit, Auth, Host, Hypervisor, Network, Quota, System, User, Vm)
├── Enums/                            # Backed domain & infrastructure enums grouped by domain (IpAllocationStatus, NetworkStatus, QueueName, Hypervisor\*, Vps\*)
├── Events/                           # Reverb broadcast events (VirtualMachineStatusUpdated, AdminVirtualMachineStatusUpdated, Snapshot* events)
├── Exceptions/                       # Domain & HTTP exceptions with translated rendering
├── Http/
│   ├── Controllers/                  # Base Controller and Api/V1/ (Tenant & Admin/) controllers
│   ├── Middleware/                   # SetAuditContext, SetImpersonationContext, ForbidImpersonationActions, EnsureUserIsActive, EnsureUserIsAdmin, SetLocaleMiddleware
│   ├── Requests/                     # FormRequest validation classes grouped by domain
│   └── Resources/                    # API serialization resources (strictly separating tenant vs. admin views)
├── Jobs/                             # Queued async jobs (ProvisionVmJob, ExecuteVmActionJob, ReinstallVmJob, Create/Delete/RestoreSnapshotJob, DeleteUserWorkloadsJob, EnforceVmSuspensionJob, WarnExpiringPanelCertificateJob); audit context propagates automatically via Queue::createPayloadUsing and Queue::before in AppServiceProvider
├── Listeners/                        # Event listeners (AuditLockoutListener, VmStateChangedListener, SyncUserQuotaToHypervisorProjectListener)
├── Mail/ & Notifications/            # Queued transactional emails & alerts
├── Models/                           # Eloquent models (VirtualMachine, Host, Image, IpPool, IpAllocation, VmSnapshot, QuotaGroup, UserQuota, PanelCertificate, DriftReport, SystemSetting, AuditLog, AuditSeal, User)
├── Pipelines/                        # Immutable pipeline contexts and side-effect-free stages grouped by domain & flow
├── Policies/                         # Authorization policies (VirtualMachinePolicy — enforces strict console privacy through viewConsole)
├── Providers/                        # Service providers (rate limiters and application bootstrapping)
├── Queries/                          # Read-only query classes grouped by domain (no writes, no dispatch, no audit)
├── Services/
│   ├── Hypervisor/                   # HypervisorGateway, HypervisorManager, InstanceSpecBuilder, Drivers (Incus, Lxd, Fake, shared AbstractIncusLxdDriver), event Transports, mTLS & fingerprint pinning (TlsPeerCertificateFetcher)
│   ├── Terminal/                     # Web terminal drivers behind TerminalDriverInterface (ExecDriver, ConsoleDriver)
│   ├── Network/                      # CidrHelper & ranged IPAM utilities
│   ├── Backup/                       # Pluggable snapshot backup targets (LocalSnapshotTarget)
│   ├── VmLifecycleService.php        # Start, stop, reboot, suspend, reinstall, delete state transitions
│   ├── VmSnapshotService.php         # Snapshot lifecycle with distributed Redis locks
│   ├── VmReconciliationService.php   # Drift detection between database and hypervisor
│   ├── ConsoleTicketService.php      # Single-use Redis terminal tickets (60 s by default), session limits, driver selection (tenant-only)
│   ├── HostNodeService.php           # Compute node onboarding and updates
│   ├── HostSelector.php              # Placement of new instances on eligible hosts
│   ├── ImageAttachmentService.php    # Per-node OS image selection (all / selected / filter / delta)
│   ├── PanelCertificateService.php   # secp384r1 X.509 mTLS certificate generation & zero-downtime rotation
│   ├── IncusTrustService.php         # One-time trust token onboarding & peer TLS fingerprint verification
│   └── AuditSealService.php          # Periodic SHA-256 hash-chain + HMAC sealing & verification
├── States/Vm/                        # Spatie state machine (Provisioning, Running, Stopped, Suspended, Deleting, Deleted, Failed)
├── Support/                          # Type-safe casting (Cast) and shared domain constants (Network\NetworkConstants, Vps\ResourceBounds)
└── ValueObjects/                     # Immutable domain specs, value objects, and operation/validation outcomes (Hypervisor\*, Image\*, Vps\*)
```

---

## 4. Coding Conventions & Strict Guardrails

1. **Language & I18n:**
  - All code, identifiers, comments, docstrings, commit messages, and documentation MUST be in **English**.
  - User-facing API error/status messages must use Laravel translation keys (`__('messages.key')`) with entries in both `lang/en/` and `lang/bg/`.
2. **Strict Typing (PHP 8.5 + PHPStan Level 10 + Psalm Level 1):**
  - Every `.php` file MUST start with `declare(strict_types=1);`.
  - Prefer `final` classes and `readonly` DTOs.
  - Add explicit parameter, return, and generic PHPDoc types (`@return BelongsTo<User, $this>`, `array<string, mixed>`, `list<string>`) so both PHPStan Level 10 and Psalm ErrorLevel 1 pass without adding new baseline suppressions.
3. **Hypervisor & Security Guardrails:**
  - **Never** bypass `HypervisorGateway` when communicating with Incus/LXD nodes. All remote calls must enforce mTLS client certificates and pinned server SHA-256 certificate fingerprints.
  - **Strict Tenant Console Privacy:** Administrators (including during tenant impersonation or via `ForbidImpersonationActions`) are policy-blocked (`VirtualMachinePolicy::viewConsole`) from generating terminal tickets, reading the boot log or closing terminal sessions of customer VMs. Never weaken this check.
  - **Encryption:** Sensitive model attributes (`PanelCertificate::private_key`, `Host::token`) must use Laravel's `encrypted` cast and remain in `$hidden`.
4. **Concurrency & Atomic Resource Locking:**
  - Quota reservations (`UserQuota`) and IP allocations (`IpAllocation`) MUST execute inside `DB::transaction()` using `lockForUpdate()` (and Redis locks `Cache::lock(...)` where applicable) to prevent race conditions.
  - Multi-step async provisioning failures must roll back reserved resources via `ProvisioningCompensator`.
5. **Tamper-Evident Audit Logging:**
  - All state-mutating or security-sensitive operations must record an `AuditEntry` via `AuditLogger`.
  - Audit context (actor, impersonator, IP, and request correlation IDs) propagates automatically into queued background jobs via `Queue::createPayloadUsing` and `Queue::before` in `AppServiceProvider`.
  - Respect the dual-connection model (`audit` connection for `INSERT`/`SELECT`, `audit_maintenance` for scheduled pruning/pseudonymisation). Never issue `UPDATE` or `DELETE` queries on `AuditLog` from application code.
6. **Identifier-Only Queued Jobs:**
  - Jobs must accept scalar IDs (`int $vmId`), never Eloquent models or secrets, and `failed()` handlers must log sanitized error codes and exception class names rather than raw exception objects or messages.
7. **One-Time Secret Responses & Idempotency:**
  - Any mutating route returning a one-time secret must attach `idempotency:redact=<field>` so `IdempotencyMiddleware` redacts the field prior to storage and sets `password_already_revealed: true` on replay.
8. **Secret-Leak Testing:**
  - Any test suite covering guest credentials or secrets must assert zero leaks across logs, `audit_logs`, `failed_jobs`, `idempotency_keys`, and queues/Redis using `Tests\Support\SecretLeakHarness`.
9. **Documentation:**
  - When you add an environment variable, add it to `.env.development.example` and `.env.production.example` and to `docs/operations/configuration.md`. When you add an Artisan command or a scheduled task, update `docs/operations/commands.md`.

---

## 5. Verification Commands (Must Pass Before Every Commit)

Run inside the backend container (`docker exec ognivo-backend-dev <cmd>`)`:

```bash
# 1. Pint code style (must report no changes; run without --test to fix)
vendor/bin/pint --test

# 1b. Strict Pint check on new and refactored layers (check-only)
vendor/bin/pint --test --config=pint-strict.json app/Actions app/Queries app/Pipelines app/DTO app/Services/Network/IpPoolConfigValidator.php app/Services/Network/PoolValidation app/Services/Network/ProvisioningPoolSelector.php app/Support/Network/MacAddressGenerator.php

# 2. PHPStan Level 10 Static Analysis (must report 0 errors)
vendor/bin/phpstan analyse --memory-limit=1G

# 3. Vimeo Psalm ErrorLevel 1 Static Analysis (must report 0 errors)
vendor/bin/psalm --no-cache

# 4. Fast Unit & Feature Test Suite (SQLite in-memory)
php artisan test --exclude-group=integration

# 5. Real MySQL 8.4 & Redis 7 Integration Suite (when modifying locks, IPAM, queues, or audit grants)
# (Requires `docker compose -f docker-compose.test.yml up -d` on the host)
vendor/bin/pest --configuration=phpunit.integration.xml --group=integration
```

---

## 6. Architecture Rules: Actions, Queries, Pipelines (apply to all new and changed code)

These rules apply immediately to every new or modified file. Legacy code is migrated module by module; a module that is not migrated yet stays on its old service until its migration. Custom PHPStan rules and ArchTests enforce them on the paths listed in `strictPaths` of `phpstan.neon`.

### 6.1 Flat code
- NEVER use `else` or `elseif`. Use early returns (guard clauses) and throw domain exceptions early.
- Maximum nesting depth is 2 levels of control structures per method. A third level means extracting a private method or an Action.
- Replace `if`/`else` chains with `match` or lookup maps. Behavior that depends on a classification (for example `NetworkMode`) belongs on the enum as a method.
- A method that must keep a locked block as is (`lockForUpdate`, Redis lock) may be moved unchanged first; mark it `@phpstan-ignore` with `TODO(refactor-step-2)` and extract private methods in a separate commit. No such marker may remain when a module is declared done.

### 6.2 Laravel idioms
- Use `abort_if/abort_unless` and `throw_if/throw_unless` instead of `if (...) { throw ... }` only where PHPStan and Psalm still narrow the types afterwards and the exception object is cheap to build. Otherwise keep an explicit guard clause.
- Use `when()`/`unless()` for optional query conditions, with an explicit condition when the value can be falsy: `when($dto->active !== null, ...)`. A bare `when($value, ...)` skips `0`, `'0'`, `false` and `''`.
- All HTTP input validation lives in FormRequests. Controllers never validate. Do not tighten or reword existing validation as a side effect of a refactoring.
- Authorization and tenant isolation use Policies (`Gate::authorize`/`$this->authorize()`).

### 6.3 Layers
- **Controller:** accepts a FormRequest, calls exactly one Action (or Query), returns an API Resource.
- **Action:** `app/Actions/{Domain}/{VerbNoun}Action.php`, `final`, dependencies via constructor, exactly one public method `handle()`, input is a DTO, output is a model, a value object or `void`. Audit logging and transactions live inside the Action. An Action may call other Actions, never a Pipeline stage. Actions do not depend on `App\Http`.
- **Query:** `app/Queries/{Domain}/{Name}Query.php`, read-only (lists, pagination, stats, metrics). No writes, no audit.
- **Collaborator:** a small stateless helper with one responsibility (guards, selectors, builders, adapters, drivers). At most 400 lines. Anything larger or exposing unrelated use-cases must be split. Do not create new "god services".
- **Job:** thin. `handle(SomeAction $action)` only; no business logic in the job.

### 6.4 DTOs, value objects, enums
- DTOs live in `app/DTO/{Domain}/{Verb}{Noun}DTO.php` and are `final readonly`. `app/Data` does not exist.
- Never pass associative arrays between layers. Allowed arrays, with precise PHPStan array shapes: user-supplied `cloud_init`, Incus API request/response bodies in hypervisor drivers, payloads of events/audit/webhooks, and ticket payload encryption.
- Update (PATCH-style) DTOs use `App\Support\Unchanged` to tell "field not sent" from "field sent as null": `public string|null|Unchanged $gateway = Unchanged::Value`. Check with `instanceof Unchanged`, never with `isset`.
- `fromArray()` keeps the exact `Cast::*` coercions and defaults of the code it replaces.
- Operation results are value objects in `app/ValueObjects/...`. Classes holding secrets are not `JsonSerializable`, hide secrets in `__debugInfo` and are covered by `SecretLeakHarness`.
- Statuses are Spatie state classes in `App\States`; never write a status directly. Classifications are backed enums in `app/Enums/{Domain}` with behavior as methods: `NetworkMode`, `InstanceType`, `OsType`, `CapacitySource`. Add an enum wherever a classification is compared with string literals.
- Enum-cast attributes are enums in PHP. Data that leaves the domain (events, audit metadata, webhooks, cache, queue payloads, `__()` replacements, `(string)` conversions) carries `->value`. `DB::table()` and raw queries bypass casts and return strings. Keep `Rule::in(array_column(Enum::cases(), 'value'))` for validation (not `Rule::enum()`) so messages do not change.

### 6.5 Pipelines
- Use `Illuminate\Pipeline\Pipeline` for an ordered list of independent steps where each step may stop the flow (for example validation before provisioning, guest access provisioning, console ticket guards, host onboarding).
- Never open a transaction or take a lock inside a pipeline stage. Everything under a lock or transaction is one Action with the lock order documented in its docblock (for provisioning: user quota, then host, then pool).
- The context passed between stages is an immutable object in `app/Pipelines/{Domain}/{Flow}/`; each stage returns a changed copy (`clone($context, [...])`).
- Stages throw the same exceptions, with the same messages and codes, as the code they replace.

### 6.6 Refactoring discipline
- No behavior change: no change to HTTP wire formats, response shapes, status codes, validation messages, audit actions, domain events, webhook payloads or idempotency. The frozen extension surface listed in `docs/extensions/stability-policy.md` is not touched.
- A module is migrated in one step: Action(s) hold the moved logic, the old service method becomes a one-line adapter, controllers and jobs call the Action. After the module is green, delete the adapters in a separate commit and migrate their tests mechanically.
- Do not change a behavior test to make it pass. Mechanical call-site migrations and expected-value changes caused by enum casts are allowed. List every changed test in the PR under "Changed tests" (new tests, mechanical migrations, expected-value changes).
- No new entries in `phpstan-baseline.neon` or `psalm-baseline.xml`. Entries of moved code move with it.
- A module is done only when: the full and integration suites pass, PHPStan 10 and Psalm 1 are clean, Pint is clean, Resource snapshots and event/audit payload tests are identical, ArchTest passes, and its adapters are deleted.
