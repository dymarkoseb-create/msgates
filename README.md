# MS Gates — website, online ordering and AI assistant

Website and ordering system for MS Gates, a UK company that makes made-to-measure sliding and swing gates. Live at [msgates.co.uk](https://msgates.co.uk).

## What it does

- **Online ordering with Stripe:** checkout sessions and a signed webhook (HMAC-verified) that records each paid order.
- **Live delivery quotes:** distance from the workshop to the customer's postcode via the Google Routes API, with per-IP rate limiting.
- **AI chat assistant:** answers customer questions from a gate knowledge base (FAQ search and answer engine, with test scripts).
- **Order automation:** paid orders are saved to Airtable, confirmed by e-mail and passed to my AI agent through a secure queue (pull with a shared-secret header). The agent then generates the quote, bill of materials and technical drawing.
- **SEO and privacy:** static HTML pages, sitemap, robots.txt and cookie consent.

## Stack

| Part | Technology |
| --- | --- |
| Frontend | Static HTML, CSS, vanilla JavaScript |
| Backend API | PHP (`api/`), no framework |
| Integrations | Stripe, Google Routes API, Airtable, Telegram, transactional e-mail |

## Configuration

Copy `api/.env.example` to `api/.env` and fill in your own keys. Secrets are never stored in the code.

## How it was built

Designed and built end to end by Sebastian Dymarkowski, the owner of MS Gates, working AI-native with Claude as a coding partner.

Contact: [buzzwind.ai](https://buzzwind.ai)
