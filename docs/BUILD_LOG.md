# Build log

## 2026-11-15 — Phase A

### Discovery
- See `docs/DISCOVERY.md`. Key findings: the Hostinger site was a Node.js app (from the earlier placeholder), GitHub auto-deploy on `main` already active, MX points to Google, no Hostinger mail order.
- Tag `pre-rebuild-2026-11` created locally; pushing tags is refused by this session's Git proxy (HTTP 403), so the same commit (10b459c) is on branch `archive/pre-rebuild-2026-11`.
- No legacy store existed, so no `legacy/store-2026` branch.
- The build container's network allowlist did not include lodgingeo.com; a personal `lodgingeo` environment was created (lodgingeo.com, www.lodgingeo.com, api.indexnow.org, package registries) for live verification and IndexNow.

### Build decisions not covered by the brief
- **CSRF without sessions.** CSRF tokens are HMACs bound to a signed render timestamp, plus a same-origin check on every POST. This keeps HTML cacheable for 10 minutes (§11) while forms still carry a CSRF token and a signed timestamp (§8). Sessions start only when a visitor lands with UTM tags or an external referrer (server-side attribution fallback).
- **Config outside the web root.** The Hostinger upload API writes only inside `public_html`, so `inc/bootstrap.php` moves an uploaded `public_html/.lodgingeo-config.incoming.php` to `../lodgingeo-config.php` on the next request. The incoming file is HTTP-denied (dotfile rule) and outputs nothing if executed.
- **Mail transport.** No Hostinger mailbox can be created (no mail order; MX at Google). The server config starts with `MAIL_TRANSPORT = mail` (PHP `mail()` on Hostinger) so notifications go out now; switching to SMTP is a config change once credentials exist.
- **City column.** Public pages use `ld_city` (our matched city), never the client-input `city`, to respect the privacy rule in §10.
- **Interim meanings.** `columns.json` carries one-line meanings written from the brief for Phase A; Phase B replaces them with the Column guide text. Change-type meanings on the history page (`field_added`, `reopened`, …) and the descriptions of `neighbourhood_momentum_12m` and `stable_recommendations_*` are my reading of the names; check them against the Column guide.
- **Sample coverage.** Only the top 10 of the 32 sample countries are known before Phase B, so `/coverage/` lists those ten; the full list is generated from the workbook. Kinds of places to stay are listed only once the workbook's `category` / `categories` values exist.
- **Release log.** Per-month change counts are not in the brief, so `/releases/` lists the 22 months without counts until Phase B (`releases.json` then carries counts by `cycle_month`).
- **Sample file size.** Left out until Phase B reads it from the final file.
- **Redirects.** Git history only ever served `/`. The pre-repository site's URLs are unknown, so `data/redirects.csv` maps common legacy patterns of a hotel-database site (e.g. `/sample`, `/pricing`, `/contact-us`, `/hotel-email-list`) to the nearest topical page, never all to `/`. Search Console's "Not found" report will reveal the real old URLs; add them to the CSV.
- **Link underline.** In-text links have a light underline (darker on hover) because colour-only links fail WCAG 1.4.1 (Lighthouse `link-in-text-block`). Navigation and buttons underline on hover only.
- **Retention.** A purge runs on roughly 1 in 20 form submissions: leads and messages older than 24 months, rate-limit records older than 2 days (as stated on `/privacy/`).
- **Sample licence.** `/terms/` states that the free sample is covered by the data licence.
- **Free-mail list.** Gmail, Outlook, Yahoo and ~60 other consumer domains are flagged (not rejected) in owner notifications.

### Tests
- `php tests/smoke_test.php`: 941 checks passed (26 sitemap pages, every internal link and anchor, redirects, denied paths, budgets, both forms, pending and download paths, tokens, WhatsApp).

### Lighthouse (mobile, local `php -S`, Lighthouse 12)

| Page | Performance | Accessibility | Best practices | SEO |
|---|---|---|---|---|
| `/` | 100 | 100 | 100 | 100 |
| `/hotel-database-sample/` | 100 | 100 | 100 | 100 |
| `/data/hotel-prices-by-booking-site/` | 100 | 100 | 100 | 100 |
| `/data-dictionary/` | 100 | 100 | 100 | 100 |
| `/contact/` | 100 | 100 | 100 | 100 |

First run scored Accessibility 96 (`link-in-text-block`); fixed as noted above.

### Deploy (2026-11-15)
- PR #2 (CI green on PHP 8.2) squash-merged. The Node.js auto-deploy built `main` and failed (no package.json); the old placeholder stayed live.
- `hosting_deploy` with `type: static` refused: the website is registered as Node.js. Deployed `main` as an archive (`hosting_websites_deploy-static-site-archive`). The site returned the intended fail-closed 500 until the config was uploaded and moved out of `public_html` on the next request.
- Database `u742794872_lodgingeo` created; the schema self-migrated on first use.
- PHP switched 8.3 → 8.5; cache cleared; Node.js Git auto-deployment removed.
- PR #3 added `tests/live_check.php` and the maintenance hook; redeployed by archive.
- Live forms tested with `maher+test-*@lodgingeo.com`, rows verified and then erased; error log empty. IndexNow ping: HTTP 202.
- Hostinger upload credentials expire within a few hours; generate new ones for each upload.

### Website recreated as PHP (2026-11-15)
- Backed up leads and messages with the new maintenance `export` job (both empty), deleted the Node.js website entry, recreated `lodgingeo.com` as a regular website on order 68992684. The database, SSL and CDN settings survived.
- `hosting_deploy` (git, `main`, type static/PHP) with auto-deploy; PHP 8.5; config re-uploaded; live check 111/111.
- SPF widened to include Google Workspace and the server's IPv4/IPv6 addresses.

### Email and Search Console (2026-11-17)
- Server config switched to `MAIL_TRANSPORT = smtp` (Google Workspace, `smtp.gmail.com:465`, app password). Uploaded as the incoming config; bootstrap replaced the previous file.
- Live form test (sample + both contact forms) passed with 303s; test rows erased via the maintenance hook.
- Search Console TXT record added at `@` together with the SPF record.
- Hostinger connector sign-in expired during the error-log check; error log not yet read.

## 2026-12-02 — Form spam fix

### Step 1: what was enforced (code audit)
- **Enforced on the server for both endpoints** (`/sample-request/`, `/contact-submit/`): honeypot, signed timestamp with the 3-second minimum and 24-hour maximum, CSRF token bound to the render, same-origin check, disposable-domain list, rate limits. Nothing relied on HTML alone.
- **Gaps that let spam through:**
  - Tokens were stateless and reusable: a bot could fetch a page once, wait 3 seconds and post with the same `ts`/`csrf` pair for 24 hours.
  - The contact acknowledgement repeated the visitor's whole message, company and countries to whatever address was typed, so the form could be used to send spam to third parties under our name.
  - Rate limits counted only accepted submissions, and each address could receive up to 3 visitor emails a day.
  - Turnstile support existed but was never active (no keys), and the CSP lacked `connect-src` for it.
  - Hard failures showed an error page, telling bots which check they hit.
  - Behind the Hostinger CDN, `REMOTE_ADDR` may be a CDN address (to be confirmed with `spam_summary`'s `proxy_headers_seen`); `CLIENT_IP_HEADER` can now name the header that carries the visitor IP.
- **Stored data** (from the PII-free `spam_summary` job, run 2026-12-02 15:45 UTC; aggregates only):
  - **Where:** almost all of it is the sample form on the home page. `leads` had 9,107 rows, 9,099 from `/`, 8 from `/hotel-database-sample/`. Contact `messages` had only 4 rows (2 short, 2 full).
  - **When:** it started on 2026-11-30 (1,820 that day), then 4,273 on 12-01 and 3,008 on 12-02 before the fix. It ran steadily around the clock (about 315–550 per UTC hour), a bot pattern rather than people.
  - **What they have in common:** 9,096 of 9,107 leads have a link or domain in the **name** field and no links elsewhere. 9,096 also have an empty referrer and landing page, so the page's JavaScript never ran (direct POSTs). 8,984 use free-mail addresses (7,547 gmail.com, then yahoo.com, hotmail.com, icloud.com, outlook.com).
  - **Interpretation:** the abuse targeted *other people*, not only the owner. The bot put a spam link in the name and a victim's address in the email field, so the site's "Hello {name}" sample email delivered the link to the victim through our Google SMTP account. Every attempt also produced an owner notification.
  - **Senders:** the user agents are desktop Chrome strings across Windows versions. The top 10 IP-hash prefixes hold 167–195 rows each, and only 4 rows came within 60 seconds of the same hash. That is spread wide and stays under a 5-per-hour per-IP limit, so rate limiting alone could not have stopped it.
  - **Proxy headers:** requests reach PHP with `X-Forwarded-For`, `X-Forwarded-Proto` and `X-Real-IP` (Hostinger CDN); see the `ip_check` result below.
  - **Contact messages:** 4 low-volume rows from .ru and unrelated domains, 1 with a link in the name and 2 with a single link (.org, .site). None had 2+ links.
- **Turnstile keys installed** 2026-12-02 ~15:50 UTC through the server config (never in Git). The widget is live on all three forms, the CSP is updated, and a POST without a token is refused (`tests/live_check.php`: 130 passed).

### What changed
- Pipeline for every form: Turnstile → hard checks → field validation → combined rate limit → content flags.
- **Turnstile** (Managed mode, one widget per form, `data-action` per form): verified server-side against `siteverify` with the secret and visitor IP before anything is saved or emailed; fails closed with "Please try again, or email maher@lodgingeo.com." Keys are read only from `lodgingeo-config.php`; without them the forms keep working on the other checks and log a warning. CSP allows `https://challenges.cloudflare.com` in `script-src`, `frame-src` and `connect-src` when enabled.
- **Hard failures** (honeypot, too fast, bad timestamp/CSRF, cross-origin, rate limit): saved with `is_spam = 1` and `spam_reason`, no email, normal success response. Spam leads never get a working download link.
- **Content flags** (2+ links in the message, a link in the name or company, a term from `data/spam_terms.txt`): saved with `is_spam = 1`, no auto-reply, owner email subject starts `[Lodgingeo][Possible spam]`.
- **Outgoing mail:** the acknowledgement now says only "We got your message and will reply within 24 hours.", signed Ahmed Maher, Lodgingeo, and repeats nothing but the name. At most one acknowledgement or sample email per address per 24 hours; visitor emails go out only after every check passes.
- **Rate limit:** 5 saved submissions per IP hash per hour across all forms (spam included), 3 per email per day.
- Schema v2 adds `is_spam` and `spam_reason` to `leads` and `messages`.
- Bootstrap now invalidates the opcode cache when it installs a new server config, so a new config takes effect at once.
- Privacy page mentions Cloudflare Turnstile; forms show a `<noscript>` hint with the email address.
- Smoke test: 989 checks, using only Cloudflare's published Turnstile test keys (always-pass `1x…AA`, always-fail `2x…AA`, dummy token).
