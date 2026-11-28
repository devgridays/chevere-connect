# Step 8 evaluations

Decisions requested by the plan for operations. Nothing here is installed yet; each line says when to act.

## Inbox: Chatwoot or our own screens?

| | Chatwoot | Inbox inside the Chévere IA dashboard (via the Connect API) |
| --- | --- | --- |
| What it is | A separate open source support app (Rails, its own database, Redis, workers) | A page in app.chevereia.com that reads and replies through `/api/v1` |
| Data | Keeps its own copy of contacts, conversations and messages | One source of truth: Connect |
| Accounts | Its own users and teams | The dashboard's existing users, roles and workspaces |
| Running cost | Another app to host, update, back up and secure | None beyond the dashboard |
| Fit with the plan | Duplicates what Connect already stores; WhatsApp would connect to Chatwoot instead of Connect | Matches "set up a client in one place" and "conversations per workspace" |

**Decision (recommended): our own inbox in the dashboard**, built on the API from Step 8A. It avoids a third application and a second copy of every message. Revisit only if clients need advanced help desk features (assignment rules, SLAs, canned responses at scale) that would take long to build.

## Queue: Redis and Horizon

Today: database queue, one worker, recovery commands every minute. That handles the sandbox and the first clients comfortably.

**Decision: stay on the database queue for launch.** Move to Redis + Horizon on Forge when any of these is true: more than a few thousand messages a day, jobs waiting more than a few seconds in `/api/v1/status`, or the need for a queue dashboard. Forge installs Redis with one click; the code only changes `QUEUE_CONNECTION`.

## Error monitoring: Sentry

**Decision: add Sentry (free tier) when Connect goes to Forge.** It reports exceptions with context; configure it to never send request bodies, tokens or message text (`send_default_pii = false`, scrub the `Authorization` and `X-Hub-Signature-256` headers). Until then, Laravel logs plus `/api/v1/status`.

## Deployment automation

**Decision: Forge "push to deploy"** from the private GitHub repo `devgridays/chevere-connect` (to be created), with a deploy script that runs `composer install --no-dev`, `php artisan migrate --force`, `php artisan config:cache`, and restarts the queue worker. Forge runs `php artisan schedule:run` every minute (recovery commands and daily pruning).

Note: Connect uses migrations on deploy (Forge, PostgreSQL), unlike the Hostinger apps, where database changes ship as hand-run SQL files.

## Retention

Already in place: webhook payloads deleted after 30 days (processed) or 90 days (failed, quarantined). Messages and contacts are kept. **To decide before real clients:** how long to keep messages after a client leaves, and a delete-on-request process for a person's data.

## Backups

**Decision: Forge database backups, daily, to an S3 compatible bucket** (for example DigitalOcean Spaces or Backblaze B2), kept 30 days, with a restore test before going live. The app key (`APP_KEY`) must be stored safely too: without it, encrypted tokens and messages cannot be read.
