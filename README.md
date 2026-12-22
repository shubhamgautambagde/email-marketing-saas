# Email Marketing SaaS (012)

Core PHP 8.3 + MySQL (no framework). Permission-based email campaigns for small
businesses/agencies: subscriber lists, confirmed consent (double opt-in),
segments, sanitized HTML templates, campaign scheduling/queuing, one-click
unsubscribe, suppression management, delivery/bounce webhooks, reporting,
sample plans with quota enforcement, and an admin area.

## Honest status — what is NOT connected
- **Email sending / SMTP: NOT connected by default.** Campaigns can be built,
  queued and scheduled, but with `mail_enabled=false` nothing is sent and the
  campaign is marked `blocked_no_provider`. The app never fakes a send or a
  delivery. To send for real the owner must configure a mail transport/SMTP on
  the server, verify a sending domain (SPF/DKIM/DMARC), set
  `'mail_enabled' => true` in `config.php`, and test carefully. "Sent" in
  reports means *handed to the mail transport*; delivered/bounced only come
  from provider webhooks.
- **Payments: NOT connected.** Prices shown are **sample pricing**; plan
  changes are done by an admin until the owner integrates a payment gateway
  with verified webhooks.
- **Privacy/Terms pages are placeholders** for owner/legal review.
- No purchased/spam lists: import requires a consent attestation + source.

## Quick demo (SQLite, no setup)
```bash
php -S localhost:8080 -t public
# open http://localhost:8080  → Register (first account = admin)
```
Without `config.php` the app runs in labeled demo mode on SQLite
(`storage/demo.sqlite`, auto-created). Production must use MySQL.

## Production install (MySQL, cPanel-friendly)
1. PHP 8.1+ (target 8.3) with `pdo_mysql`, `mbstring`. Create a MySQL 8
   database + user with least privileges.
2. Upload files; point the domain document root at `public/` (preferred).
   If you cannot, the bundled `.htaccess` routes into `public/` and blocks
   private folders — verify it works on your host.
3. Copy `config.example.php` → `config.php`, fill DB credentials,
   `base_url`, a long random `webhook_secret`. Keep `mail_enabled=false`
   until SMTP + SPF/DKIM/DMARC are ready.
4. Import `database/schema.sql` (phpMyAdmin) or visit `?r=install`.
5. Register — **the first account becomes admin**. Then lock/remove the
   install page if you wish.
6. Cron for scheduled campaigns (every 5 minutes):
   `php /path/to/scripts/cron.php`
7. Provider webhooks: POST JSON to `https://your-domain/?r=webhook` with
   header `X-Webhook-Secret: <your secret>` and body
   `{"event_id":"unique-id","type":"hard_bounce|complaint|delivered|open|click|unsubscribe","email":"a@b.com","campaign_id":123}`.
   Duplicate `event_id`s are ignored (idempotent). Bounces/complaints
   auto-suppress the address.

## Core workflow
Create list → add/import consenting subscribers (attest consent, or leave
unchecked for pending double opt-in with a confirmation link) → create
template → create campaign (choose list/template, optional schedule) →
**Queue** (only subscribed, non-suppressed members; duplicates impossible) →
**Send now** or cron. Test sends also require a connected provider.
Unsubscribe links (incl. `List-Unsubscribe-Post` one-click) suppress the
address and cancel queued recipients. Suppression is re-checked at send time.

## Features
- Auth: register/login/logout, `password_hash`, session regeneration,
  HttpOnly/SameSite cookies, CSRF on all state-changing forms, login throttle.
- Ownership checks on every record (no cross-tenant access), PDO prepared
  statements, output escaping, HTML sanitizer (scripts/handlers/`javascript:`
  stripped).
- Subscribers: search/filter/pagination, CSV import (paste or upload) +
  export, consent log per subscriber.
- Lists, saved segments with live counts, templates with preview.
- Campaigns: draft/scheduled/queued/sending/sent/cancelled/
  blocked_no_provider, per-recipient states, reports + delivery events.
- Suppressions: manual + automatic (unsubscribe/bounce/complaint).
- Sample plans (Free/Growth/Pro) with server-side subscriber & monthly-send
  quota enforcement; admin can set user plan/role; audit log.
- Settings: profile, password change, data export, account deletion.

## Tests
```bash
php tests/run.php   # 32 checks, in-memory SQLite, no network/real email
```
Covers consent, suppression-never-send, duplicate-send prevention,
blocked-without-provider, send-time suppression skip, unsubscribe link,
webhook bounce + idempotency, sanitizer, quota/ownership basics.

## Structure
```
public/index.php      front controller + all pages
public/assets/        CSS/JS (vanilla, no build chain)
app/core.php          domain logic (testable)
app/bootstrap.php     config, DB, session, CSRF helpers
database/schema.sql   MySQL schema
scripts/cron.php      scheduled-campaign processor (CLI)
tests/run.php         acceptance tests
config.example.php    copy to config.php (never ship real secrets)
```

## Roadmap / owner TODO
Real SMTP/provider API integration + connection test UI, payment gateway with
signed webhooks, password-reset email (needs mail), open/click tracking
pixels/links via provider, team roles, backup/restore runbook, legal review.

## Pricing (sample, INR)

| Plan | Price | Subscribers | Sends / month |
|---|---|---:|---:|
| Free (sample) | ₹0/month | 500 | 1,000 |
| Growth (sample) | ₹999/month | 5,000 | 25,000 |
| Pro (sample) | ₹2,999/month | 25,000 | 150,000 |

These are sample prices and limits in `app/core.php`; no payment gateway is
connected, so an admin sets plans manually until the owner integrates one.

## Static demo

`demo/index.html` is a self-contained static preview for GitHub Pages. It does
not run the PHP + MySQL application, send email, or store data. Run the full
app on your own PHP hosting as described above.

Repository: https://github.com/shubhamgautambagde/email-marketing-saas
