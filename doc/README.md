# Chevere Connect

Multi-tenant communication platform for Chévere IA. It owns channel credentials, webhooks, contacts, conversations, messages and delivery. WhatsApp (Meta Cloud API) is the first channel; Chévere IA is the first tenant.

Status: **Step 5 done locally** (messages, contacts and conversations saved once per business, encrypted). Real Meta events wait for the Forge deployment. No replies yet. See [CHEVERE_CONNECT_PLAN.md](CHEVERE_CONNECT_PLAN.md) for the step by step plan and [ARCHITECTURE.md](ARCHITECTURE.md) for boundaries.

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
php artisan queue:work          # second terminal: processes webhook events
php artisan schedule:work       # third terminal (optional): recovery every minute, daily cleanup
```

Check: http://localhost:8020/api/health should return `{"status":"ok", ... "database":"ok"}`.

## WhatsApp webhook verification (Step 2)

`GET /api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=...&hub.challenge=...` answers the challenge when the token matches `WHATSAPP_VERIFY_TOKEN` in `.env`.

Postman: import `doc/postman/chevere-connect.postman_collection.json`, set the collection variable `verifyToken` to your local `WHATSAPP_VERIFY_TOKEN`, run the collection.

## WhatsApp webhook events (Step 3)

`POST /api/webhooks/whatsapp` accepts Meta notifications signed with `WHATSAPP_APP_SECRET` (header `X-Hub-Signature-256`), stores them encrypted in `webhook_events`, answers 200 and processes them on the queue. Bad or missing signatures are rejected and nothing is stored.

Try it locally with a made up secret (never a real one in commands you share):

```sh
SECRET=local-test-secret   # put the same value in .env as WHATSAPP_APP_SECRET, then php artisan config:clear
BODY=tests/Fixtures/whatsapp/text_message.json
SIG="sha256=$(openssl dgst -sha256 -hmac "$SECRET" -r < $BODY | cut -d' ' -f1)"
curl -H 'Content-Type: application/json' -H "X-Hub-Signature-256: $SIG" --data-binary @$BODY http://localhost:8020/api/webhooks/whatsapp
```

## Businesses and WhatsApp numbers (Step 4)

Register a business and its number (the token is typed at a hidden prompt, stored encrypted, never shown):

```sh
php artisan connect:setup-whatsapp-channel --business=chevere-ia --business-name="Chévere IA" \
  --phone-number-id=1440534302486903 --waba-id=1797311591347809 --display-phone=15551727822 --label=Sandbox
php artisan connect:channels                 # list numbers and token state (last 4 characters only)
php artisan connect:release-quarantined      # after registering a number, re-process events that were waiting
```

Running the setup command again with a new token rotates it (the old one is revoked). Each webhook event is linked to the business whose number received it; events for unknown, inactive or mismatched numbers are quarantined, never guessed.

## Messages (Step 5)

Each processed event's messages are saved in `messages` (body and details encrypted), with the person in `contacts` / `contact_identities` and the thread in `conversations`, all under the business that owns the receiving number. A message is stored once even if Meta sends it again. Delivery and read notifications are counted only (Step 7).

## Test

```sh
php artisan test                # Pest; uses the chevere_connect_test database; real HTTP calls are blocked
vendor/bin/pint                 # formatting
```

## Rules

- Never commit credentials, tokens, real customer payloads or phone numbers other than the sandbox reference in the plan.
- Test fixtures are synthetic.
- No deploys, paid services or real WhatsApp sends without explicit approval.
