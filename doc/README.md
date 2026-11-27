# Chevere Connect

Multi-tenant communication platform for Chévere IA. It owns channel credentials, webhooks, contacts, conversations, messages and delivery. WhatsApp (Meta Cloud API) is the first channel; Chévere IA is the first tenant.

Status: **Step 0** (decisions and repository). No application code yet. See [CHEVERE_CONNECT_PLAN.md](CHEVERE_CONNECT_PLAN.md) for the step by step plan and [ARCHITECTURE.md](ARCHITECTURE.md) for boundaries.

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

## Rules

- Never commit credentials, tokens, real customer payloads or phone numbers other than the sandbox reference in the plan.
- Test fixtures are synthetic.
- No deploys, paid services or real WhatsApp sends without explicit approval.
