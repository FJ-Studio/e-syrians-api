# Provider cache and Horizon reload — review checkpoint

No production setting, Forge deployment script, worker, webhook destination or
rollout switch is changed by preparing these files. Matching, enforcement and
reconciliation remain disabled. No application migration is run.

## Scoped provider cache

`config/identity-verification.php` selects the existing `redis` cache store for
the Didit decision budget. Its counters, pause deadline and lock now explicitly
use that same repository, including a dedicated Laravel rate limiter instance.
The application can keep `CACHE_STORE=database`; its HTTP rate limiter and other
caches are unaffected. No additional environment key is needed.

The existing Redis connection settings continue to configure the store. Every
web process and worker must share it. A Redis failure never falls back to the
transaction-bound application cache. A deliberately selected database store is
still rejected unless its counter and lock connections are independent of the
application transaction. The real rollback regression remains in place.

With reconciliation off, decision GETs retain their existing path and do not
open this store. Configuration checks do not prove Redis connectivity; verify
that separately during an approved staging/rollout test. Do not enable matching,
enforcement, reconciliation or webhooks as part of this review.

## Prepared Forge hook — not installed

`scripts/deploy/reload-runtime.sh` gracefully terminates Horizon, then reloads
Octane. It changes no settings, runs no migrations and performs no installation.
Any failed reload fails the hook; a Horizon failure stops before Octane reload.
Supervisor must already manage Horizon so it restarts after current jobs finish.

After review and separate authorization, replace the deployment script's current
Octane-only reload line with:

```bash
FORGE_PHP="$FORGE_PHP" bash scripts/deploy/reload-runtime.sh
```

Keep this after code/dependency updates and migrations. If deployment later
caches configuration, rebuild it before this hook so new workers load the new
configuration. Keep existing deployment steps unchanged; this helper is not a
replacement for the entire deployment script. Do not also add duplicate worker
reloads. Zero-downtime Forge macros need a separately reviewed integration.

Forge's existing quick-deploy setting automatically deploys merged `main`.
Opening this checkpoint as a PR does not authorize merging or deployment.
Installing the hook in Forge is a separate production change; adding the helper
to the repository does not install or invoke it.

The reload tests use a fake PHP executable only: they never execute Artisan,
connect to Redis, restart real workers or contact a provider.

## Didit values — server-only

Select the intended **Live E-Syrians application** in the Didit Business Console.

- `DIDIT_LIVE_APPLICATION_ID` is that application's UUID, the same `application_id`
  that appears in the webhook envelope. It is not the API key, workflow ID,
  destination UUID or a verification session ID. The application menu opens
  Application settings, and the organization's Settings → Applications page
  lists its applications. The application record calls this value `uuid`.
  An existing destination's Deliveries view also exposes `application_id` in
  the payload without needing a new verification. Do not invent a value when
  there is no delivery history; retrieve the application's record instead.
- `DIDIT_WEBHOOK_SECRET` is the receiving destination's signing secret,
  `secret_shared_key`, shown in the application's **API & Webhooks** destination
  settings. The destination detail API can also return it with appropriate
  permissions. It is not `DIDIT_LIVE_API_KEY` or the legacy single-webhook secret.

The intended receiver is
`https://api.e-syrians.com/webhooks/didit/identity-verification`, with V3 events
`status.updated` and `data.updated`. Do not enable a destination or send test
deliveries to production before the receiver/queue rollout is approved. Do not
paste secrets in chat, logs, source control, web or mobile configuration.

During the separately authorized configuration step on December 8, 2026, the
production receiver and Didit deliveries were enabled, and a signed console
sample returned HTTP 204 after Octane was reloaded. That configuration step did
not deploy this cache change or install the new Horizon hook. The sample creates
no identity attempt or inbox record and is not an end-to-end worker test.
Matching, enforcement and reconciliation remain disabled.

References: [Didit webhook setup and envelope](https://docs.didit.me/integration/webhooks),
[destination signing-secret retrieval](https://docs.didit.me/management-api/webhook/get-destination),
[application UUID field](https://didit.me/blog/didit-api-authentication/),
[Forge Horizon deployment guidance](https://laravel.com/forge/docs/sites/queues).
