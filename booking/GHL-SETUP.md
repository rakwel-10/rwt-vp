# GoHighLevel ↔ booking portal

Two directions:

1. **GHL → portal** (`/booking/api/ghl-webhook.php`): GHL tells the portal
   about purchases, renewals, plan changes, cancellations, failed payments
   and refunds. The portal creates the guest's account and adds their hours.
2. **Portal → GHL** (an Inbound Webhook workflow): the portal tells GHL to
   send an email or text (welcome, sign-in link, booking confirmed, …).

Both use repository secrets, written to the server on every deploy:

| GitHub secret | What |
|---|---|
| `BOOK_WEBHOOK_SECRET` | A long random string. GHL must send it with every webhook. |
| `BOOK_GHL_NOTIFY_URL` | The URL of the GHL Inbound Webhook trigger (direction 2). |

## 1. GHL → portal

**URL** (the secret on the end, because GHL's plain Webhook action cannot
add headers):

```
https://radiantwavelounge.com/booking/api/ghl-webhook.php?key=YOUR_SECRET
```

A Custom Webhook action may instead send the header
`X-Webhook-Secret: YOUR_SECRET` (or `Authorization: Bearer YOUR_SECRET`).

The contact's name, email, phone, address and id come with every GHL
webhook automatically. Add these under **Custom Data**:

| Key | Value |
|---|---|
| `event_type` | `purchase`, `renewal`, `upgrade`, `cancellation`, `payment_failed` or `refund` |
| `tier_slug` | `pass_1hr`, `pass_3hr`, `pass_10hr`, `mem_recharge`, `mem_restore`, `mem_radiate` (the checkout names `hour-1`, `vita-restore` … and product names also work) |
| `ref` | The order / invoice / transaction id merge field. Optional but recommended: it stops a resent webhook adding hours twice, and a `refund` needs it. |

What each event does:

| event_type | Effect |
|---|---|
| `purchase` (pass) | Adds the hours, use within 90 days. Ten-Hour Pack also allows walk-ins. |
| `purchase` (membership) | Membership active; adds the month's hours (Radiate: unlimited); sets guest passes. |
| `renewal` | Adds the month's hours on top of what is left (roll-over); guest passes reset; reactivates after a failed payment. |
| `upgrade` | Any plan change. Adds only the difference in monthly hours (e.g. Recharge → Restore adds 16); guest passes replaced, not stacked. |
| `cancellation` | Membership hours and guest passes go to 0. One-time passes are kept. |
| `payment_failed` | Membership paused (`past_due`): no new bookings until it renews. |
| `refund` | Removes the unused hours of the pass whose `ref` matches. |

For memberships, `purchase` and `renewal` are interchangeable: the portal
looks at the account. No membership yet → a start (welcome message); same
plan → a renewal; a different plan → a plan change. So one "every payment
→ `purchase`" workflow covers all six products.

Without a `ref`, a repeat within 10 minutes (renewals: the same day) is
treated as the same event.

Every request, accepted or not, is kept in the `webhook_logs` table
(the secret is removed first). Responses: `200` applied or already applied,
`401` wrong secret, `422` something missing (the message says what).

### Sample bodies

The plain Webhook action sends roughly this (contact fields at the top,
Custom Data inside `customData`):

```json
{
  "contact_id": "x8Yk3…",
  "first_name": "Ava", "last_name": "Stone", "full_name": "Ava Stone",
  "email": "ava@example.com", "phone": "+15405550100",
  "address1": "1 Main St", "city": "Leesburg", "state": "VA", "postal_code": "20175",
  "customData": { "event_type": "purchase", "tier_slug": "pass_3hr", "ref": "ord_7Hq2…" }
}
```

```json
{ "email": "ben@example.com", "contact_id": "…", "full_name": "Ben Ray",
  "customData": { "event_type": "renewal", "tier_slug": "mem_restore", "ref": "inv_00412" } }
```

```json
{ "email": "ben@example.com", "contact_id": "…",
  "customData": { "event_type": "upgrade", "tier_slug": "mem_radiate", "ref": "sub_91_change_1" } }
```

```json
{ "email": "ben@example.com", "contact_id": "…", "customData": { "event_type": "cancellation" } }
```

```json
{ "email": "ben@example.com", "contact_id": "…", "customData": { "event_type": "payment_failed" } }
```

```json
{ "email": "ava@example.com", "contact_id": "…", "customData": { "event_type": "refund", "ref": "ord_7Hq2…" } }
```

A flat body (`{"event_type": "...", "email": "...", "tier_slug": "..."}`)
works too.

## 2. Portal → GHL

The portal POSTs JSON to `BOOK_GHL_NOTIFY_URL`, retrying for up to about
two days if GHL does not answer `2xx`. Every message has:

`event, message_id, email, full_name, first_name, last_name, phone,
ghl_contact_id, plan, portal_url`

plus, by event:

| event | Extra fields | Send |
|---|---|---|
| `welcome` | `link`, `link_expires_hours`, `link_expires_days` (90), `tier_name`, `hours_added`, `use_by` (passes) | "Your Lounge time is ready" + the sign-in button |
| `hours_added` | `link`, `tier_name`, `hours_added`, `use_by` | Returning guest bought more hours |
| `membership_started` | `link`, `tier_name`, `hours_added`, `unlimited`, `guest_passes` | Returning guest started a membership |
| `membership_renewed` | `tier_name`, `hours_added`, `hours_total`, `guest_passes`, `unlimited` | Monthly refill |
| `plan_changed` | `tier_name`, `previous_tier`, `hours_added`, `guest_passes`, `unlimited` | Upgrade / change |
| `membership_cancelled` | `tier_name`, `hours_forfeited` | Cancellation confirmation |
| `payment_failed` | `tier_name` | "Update your payment to keep booking" |
| `login_link` | `link`, `link_expires_minutes` | Sign-in link the guest asked for |
| `booking_confirmed` | `visit_date`, `visit_time`, `visit_end_time`, `visit_hours`, `guest`, `guest_name`, `hours_used`, `calendar_url`, `manage_url` | Confirmation |
| `booking_cancelled` / `booking_rescheduled` | the visit fields + `refunded`, `hours_returned`, `guest_pass_returned` | Change notice |
| `reminder_24h` / `reminder_2h` | visit fields | Reminders (Step 6) |

In the GHL workflow, use the Inbound Webhook trigger, then **If/Else on
`event`**, one branch per message. Map `email` to the contact so the email
goes to the right person.
