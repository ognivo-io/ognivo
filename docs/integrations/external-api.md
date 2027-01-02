# External Integration API Guide (FOSSBilling & WHMCS)

Ognivo provides an isolated, stateless REST API under `/api/v1/external/*` for external billing, provisioning, and orchestration systems such as **FOSSBilling** and **WHMCS**.

> [!NOTE]
> First-party browser sessions continue to use `httpOnly` session cookies and `X-XSRF-TOKEN` exclusively. External clients authenticate with scoped `Authorization: Bearer srv_<secret>` service tokens, which cannot be used on first-party browser routes.

---

## 1. Creating Scoped Service Tokens

1. Sign in to Ognivo as an administrator and open **Integrations** (`/integrations`).
2. Create a dedicated **Service Token** per external system (for example, `FOSSBilling Production` and `WHMCS Billing`). Do not share one token across multiple external platforms.
3. Assign only the required explicit [`TokenAbility`](#3-tokenability-scopes) scopes (wildcard `'*'` is rejected), set an appropriate per-token rate limit (`rate_limit_per_minute`, 10–6000 req/min), and optionally set an expiration date.
4. Copy the generated `srv_<secret>` token from the one-time reveal modal immediately — it is stored as a SHA-256 hash and cannot be retrieved again.

---

## 2. Authentication & Headers

Send the token in the `Authorization` header on every request:

```http
Authorization: Bearer srv_<40-hex-characters>
Accept: application/json
Content-Type: application/json
```

For mutating provisioning, lifecycle, or password-reset requests, include an `Idempotency-Key` header (up to 128 characters, scoped per `service_token_id`):

```http
Idempotency-Key: fb-order-1042-provision
```

---

## 3. `TokenAbility` Scopes

| Scope | Endpoints |
| --- | --- |
| `plans:read` | `GET /api/v1/external/plans` |
| `images:read` | `GET /api/v1/external/images` |
| `hosts:read` | `GET /api/v1/external/hosts` |
| `ips:read` | `GET /api/v1/external/ips` |
| `users:read` | `GET /api/v1/external/users`, `GET /api/v1/external/users/{user}` |
| `users:write` | `POST /api/v1/external/users`, `PUT /api/v1/external/users/{user}`, `POST /api/v1/external/users/{user}/status` (supports optional `reason` and `note`; cannot modify non-active `admin`-suspended or `abuse`/`security` users — `403 ADMIN_LOCK_OVERRIDE_FORBIDDEN`), `DELETE /api/v1/external/users/{user}` (cannot create/modify/delete `admin` users) |
| `vms:read` | `GET /api/v1/external/vms`, `GET /api/v1/external/vms/{virtualMachine}` |
| `vms:provision` | `POST /api/v1/external/vms` |
| `vms:lifecycle` | `POST /api/v1/external/vms/{virtualMachine}/action` (`start`, `stop`, `restart`, `suspend` [runtime pause/freeze], `delete`, `reinstall`), `POST /api/v1/external/vms/{virtualMachine}/suspend` (adds/updates `external` slot in `vm_locks` + async stop), `POST /api/v1/external/vms/{virtualMachine}/unsuspend` (removes only the `external` lock slot; VM stays locked if `admin`/`account` locks remain, and stays stopped when unlocked) |
| `vms:plan_change` | `POST /api/v1/external/vms/{virtualMachine}/plan-change` |
| `vms:access` | `POST /api/v1/external/vms/{virtualMachine}/access/password` |
| `snapshots:read` | `GET /api/v1/external/vms/{virtualMachine}/snapshots` |
| `snapshots:write` | `POST /api/v1/external/vms/{virtualMachine}/snapshots`, `POST .../restore`, `DELETE .../{snapshot}` |
| `volumes:read` | `GET /api/v1/external/volumes`, `GET /api/v1/external/volumes/{volume}` |
| `volumes:write` | `POST /api/v1/external/volumes` (`Idempotency-Key`), `POST .../{volume}/attach`, `POST .../{volume}/detach`, `POST .../{volume}/resize`, `DELETE .../{volume}` (no `pool` or `storage_class` input accepted; zero pool internals returned) |
| `metrics:read` | `GET /api/v1/external/vms/{virtualMachine}/metrics` |

Interactive OpenAPI 3.1 documentation for these endpoints is served at `/docs/external-api` (JSON spec at `/docs/external-api.json`).

---

## 4. Rate Limiting & Error Handling

Each `ServiceToken` has an independent per-minute rate limit (`service_tokens.rate_limit_per_minute`, default `60`).

- **`401 Unauthorized`**: Missing, malformed, unknown, expired, or revoked `srv_` token.
- **`403 Forbidden`**: Authenticated token lacks the required `TokenAbility` scope, attempted to mutate an `admin` account, or attempted to override/lift an administrator-placed VM suspension lock or restricted user suspension (`ADMIN_LOCK_OVERRIDE_FORBIDDEN`).
- **`409 Conflict`**: Operation blocked by current instance state or active administrative suspension lock (`VM_ADMINISTRATIVELY_SUSPENDED` on `start`, `restart`, `reinstall`, `suspend` [freeze], `resetPassword`, `snapshot restore`, `volume attach`, or `plan change`).
- **`422 Unprocessable Entity`**: Validation failed or `Idempotency-Key` payload mismatch.
- **`429 Too Many Requests`**: Per-token rate limit exceeded. Respect the `Retry-After` response header before retrying.

---

## 5. Outbound Webhooks

To receive asynchronous lifecycle notifications (such as `instance.created`, `instance.deleted`, or `vps.plan_change.completed`), register an outbound webhook endpoint under `/integrations` -> **Outbound Webhooks**:

- Webhook signing secrets (`webhook_endpoints.secret`) are encrypted at rest and are completely separate from API `ServiceToken` credentials.
- Every delivery includes `X-Ognivo-Event`, `X-Ognivo-Delivery`, `X-Ognivo-Timestamp`, and `X-Ognivo-Signature: sha256=<hex>`.
- Always verify `X-Ognivo-Signature` against the exact raw HTTP request body bytes using constant-time comparison (`hash_equals` / `hmac.compare_digest` / `crypto.timingSafeEqual`).
- By default, `WEBHOOK_ALLOW_PRIVATE_ENDPOINTS` is `false` so production deployments enforce `https://`, pin validated DNS resolutions at delivery time, disable HTTP redirects, and block loopback, link-local, metadata, and private/reserved network addresses (`WebhookUrlGuard`). For self-hosted, Docker, or LAN billing receivers (FOSSBilling, WHMCS), prefer allowlisting specific receivers via `WEBHOOK_ALLOWED_PRIVATE_HOSTS` (comma-separated exact hostnames, IPs, or CIDRs) instead of enabling the global `WEBHOOK_ALLOW_PRIVATE_ENDPOINTS=true` flag.
