# Architecture

## Applications and boundaries

| Application | Stack | Owns | Must not |
| --- | --- | --- | --- |
| **Chévere IA** (`~/projects/chevere`): chevereia.com site and app.chevereia.com dashboard | Laravel 13, MySQL/MariaDB, Hostinger today | Marketing site, WhatsApp button, client workspaces, users, Super Admin | Hold WhatsApp credentials or process webhooks |
| **Chevere Connect** (this repo, `connect.chevereia.com`) | Laravel 13, PostgreSQL, Forge | Channel connections and encrypted credentials, webhooks, contacts, conversations, messages, delivery and status | Run AI; share tables with other apps |
| **Chevere Agents** (future) | Node.js, TypeScript, Mastra | AI execution and knowledge | Receive WhatsApp tokens or the Meta app secret; call channels directly |

Communication between applications is over secured, versioned HTTP APIs only. No shared database.

## Tenancy

A **business** is Connect's tenant. Chévere IA is the first one (slug `chevere-ia`). An incoming WhatsApp event is resolved to a business by the receiving **phone number ID** and checked against the **WABA ID**; unknown or inactive connections are quarantined, never guessed.

Link to the dashboard: a Connect business slug may match a Chévere IA workspace ID, connected later through an API. Neither app reads the other's tables.

## Message flow (target)

1. Customer taps "Hablemos por WhatsApp" on chevereia.com and writes to the business number.
2. Meta Cloud API calls `POST /api/webhooks/whatsapp`.
3. Connect checks the `X-Hub-Signature-256` signature on the raw body, stores the event in a durable inbox, then answers 200.
4. A worker normalizes the event, resolves the business, stores contact, conversation and message once (deduplicated by provider message ID).
5. A response handler (static first, Chevere Agents later) creates an outgoing message intent.
6. An outbound worker sends it through the WhatsApp adapter and records the provider result; status webhooks update delivery and read state.

## Principles

- Modular monolith with pragmatic DDD: typed DTOs, provider adapters behind contracts, explicit tenant authorization on every query.
- Persist before acting: inbound events before the 200, outgoing intents before sending.
- Idempotency through database uniqueness, not in-memory checks.
- Secrets in environment or encrypted columns only; logs redacted.
