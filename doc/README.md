# Chevere Connect

Multi-tenant communication platform for Chévere IA. It owns channel credentials, webhooks, contacts, conversations, messages and delivery. WhatsApp (Meta Cloud API) is the first channel; Chévere IA is the first tenant.

Status: **Steps 0 to 7 and 8A built and tested locally** (receive, route, store, send, automatic welcome, delivery statuses, versioned API for the dashboard). Waiting for: the new Meta token and one real test send (Step 6), and the Forge deployment so Meta can reach Connect. Next: 8B, the dashboard screens. See [CHEVERE_CONNECT_PLAN.md](CHEVERE_CONNECT_PLAN.md) for the step by step plan and [ARCHITECTURE.md](ARCHITECTURE.md) for boundaries.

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

## Sending (Step 6)

Outgoing text is stored first (pending), then sent once with the number's own token; the result is accepted (with Meta's message ID), failed (Meta's error code) or uncertain (timeout or server error: check the phone, nothing is retried automatically). Free text only within 24 hours of the person's last message.

One real test message (asks for confirmation; run it in your own terminal):

```sh
php artisan connect:send-test-message --business=chevere-ia --to=18095551234 --text="Prueba desde Chevere Connect"
# add --skip-window-check if you wrote to the business number from that phone in the last 24 hours
# (Connect cannot see that message until webhooks reach it on Forge; Meta still enforces the window)
```

## Automatic welcome (Step 7)

```sh
php artisan connect:set-response --business=chevere-ia --mode=static --welcome="¡Hola! Bienvenido a Chévere IA. …"
php artisan connect:set-response --business=chevere-ia --mode=manual     # stop automatic replies
```

In static mode a person's first message (and again after 24 hours) gets the welcome, sent once. Delivery notifications move each sent message forward (sent, delivered, read) or mark it failed. Run `php artisan schedule:work` locally so stuck sends are recovered.

## API for the dashboard (Step 8A)

Versioned API under `/api/v1`, for trusted callers only (first: the Chévere IA dashboard). Each caller is an API client with its own token (only a hash is stored), scopes, and optionally one business.

```sh
php artisan connect:create-api-client "Chévere IA dashboard" --all-scopes    # prints the token ONCE
php artisan connect:api-clients                                              # list (never tokens)
php artisan connect:api-clients --revoke=<client id>
```

| Method and path | Scope | What |
| --- | --- | --- |
| GET `/api/v1/businesses/{slug}` | businesses:read | Business with its numbers, reply mode and token state |
| PUT `/api/v1/businesses/{slug}` | businesses:write | Create or update (slug = dashboard workspace ID) |
| PUT `/api/v1/businesses/{slug}/channels/whatsapp` | channels:write | Register or update the number; `access_token` is write only |
| GET `/api/v1/businesses/{slug}/conversations` | conversations:read | Conversations, newest first |
| GET `/api/v1/businesses/{slug}/conversations/{id}/messages` | conversations:read | Messages |
| POST `/api/v1/businesses/{slug}/conversations/{id}/messages` | messages:send | Manual reply (`Idempotency-Key` header supported) |
| GET `/api/v1/status` | ops:read | Queue and failure counts (platform clients only) |

Send `Authorization: Bearer <token>`. Evaluations for the rest of Step 8 are in [STEP8-EVALUATIONS.md](STEP8-EVALUATIONS.md).

## Test

```sh
php artisan test                # Pest; uses the chevere_connect_test database; real HTTP calls are blocked
vendor/bin/pint                 # formatting
```

## Rules

- Never commit credentials, tokens, real customer payloads or phone numbers other than the sandbox reference in the plan.
- Test fixtures are synthetic.
- No deploys, paid services or real WhatsApp sends without explicit approval.
