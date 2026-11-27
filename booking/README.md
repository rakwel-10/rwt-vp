# Radiant Wave Lounge — booking portal

Lives at **https://radiantwavelounge.com/booking**. Core PHP 8.1+ (runs on the hosting default 8.1; move to 8.3 when GoDaddy allows),
MySQL/MariaDB, no build step. Deployed with the rest of the site by
`.github/workflows/deploy-godaddy.yml` on every push to `main`.

Built from *Radiant Wave Lounge Master Build Specification* (Nov 2026), with
these agreed changes:

| Spec | Built as | Why |
|---|---|---|
| Passwords (set / forgot / reset pages) | One-time email sign-in links | Guests can book straight after paying; nothing to remember. |
| PHPMailer over SMTP | Events sent to a GoHighLevel workflow, which sends the email/SMS | hello@radiantwave.com is Microsoft 365, which is retiring password SMTP; all messaging stays in GHL. |
| `.ics` attached to the email | "Add to calendar" link served by `ics.php` | GHL emails cannot carry attachments. |
| Refills on the 1st | Refills on each member's GHL billing date (the `renewal` webhook) | GHL bills on the sign-up date. |
| 09:00–18:00 placeholder hours | Mimi's approved hours | Mon–Tue 9–5, Wed 9–7, Thu–Fri 9–5, Sat 9–1. |
| Tailwind via CDN | The funnel's own type and colours | Same look as the funnel; the Tailwind CDN is not for production. |
| — | Ten-Hour Pack walk-ins, logged by an admin | Approved perk missing from the spec. |

## Layout

```
booking/
  .htaccess              HTTPS only, blocks app/, no caching of account pages
  index.php              -> dashboard, or sign-in
  login.php              ask for a sign-in link
  auth.php               opens a sign-in link (?t=...)
  logout.php
  dashboard.php          balances, guest passes, upcoming visits
  book.php               calendar, start times, length, guest
  my-bookings.php        upcoming / past, cancel and reschedule
  policy.php             ?slug=rules|refund-policy|terms|privacy
  ics.php                calendar file for one visit (signed link)
  api/
    ghl-webhook.php      purchase / renewal / upgrade / cancellation / payment_failed / refund (see GHL-SETUP.md)
    availability.php     open start times for a day (JSON)
  admin/
    index.php            master schedule, manual booking, walk-ins
    clients.php          search
    client-view.php      wallets, ledger, adjustments, tier/status
    settings.php         capacity, hours, windows, webhook secret, GHL notify URL
    blackouts.php
    policies.php
    webhooks.php         incoming GHL log
    notifications.php    outgoing GHL messages and retries
  assets/                booking.css, booking.js
  app/                   never served (blocked twice: .htaccess here and in app/)
    bootstrap.php
    config/env.php       written by the deploy from GitHub secrets
    lib/                 db, settings, auth, csrf, credits (FIFO), availability,
                         bookings, ghl (outbox), views
    views/               page layout pieces
    cron/                send_reminders.php, daily_maintenance.php
    sql/schema.sql       the database, version 1
    storage/             runtime files (git-ignored)
```

## Rules the code enforces

- **Capacity:** `chair_capacity` chairs (8) per hour. A multi-hour visit
  needs a free chair in every hour. A guest takes a second chair.
- **Credits:** 1 credit = 1 hour. Draw from the batch that expires first;
  membership credits (no expiry) last. A batch only pays for a visit that
  ends on or before its expiry date.
- **Vita Radiate:** no credits taken; at most `unlimited_active_cap` (5)
  upcoming visits.
- **Booking window:** 60 / 30 / 14 / 7 days by plan (priority 1–4), checked
  on the server as well as in the calendar.
- **Guest passes:** Restore 1, Radiate 2 a month, reset on the billing date,
  never stacked on an upgrade. Pass holders cannot bring guests.
- **Cancel / reschedule:** 24 h or more ahead refunds hours and guest pass to
  the exact batches used; later, or a no-show, forfeits them.
- **Membership cancelled:** membership hours and guest passes go to zero
  at once; one-time passes are untouched.
- **Payment failed:** status `past_due`; no new bookings, balances kept.
