# Chevere Connect

Multi-tenant communication platform for Chévere IA. It owns channel credentials, webhooks, contacts, conversations, messages and delivery. WhatsApp (Meta Cloud API) is the first channel; Chévere IA is the first tenant.

Status: **Step 2 done** (webhook verification endpoint). No Meta calls yet; webhook events are not received until Step 3. See [CHEVERE_CONNECT_PLAN.md](CHEVERE_CONNECT_PLAN.md) for the step by step plan and [ARCHITECTURE.md](ARCHITECTURE.md) for boundaries.

## Planned stack

| Piece | Choice |
| --- | --- |
| Framework | Laravel 13 on PHP 8.4 |
| Database | PostgreSQL (Docker locally) |
| Queue | Database queue first; Redis/Horizon when justified |
| Tests | Pest; Pint for formatting |
| Hosting | Laravel Forge (later); built and tested locally first |
| WhatsApp | Direct Meta Cloud API, behind a replaceable provider adapter |

## Local ports (next to the other projects)

| Service | Address |
| --- | --- |
| Connect app | http://localhost:8020 |
| PostgreSQL | 127.0.0.1:55434 |

Chévere IA (dashboard and chevereia.com) uses 8010 and 3317; AIDashboard uses 8000 and 55432.

## Run locally

First time (Docker Desktop running):

```sh
cp .env.example .env            # then replace every change-me, and run: php artisan key:generate
cp .env.testing.example .env.testing   # APP_KEY and the test password from .env
composer install
docker compose up -d --wait postgres
php artisan migrate
```

Every day:

```sh
composer run dev                # Postgres + http://localhost:8020
```

Check: http://localhost:8020/api/health should return `{"status":"ok", ... "database":"ok"}`.

## WhatsApp webhook verification (Step 2)

`GET /api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=...&hub.challenge=...` answers the challenge when the token matches `WHATSAPP_VERIFY_TOKEN` in `.env`.

Postman: import `doc/postman/chevere-connect.postman_collection.json`, set the collection variable `verifyToken` to your local `WHATSAPP_VERIFY_TOKEN`, run the collection.

## Test

```sh
php artisan test                # Pest; uses the chevere_connect_test database; real HTTP calls are blocked
vendor/bin/pint                 # formatting
```

## Rules

- Never commit credentials, tokens, real customer payloads or phone numbers other than the sandbox reference in the plan.
- Test fixtures are synthetic.
- No deploys, paid services or real WhatsApp sends without explicit approval.
