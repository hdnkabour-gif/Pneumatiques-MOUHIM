# Railway Hobby — transactional mail / commercial release
Status: PREPARATION ONLY; no deployment. Base PNEU #34 at 5dae30e194865310985105e11487784adc25d530. Issue #35.
Owner chose to retain Hobby and avoid subscription purchases. The official Laravel 13 additional Symfony transport is used, not SMTP and not a hand-written MIME converter.
References: https://laravel.com/docs/13.x/mail#additional-symfony-transports ; https://symfony.com/doc/current/mailer.html ; https://developers.brevo.com/docs/send-a-transactional-email .

## Completed in this branch
- Config mailer and services key, lazy registration, bounded HTTPS transport with sanitized transport errors, example variable, mock HTTP tests.
- Existing log mailer remains the development default; do not switch existing live environments or activate the failover mailer.
- Symfony Mailer v8.1.10 and HTTP Client v8.1.11 are already in the base lock. Brevo bridge is not yet present. **Branch deliberately not a release candidate:** Composer dependency resolution and tests are pending. No lock is fabricated.

## Remaining code work (Claude, build environment)
1. On this isolated branch only, use Composer with the locked PHP platform to add symfony/brevo-mailer (8.1-compatible) and declare symfony/http-client as a direct dependency if appropriate. Minimize transitive changes; verify lock and package provenance, run composer validate --strict and audit. Do not upgrade the framework or unrelated packages.
2. Run Pint and targeted tests/Unit/BrevoHttpsTransportTest.php, including timeout/network exception, bad key, quota, 5xx, malformed or missing provider messageId, request API header/body and no secret/error response leak. Confirm exact locked bridge behavior, including response ID and redacted diagnostics (Symfony debug data is sensitive; never log it). Verify wrapper interface/signatures against locked packages. No live calls or real customer addresses.
3. Inspect existing backup alert code; exercise actual backup failure paths with mocked HTTPS; prove in-app alert persists even if mail fails; distinguish provider accepted from delivered. Review whether strict go-live audit accepts log/SMTP or placeholder addresses; tighten commercial gate if required. Do not silently fall back to log/SMTP.
4. Open draft stacked PR targeting release/pneu-rc-20261125, not main; current candidate remains pinned until independent review. Run impacted CI. No merge or deploy. Update #35 and NEXUS #25 with evidence.

## Commercial variables (PNEU-Client-Web and worker/scheduler as required)
MAIL_MAILER=brevo
BREVO_API_KEY=<owner secret via Railway UI, never in Git or chat>
MAIL_FROM_ADDRESS=<verified sender>
MAIL_FROM_NAME=PNEU MOUHIM
BACKUP_NOTIFY_EMAIL=<verified owner destination>
Keep TLS verification; disable APP_DEBUG. Remove obsolete SMTP placeholders from the staged client config only after comparing exact patch and approval; don't apply.
Verify provider account free-plan and quota; sender verified and domain authenticated where applicable. Use a dedicated key. API acceptance is not delivery. Before launch, test to owner-controlled mailbox, verify actual receipt/provider event, negative path and in-app fallback. No external mail test until authorized, no client data.
If the provider cannot verify sender or delivery without a paid dependency, stop and report; do not purchase.

## Release boundary
Legacy demo/OCR archive waived by owner, not passed; no deletion. New commercial backups/restore remain mandatory. Railway staged services must remain staged until ordered bootstrap and explicit approval. All original candidate SHAs and evidence preserved.
