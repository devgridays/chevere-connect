# Chevere Connect — Incremental Development Plan

## Purpose
Build an independent multi-tenant communication platform in PHP/Laravel. WhatsApp is the first channel; Chévere IA is the first tenant. Keep all code and resources independent of unrelated businesses and projects.

## Architecture decisions
- Three independent applications: existing chevereia.com marketing site, Chevere Connect (Laravel), and future Chevere Agents (Node.js/TypeScript/Mastra).
- Connect owns channel credentials, webhooks, contacts, conversations, messages and delivery. Agents owns AI execution and knowledge. No shared tables or provider credentials passed to Agents.
- Modular monolith, pragmatic DDD, typed DTOs, provider adapters, explicit tenant authorization.
- Target stack: Laravel 13, compatible PHP runtime, PostgreSQL, Pest, Pint, Docker; Redis/Horizon when justified. Vue/Inertia dashboard later. Verify package compatibility before installing.
- Start with direct Meta Cloud API; evaluate managed services before committing to them. Keep provider boundaries replaceable.

```mermaid
flowchart TD
 A[chevereia.com] --> B[Customer WhatsApp]
 B --> C[Meta Cloud API]
 C --> D[Connect webhook receiver]
 D --> E[Durable event inbox and worker]
 E --> F[Tenant resolver and message store]
 F --> G[Static response handler]
 G --> H[Outbound delivery worker]
 H --> C
 F -. future secured API .-> I[Chevere Agents]
 I -. response .-> H
```

## Current state
- [x] Marketing website and WhatsApp button
- [x] Meta application and sandbox number
- [x] Meta receives actual inbound text messages
- [x] Manual outbound test succeeded
- [ ] Connect application implemented *(foundation only: Step 1 done 2026-11-27)*
- [ ] Live webhook delivered to Connect

## Working agreement for Claude Code
Read this plan before every task. Inspect the repository and environment first. Implement only the explicitly approved step; do not automatically advance. Before editing, describe intended files, dependencies, risks and tests. After approval, implement, run relevant tests and report actual results, changed files, commands and manual verification instructions. Update this plan with evidence only after verification. Stop at the acceptance gate. Never commit credentials, real customer payloads or unrelated code. Do not deploy, provision paid services or send real messages without explicit approval. Ask before destructive migrations or architecture changes. Keep fixtures synthetic. Do not mark a step complete merely because code exists.

## Step 0 — Evaluate services and establish repository
- [x] Confirm hosting, local PHP/Composer/Docker versions, Laravel compatibility and database availability. *(2026-11-27: local PHP 8.4.1, Composer 2.8.12, Node 22.22, Git 2.43, Docker 29.2 with postgres:18 and redis images; Laravel 13 needs PHP 8.3+. Hosting: Laravel Forge, chosen by Kenia; Hostinger shared was ruled out: MariaDB only, no workers.)*
- [ ] Decide direct Meta vs managed provider; evaluate webhook tunnel and monitoring options, costs, data retention, ownership and portability.
- [ ] Create independent repository and initial README, ARCHITECTURE.md and this plan. *(2026-11-27: local git repo, README.md and ARCHITECTURE.md created; GitHub repo pending.)*
**Gate:** approved stack and service decisions; no application code required.

## Step 1 — Laravel foundation
- [x] Initialize Laravel, configure local PostgreSQL and test database, environment example, Pint and Pest. *(2026-11-27: Laravel 13.11 skeleton on PHP 8.4; PostgreSQL 18 in Docker on 127.0.0.1:55434 with separate app and test databases/roles; .env.example and .env.testing.example without secrets; Pest 5.3.7 + pest-plugin-laravel, Pint; frontend tooling removed until the dashboard step.)*
- [x] Add health endpoint and smoke tests. Keep dependencies minimal. *(2026-11-27: GET /api/health returns 200 with database ok, 503 "degraded" without error details when the database fails; 8 Pest tests pass (boot, /up, health ok and failure, test database isolation, outbound HTTP blocked, no debug helpers, strict comparisons); `composer audit` clean; checked over HTTP on http://localhost:8020.)*
**Gate:** local app boots and tests pass; no Meta calls.

## Step 2 — Webhook verification
- [x] GET /api/webhooks/whatsapp: verify hub.mode, hub.verify_token and hub.challenge (account for PHP dotted query normalization). *(2026-11-27: App\Channels\WhatsApp\Http\WebhookVerificationController; dotted names read from the raw query string by App\Support\Http\RawQuery; underscore and repeated parameters rejected; rate limited 30 per minute.)*
- [x] Return plain-text challenge on success; reject missing or invalid parameters. Keep verification token in secret configuration. *(2026-11-27: 200 text/plain with nosniff and no-store; 400 missing/invalid/unsafe challenge; 403 wrong mode or token (constant-time compare, token never logged); 503 when WHATSAPP_VERIFY_TOKEN is unset; token only in .env via config('services.whatsapp.verify_token').)*
- [x] Test with Postman and Pest. *(2026-11-27: 16 new Pest cases, suite 24/24 passing; live curl on http://localhost:8020: valid 200 with challenge, wrong token 403, missing 400; Postman collection in doc/postman/ for Kenia to run.)*
**Gate:** local positive and negative verification tests pass.

## Step 3 — Authenticated webhook reception
- [x] POST same endpoint; validate X-Hub-Signature-256 using raw body and app secret, constant-time comparison; reject invalid signatures. *(2026-11-27: WebhookReceiveController; 401 missing/non-sha256 header, 403 mismatch, 503 when WHATSAPP_APP_SECRET is unset, 400 signed non-object JSON, 413 over 1 MB; nothing stored on rejection; test proves the HMAC is over the exact raw bytes.)*
- [x] Persist authenticated event in durable inbox before HTTP 200; protect payloads, redact logs, define retention. *(2026-11-27: webhook_events table, payload encrypted with the app key (verified unreadable at rest), unique (provider, payload_sha256) so repeated deliveries store once; logs carry only the event id; retention 30 days processed / 90 days failed via daily model:prune, configurable.)*
- [x] Add asynchronous processing and recovery for undispatched events; use database queue initially if appropriate. *(2026-11-27: database queue; ProcessWebhookEvent claims under a row lock so an event is processed once; connect:recover-webhook-events every minute re-dispatches undispatched (>60 s), stuck (>10 min) and failed events up to 5 attempts; a queue failure after storing still answers 200. 42/42 Pest tests; live run on localhost: signed 200, repeat stored once, bad signature 403, worker processed once.)*
- [ ] Expose HTTPS via approved tunnel or hosting; configure Meta callback and messages subscription; confirm WABA subscription. *(Deferred by decision 2026-11-27: option 1, build locally; done when Connect is on Forge at connect.chevereia.com.)*
**Gate:** real inbound event reaches Connect and is durably recorded; invalid signatures rejected. No automated replies yet.
*Status 2026-11-27: met locally with synthetic signed events; the real Meta event part waits for the Forge deployment.*

## Step 4 — Businesses and channels
- [x] Review migrations: businesses, channel_connections, channel_credentials. Unique provider/channel ID; external IDs as strings; encrypted credentials, expiry and rotation. *(2026-11-27: also webhook_event_connections linking inbox events to connections (one delivery may hold several businesses), quarantined status with reason; unique (provider, external_id); IDs are digit strings with CHECKs; credentials encrypted, hidden from JSON, expires_at, rotation revokes the previous one, partial unique index keeps one active per connection; unused default users/password_reset_tokens tables dropped.)*
- [x] Secure command to configure Chévere IA sandbox tenant; no tokens in seeds or Git. *(2026-11-27: connect:setup-whatsapp-channel (hidden token prompt, refuses non-interactive token entry, refuses moving a number to another business), connect:channels (token state and last 4 only), connect:release-quarantined. Local chevere-ia sandbox registered with the plan's WABA/phone IDs, token not yet added.)*
- [x] Resolve tenant by receiving phone number ID and verify WABA ID; quarantine unknown/inactive connections. *(2026-11-27: ConnectionResolver; any unknown, inactive (number or business), WABA-mismatched or unroutable change quarantines the whole event, links nothing, and is not auto-retried.)*
- [x] Test tenant isolation and credential redaction. *(2026-11-27: 17 new Pest cases, suite 59/59; caught and fixed a bug where a number could move to a newly created business.)*
**Gate:** sandbox event resolves to correct tenant; cross-tenant access fails.
*Status 2026-11-27: met locally: a signed event to the sandbox phone number ID resolved to chevere-ia; an event to an unregistered number was quarantined; WebhookEvent::forBusiness returns only that business's events. Real Meta event still waits for Forge.*

## Step 5 — Normalize and persist messages
- [x] Parse all entries, changes and messages; distinguish status-only events and unsupported types; ignore undocumented internal fields. *(2026-11-27: WhatsAppNotificationParser; per-type whitelist of documented fields (text, image, video, audio, document, sticker, location, reaction, button, interactive, contacts), other types stored as "unsupported" with original_type, replies keep reply_to; statuses counted (tracked in Step 7); messages missing sender, id or time skipped without failing the event.)*
- [x] Typed IncomingMessage DTO; contacts, contact_identities, conversations, messages migrations with tenant-safe relationships. *(2026-11-27: every table carries business_id and composite foreign keys (id, business_id), so the database refuses cross-business links; message body and content encrypted at rest; one contact per person per business; one conversation per contact per number.)*
- [x] Database uniqueness for provider message IDs; transaction-safe concurrent deduplication; track last inbound time. *(2026-11-27: unique (business_id, provider, provider_message_id); inserts use ON CONFLICT DO NOTHING; contact creation handles a concurrent worker winning the race (savepoint); last_inbound_at on conversation and contact only moves forward.)*
**Gate:** real text persists once even when event is replayed; multi-message and cross-tenant tests pass.
*Status 2026-11-27: met locally: 12 new Pest cases, suite 71/71; live run to the sandbox number with the same 3 messages delivered twice stored 3 messages, 2 contacts, 2 conversations, bodies encrypted. Real Meta text waits for Forge.*

## Step 6 — Outbound WhatsApp adapter
- [x] Provider-independent sender contract and WhatsApp HTTP client; configurable Graph URL/version; retrieve encrypted tenant token. *(2026-11-27: App\Channels\Outbound\MessageSender bound to WhatsAppCloudSender; POST {WHATSAPP_GRAPH_URL}/{WHATSAPP_GRAPH_VERSION}/{phone_number_id}/messages; the number's own active, unexpired token is decrypted only at send time.)*
- [x] Persist outgoing intent before delivery; map provider errors and accepted message ID; distinguish uncertain timeout from failure; no blind retries. *(2026-11-27: OutboundMessages stores a pending message (encrypted body, optional idempotency key) before any call; deliver() claims it under a row lock (sent at most once); 2xx with id → accepted, 4xx → failed with meta_<code>, 5xx/timeouts/missing id → uncertain; queue job tries=1, no automatic retries; database refuses accepted without a provider id.)*
- [x] Respect 24-hour service window and template restrictions; text only initially. *(2026-11-27: free text refused outside 24 hours since the person's last inbound message, checked when queueing and again before sending; text only, up to 4096 characters.)*
- [ ] Test with HTTP fakes and approved manual sandbox send. *(2026-11-27: HTTP fakes done, 17 new Pest cases, suite 88/88. Manual sandbox send pending: needs the new access token registered by Kenia and her explicit approval; command connect:send-test-message.)*
**Gate:** controlled outbound text reaches registered test phone; no real calls in automated tests.
*Status 2026-11-27: pending. Kenia chose to keep building and test everything together later: needs the new token (connect:setup-whatsapp-channel) and a recipient phone registered in Meta, then one approved send (connect:send-test-message).*

## Step 7 — First automated conversation
- [x] Manual/static response modes; configurable welcome response; no AI dependencies. *(2026-11-27: channel_connections.response_mode manual (default) or static with welcome_message (database refuses static without text); connect:set-response; local chevere-ia set to static with the welcome text below.)*
- [x] Queue reply only to supported inbound messages; unique reply intent prevents duplicate automatic replies; recovery for pending sends. *(2026-11-27: AutoResponder answers only newly stored messages of answerable types (not reactions or unsupported), inside the 24-hour window, at most once per conversation per 24 h cooldown; conversation row locked while deciding and idempotency key auto-welcome:<inbound id>; connect:recover-outbound-messages every minute re-dispatches pending and marks stuck sends uncertain (never resent).)*
- [x] Track delivery/read/failure status events without state regression. *(2026-11-27: StatusTracker applies sent, delivered, read, failed with conditional updates (accepted < sent < delivered < read; failed only before delivery), scoped to the business; unknown IDs ignored; delivered_at/read_at recorded.)*
- [ ] Welcome text: ¡Hola! Bienvenido a Chévere IA. Ayudamos a empresas a automatizar sus procesos mediante inteligencia artificial. ¿Qué tipo de negocio tienes?
**Gate:** website → WhatsApp → Meta → Connect → automated reply works; duplicate events do not create duplicate replies.
*Status 2026-11-27: built and tested locally (14 new Pest cases, suite 102/102 including signed webhook → stored → welcome sent with HTTP fakes, replays and repeated messages producing one welcome). Live local run without a token: inbound stored, welcome created, send stopped with no_token (no real call). Real gate waits for the Step 6 token and test send, and for Forge so Meta can reach Connect.*

## Step 8 — Operations and administration (later)
- [ ] Scoped authentication, tenant-authorized versioned APIs, inbox, manual replies, channel management, health and monitoring. *(8A done 2026-11-28: api_clients with SHA-256 hashed tokens, scopes and optional single-business restriction (other businesses answer 404); /api/v1: business read/upsert, WhatsApp channel upsert with write-only token, conversations and messages, manual reply with Idempotency-Key and 24-hour window, /status for operations; rate limited per client; connect:create-api-client (token shown once) and connect:api-clients (list, revoke). Inbox screens are 8B in the dashboard.)*
- [x] Evaluate Chatwoot vs custom Vue/Inertia dashboard; do not duplicate capabilities unnecessarily. *(2026-11-28: doc/STEP8-EVALUATIONS.md; recommended our own inbox in the Chévere IA dashboard over the Connect API.)*
- [x] Evaluate Redis/Horizon, Sentry, deployment automation, retention and backups. *(2026-11-28: doc/STEP8-EVALUATIONS.md; database queue for launch, Redis/Horizon on volume triggers; Sentry free tier with PII scrubbing at Forge; Forge push to deploy with migrations; Forge daily backups; message retention after a client leaves still to decide.)*
- [ ] **Set up a client in one place (Chévere IA dashboard ↔ Connect).** *(Connect side done in 8A; dashboard screens are 8B.)* Secured, versioned server to server API (no shared database): the dashboard creates or updates the Connect business when a workspace is created or edited (business slug = workspace ID), links a WhatsApp number to it, and shows its status (number, token valid or expiring, last message). Decide how the Meta access token is entered so it never sits in the dashboard: typed in a Connect screen, or sent once over the API and stored only in Connect.
- [ ] **Conversations per workspace in the dashboard.** The dashboard reads a workspace's conversations and messages from the Connect API, filtered by business, with manual replies; workspace members see only their own workspace.
- [x] Keep the CLI (connect:setup-whatsapp-channel) as a fallback for Super Admin; add an audit trail for channel and token changes. *(2026-11-28: ChannelRegistry shared by CLI and API; audit_logs records business, channel, token rotation, reply settings and API client changes with actor (api client or cli) and no secrets.)*
**Gate:** operators can securely manage and troubleshoot conversations; a new client is set up from the dashboard without running commands, and cross-workspace access fails.

## Step 9 — Chevere Agents integration (later)
- [ ] Define secured REST contract, tenant/agent authorization, correlation, idempotency and timeout handling.
- [ ] Send only necessary normalized context; no WhatsApp tokens or app secret.
- [ ] Replace static handler with remote agent handler; test failures and human handoff.
**Gate:** independent Node.js service responds through Connect without direct channel access.

## Step 10 — Commercial onboarding (later)
- [ ] Verify current Meta production requirements, business verification, permissions, Tech Provider and Embedded Signup as applicable.
- [ ] Customer-owned assets and scoped credentials; production phone, consent and templates.
- [ ] Second tenant isolation tests, operational readiness and cost review.
**Gate:** approved production onboarding and isolated second tenant.

## Sandbox configuration reference
Graph URL: https://graph.facebook.com; API version observed in existing setup: v25.0 (verify support). WABA ID: 1797311591347809; Phone Number ID: 1440534302486903; display number: 15551727822. Tenant slug: chevere-ia. Proposed callback: https://connect.chevereia.com/api/webhooks/whatsapp. App secret, verify token and access token must be supplied securely; never commit them. Replace previously exposed tokens.

## Decision log
| Decision | Status |
|---|---|
| Separate marketing, Connect and Agents applications | Agreed |
| PHP/Laravel for Connect | Agreed |
| Node.js for Agents | Agreed |
| Direct Meta for initial sandbox | Proposed, already working |
| Third-party service selection | Pending Step 0 |
| Hosting: Laravel Forge; build locally first | Agreed (2026-11-27) |
| PostgreSQL (Docker locally on 55434), database queue first | Agreed with Forge (2026-11-27) |
| Local app port 8020 | Proposed |
| No local tunnel: synthetic signed payloads in tests, real Meta events only on the deployed callback | Proposed |
| Pest + Pint as dev dependencies | Proposed, needs approval to install |
| Possibly move chevereia.com (Chévere IA app) to Forge later | Noted, not decided |
| A client's Connect business slug equals its Chévere IA workspace ID; the apps link only through that ID and an API | Agreed (2026-11-27) |
| Set up clients from the dashboard (dashboard ↔ Connect API) | Planned for Step 8 (2026-11-27) |

## Next instruction for Claude Code
Read CHEVERE_CONNECT_PLAN.md. Work on Step 0 only. Inspect the current repository and local environment without modifying files. Report available versions, missing prerequisites, proposed minimal dependencies, service decisions requiring approval, and a Step 1 implementation proposal. Stop and wait for approval. Do not initialize Laravel yet.
