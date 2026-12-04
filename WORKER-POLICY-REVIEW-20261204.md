# PNEU Client Worker policy review — NOT APPLIED

Base: 641dcf177b558b6af6417469a992cbb9daa64323
Config commit: 09e86ee609a5739e3d8d74d6ff8079fe37d23659
Only target: e9b0e600-bc55-4d8c-835a-d87af715d813
Project: 8cb69dd8-2bca-41d6-9760-2a5fda1d8de8
Environment: f6a45753-a880-4181-823b-9d6bae38669d

Deployment Details for 17ebafdc-d1bb-4b6c-b181-eefe3dbb690e showed ON_FAILURE/10, one replica, /usr/local/bin/entrypoint.sh worker, no HTTP healthcheck. railway.worker.json copies that manifest and changes ONLY restartPolicyType to ALWAYS. The entrypoint stays unchanged (--tries=3 --max-time=3600). Shared railway.json is untouched. This review branch is not connected to a service.

## Approval gate

Do not merge, switch source, set a config path, deploy, restart or apply settings until owner approves exact worker-only change. The legacy file is a fallback candidate only: verify this existing service can use custom Config as Code. If unsupported, do not force it; prepare an IaC plan instead. A dashboard-only edit must not be assumed durable against repository config.

Immediately before an approved restart, re-read queue counts, reserved and failed rows, job class and attempts. Previous snapshot: two Filament database notifications, attempts 0; no reserved/failed jobs. Do not retry, delete, or expose payloads. Investigate any changed queue or prior attempt before proceeding.

After approval: verify effective new deployment manifest, one replica, startup, and normal recycle after 3600s with automatic restart; use isolated synthetic work to check duplicate prevention. No Web/Migrate changes. Rollback: restore prior worker manifest ON_FAILURE/10; never modify queues as rollback.

## Migration plan — no execution now

Official docs https://docs.railway.com/config-as-code state legacy cutoff 2027-01-01. New services cannot opt in.
https://docs.railway.com/infrastructure-as-code documents .railway/railway.ts.

Before cutoff, inventory effective config and resource identities for the whole target environment. Use supported authenticated CLI to import configuration with railway config pull, without --include-variables; keep secrets preserved. Review a baseline railway config plan for zero changes. If legacy ownership blocks the plan, stop and prepare the documented migration for explicit approval; do not disable legacy handling automatically.

In a separate review branch, change only the worker restart policy and inspect the complete environment diff: zero creates/deletes, no volumes, DB, Web, Migrate, OCR, domains, secrets or subscription changes. Do not build a partial environment manifest that could accidentally omit existing resources. Retain exported before-state and pinned source SHA. Obtain approval for the exact migration and worker diff before any apply. Migrate remaining services separately after their own review. Do not install auto-apply-on-merge workflows.

## Validation status

JSON serialized and read back from GitHub; copied from actual deployment manifest. No full CI rerun, runtime test, schema validation or Railway plan claimed. No production change. Restore and 44 UAT scenarios remain outstanding; prior proven CI remains valid for unchanged application code.
