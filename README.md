<div align="center">

# 📧 MailDesk

### Email Marketing SaaS

**Send campaigns people actually asked for.**

A self-hosted, permission-based email marketing platform for small
businesses and agencies — subscriber lists, double opt-in consent, segments,
sanitized HTML templates, campaign scheduling, one-click unsubscribe, and
automatic suppressions. Opt-in lists only: no purchased lists, no spam, no
fake sending.

[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![MySQL 8](https://img.shields.io/badge/MySQL-8-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com/)
[![No framework](https://img.shields.io/badge/Stack-Core%20PHP%20%2B%20vanilla%20JS-informational)](#-tech-stack)
[![Live Demo](https://img.shields.io/badge/Live%20Demo-Try%20it%20now-success)](https://shubhamgautambagde.github.io/email-marketing-saas/demo/)

</div>

---

## 🚀 Live Demo

### 👉 [Try MailDesk in your browser](https://shubhamgautambagde.github.io/email-marketing-saas/demo/)

A **working interactive demo** — write a campaign with `{{name}}` variables,
manage a recipient list with consent states, watch the live email preview,
run a labelled send simulation, and explore lists, segments, suppressions,
and a webhook simulator. Sample data is saved only in your browser; the full
PHP + MySQL app needs your own hosting and does not run on GitHub Pages.

> **Honest limit:** "send" in the demo is a clearly labelled simulation — no
> email leaves the page, and simulated opens/clicks are generated in your
> browser, not real delivery data.

---

## ✨ Features

### ✅ Confirmed consent
- **Double opt-in** confirmation links for new subscribers.
- CSV import (paste or upload) requires a **consent attestation + source** —
  otherwise subscribers stay *pending* until they confirm. There is no
  purchased-list or spam workflow.
- A consent-event log per subscriber, with source and time.

### 👥 Lists & segments
- Organize consenting subscribers into lists and saved segments with live
  counts, search, filters, and pagination.
- Subscriber search/filter, CSV export, and per-subscriber history.

### 🎨 Templates & campaigns
- **Sanitized HTML templates** (scripts, event handlers, and `javascript:`
  links stripped) with live preview.
- Campaign lifecycle: draft → scheduled → queued → sending → sent /
  cancelled / `blocked_no_provider`, with per-recipient states.
- Scheduling, test sends (also require a connected provider), queueing with
  **duplicate-send prevention**, and server-side quota enforcement.

### 🚫 Suppressions & unsubscribe
- One-click unsubscribe links, including `List-Unsubscribe-Post` support.
- Unsubscribes, hard bounces, and spam complaints are **suppressed
  automatically**, removed from queues, and **re-checked at send time** —
  never emailed again.

### 📬 Delivery webhooks & reporting
- Secret-protected, idempotent provider webhooks update per-message states
  for delivered, bounced, complaint, open, click, and unsubscribe events.
- Per-campaign queued / sent / bounced / unsubscribed counts from real data.
- Sample plans with subscriber + monthly-send quotas, an admin area
  (set user plan/role), and an audit log.
- Account settings: profile, password change, data export, account deletion.

### Core workflow
Create list → add/import consenting subscribers (attest consent, or leave
them pending for double opt-in) → create template → create campaign (list,
template, optional schedule) → **Queue** (only subscribed, non-suppressed
members; duplicates impossible) → **Send now** or let cron send it.

---

## 🛠 Tech Stack

| Layer | Technology |
|---|---|
| Backend | Core PHP 8.1+ (target 8.3), no framework |
| Database | MySQL 8 (PDO prepared statements); labelled SQLite demo fallback |
| Frontend | Vanilla HTML / CSS / JavaScript — no build chain |
| Sending | Owner's own SMTP / mail provider (not connected by default) |
| Hosting | cPanel / shared hosting friendly, or any VPS |

---

## 💰 Pricing

Sample plans in INR from the code — the owner sets real prices and connects
a payment gateway before charging anyone. No payment gateway is connected in
this build, so an admin sets plans manually.

| Plan | Price | Subscribers | Sends / month |
|---|---|---|---|
| **Free** (sample) | **₹0/month** | 500 | 1,000 |
| **Growth** (sample) | **₹999/month** | 5,000 | 25,000 |
| **Pro** (sample) | **₹2,999/month** | 25,000 | 150,000 |

All plans include lists, segments, templates, suppression handling, and
reporting, with quotas enforced server-side.

---

## 📦 Installation

**Requirements:** PHP 8.1+ (target 8.3) with `pdo_mysql` and `mbstring`;
MySQL 8; cron for scheduled campaigns; your own SMTP/provider for sending.

### Quick demo (SQLite, no setup)

```bash
php -S localhost:8080 -t public
# open http://localhost:8080  → Register (first account = admin)
```

Without `config.php` the app runs in labelled demo mode on SQLite
(`storage/demo.sqlite`, auto-created). Production must use MySQL.

### Production install (MySQL, cPanel-friendly)

1. Create a MySQL 8 database + user with least privileges.
2. Upload the files and point the domain document root at `public/`
   (preferred). If you cannot, the bundled `.htaccess` routes into `public/`
   and blocks private folders — verify it works on your host.
3. Copy `config.example.php` → `config.php` and fill in the DB credentials,
   `base_url`, and a long random `webhook_secret`. Keep
   `'mail_enabled' => false` until SMTP + SPF/DKIM/DMARC are ready.
4. Import `database/schema.sql` (phpMyAdmin) or visit `?r=install`.
5. Register — the **first account becomes admin**. Then lock/remove the
   install page if you wish.
6. Schedule the campaign processor cron every 5 minutes:
   ```cron
   */5 * * * * php /path/to/scripts/cron.php
   ```
7. Point provider webhooks at `https://your-domain/?r=webhook` with header
   `X-Webhook-Secret: <your secret>` and a JSON body like:
   ```json
   {"event_id":"unique-id","type":"hard_bounce|complaint|delivered|open|click|unsubscribe","email":"a@b.com","campaign_id":123}
   ```
   Duplicate `event_id`s are ignored (idempotent); bounces/complaints
   auto-suppress the address.

### Tests

```bash
php tests/run.php   # 32 checks, in-memory SQLite, no network/real email
```

Covers consent, suppression-never-send, duplicate-send prevention,
blocked-without-provider, send-time suppression skip, unsubscribe link,
webhook bounce + idempotency, sanitizer, and quota/ownership basics.

---

## 🧪 Demo vs. Full App — Honest Limits

| | Browser demo | Full self-hosted app |
|---|---|---|
| Campaign builder & preview | ✅ In-browser, sample data | ✅ Real lists, templates, scheduling |
| Sending email | ❌ Labelled simulation only | ✅ Via **your own SMTP/provider** |
| Opens / clicks | Simulated in your browser | From provider webhooks only |
| Payments | ❌ No checkout | ❌ Not connected — admin sets plans |

- **Email sending / SMTP is not connected by default.** Campaigns can be
  built, queued, and scheduled, but with `mail_enabled=false` nothing is
  sent and the campaign is marked `blocked_no_provider`. The app never fakes
  a send or a delivery. To send for real, configure a mail transport/SMTP,
  verify a sending domain (**SPF/DKIM/DMARC**), set
  `'mail_enabled' => true` in `config.php`, and test carefully.
- "Sent" in reports means *handed to the mail transport*; delivered/bounced
  status comes only from provider webhooks.
- **Payments are not connected** and prices are samples; plan changes are
  done by an admin until the owner integrates a gateway with verified
  webhooks.
- Privacy/Terms pages are placeholders for owner/legal review, and you
  remain responsible for sending-domain authentication and legal compliance.

---

## 📁 Project Structure

```
public/index.php      Front controller + all pages (?r=…)
public/assets/        CSS / JS (vanilla, no build chain)
app/core.php          Domain logic (testable)
app/bootstrap.php     Config, DB, session, CSRF helpers
database/schema.sql   MySQL schema
scripts/cron.php      Scheduled-campaign processor (CLI)
demo/index.html       Static interactive demo (GitHub Pages)
tests/run.php         Acceptance tests
config.example.php    Copy to config.php (never ship real secrets)
storage/              Demo SQLite + runtime files
```

---

## 🔐 Security Notes

- `password_hash` passwords, session regeneration, HttpOnly/SameSite
  cookies, CSRF tokens on all state-changing forms, and login throttling.
- Ownership checks on every record (no cross-tenant access), PDO prepared
  statements, output escaping, and an HTML sanitizer that strips scripts,
  handlers, and `javascript:` URLs.
- Suppression is re-checked at send time, so an address that unsubscribed,
  bounced, or complained can never slip back into a queue.
- Provider webhooks require the `X-Webhook-Secret` header and are
  idempotent — never trust an unsigned event.
- Keep `config.php` (with its webhook secret) private and never commit it;
  serve over HTTPS.

---

## 🗺️ Roadmap / Owner Setup Checklist

**Before launch**
- [ ] Configure SMTP/provider and verify SPF/DKIM/DMARC on your domain
- [ ] Set real plan prices; connect a payment gateway with signed webhooks
- [ ] Review Privacy/Terms pages; set a long random `webhook_secret`

**Roadmap**
- Real SMTP/provider API integration + connection-test UI
- Payment gateway with signed webhooks; password-reset email (needs mail)
- Open/click tracking pixels/links via provider, team roles,
  backup/restore runbook, legal review

---

<div align="center">

**MailDesk** — permission-based email marketing, self-hosted.

Built by **Shubham Bagde** · [Live Demo](https://shubhamgautambagde.github.io/email-marketing-saas/demo/) · [GitHub](https://github.com/shubhamgautambagde/email-marketing-saas)

</div>
