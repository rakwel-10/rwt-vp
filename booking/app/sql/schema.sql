-- ============================================================================
-- Radiant Wave Lounge - Booking & Credit Platform
-- Database schema, version 1.
--
-- Load into an EMPTY database (phpMyAdmin > Import, or the portal applies it
-- itself on first run). MySQL 5.7+ / MariaDB 10.3+, InnoDB, utf8mb4.
--
-- Times: every date and time in this database is Lounge local time (the
-- `timezone` setting, America/New_York by default). The PHP code writes all
-- timestamps itself rather than relying on the server's NOW(), because shared
-- hosting MySQL runs on its own clock and zone.
--
-- Credits: 1 credit = 1 Lounge hour. Every change to a balance is written to
-- credit_transactions, so any balance can be rebuilt from the ledger.
-- ============================================================================

SET NAMES utf8mb4;
SET foreign_key_checks = 0;

-- ---------------------------------------------------------------------------
-- Settings the admin can change without touching code.
-- ---------------------------------------------------------------------------
CREATE TABLE system_settings (
  setting_key   VARCHAR(64)  NOT NULL,
  setting_value TEXT         NOT NULL,
  updated_at    DATETIME     NOT NULL,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- What can be bought. One row per GHL product.
--   credits_per_period  NULL = unlimited (Vita Radiate)
--   expires_days        NULL = no expiry (membership credits roll over)
--   priority_level      1 = earliest access ... 4 = standard
--   ghl_aliases         other names GHL may send for this product,
--                       comma separated (e.g. the checkout page slug)
-- ---------------------------------------------------------------------------
CREATE TABLE tiers (
  slug                 VARCHAR(32)   NOT NULL,
  name                 VARCHAR(80)   NOT NULL,
  kind                 ENUM('one_time','membership') NOT NULL,
  price_cents          INT UNSIGNED  NOT NULL,
  credits_per_period   SMALLINT UNSIGNED NULL,
  expires_days         SMALLINT UNSIGNED NULL,
  guest_passes_month   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  priority_level       TINYINT UNSIGNED NOT NULL,
  walk_ins             TINYINT(1)    NOT NULL DEFAULT 0,
  ghl_aliases          VARCHAR(255)  NOT NULL DEFAULT '',
  sort_order           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Guests and admins. Sign-in is by one-time email link (login_tokens);
-- password_hash is kept for a possible password option later and is NULL
-- for everyone today.
-- ---------------------------------------------------------------------------
CREATE TABLE users (
  id                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ghl_contact_id          VARCHAR(64)  NULL,
  full_name               VARCHAR(160) NOT NULL DEFAULT '',
  email                   VARCHAR(190) NOT NULL,
  phone                   VARCHAR(40)  NULL,
  address                 VARCHAR(255) NULL,
  avatar_file             VARCHAR(80)  NULL,
  password_hash           VARCHAR(255) NULL,
  role                    ENUM('client','admin') NOT NULL DEFAULT 'client',
  membership_tier         VARCHAR(32)  NULL,
  membership_status       ENUM('none','active','past_due','cancelled') NOT NULL DEFAULT 'none',
  membership_started_at   DATETIME     NULL,
  membership_renewed_at   DATETIME     NULL,
  guest_passes_remaining  TINYINT UNSIGNED NOT NULL DEFAULT 0,
  policy_accepted_at      DATETIME     NULL,
  last_login_at           DATETIME     NULL,
  is_active               TINYINT(1)   NOT NULL DEFAULT 1,
  created_at              DATETIME     NOT NULL,
  updated_at              DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  KEY ix_users_ghl (ghl_contact_id),
  KEY ix_users_name (full_name),
  CONSTRAINT fk_users_tier FOREIGN KEY (membership_tier) REFERENCES tiers (slug)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- One-time sign-in links. Only a SHA-256 of the token is stored, so a copy
-- of the database cannot be used to sign in as anyone.
-- ---------------------------------------------------------------------------
CREATE TABLE login_tokens (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  token_hash  CHAR(64)     NOT NULL,
  purpose     ENUM('login','welcome') NOT NULL DEFAULT 'login',
  redirect_to VARCHAR(255) NULL,
  expires_at  DATETIME     NOT NULL,
  used_at     DATETIME     NULL,
  created_ip  VARCHAR(45)  NULL,
  created_at  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_login_token (token_hash),
  KEY ix_login_user (user_id),
  CONSTRAINT fk_login_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Credit batches. A guest can hold several at once (a Three-Hour Pack, a
-- Ten-Hour Pack, rolled-over membership credits). Bookings draw from the
-- batch that expires first; membership credits (expires_at NULL) last.
--   external_ref  GHL order / payment id - unique, so a webhook GHL sends
--                 twice can never add the same hours twice.
-- ---------------------------------------------------------------------------
CREATE TABLE credit_wallets (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id            INT UNSIGNED NOT NULL,
  source_type        ENUM('one_time','membership','admin') NOT NULL,
  tier_slug          VARCHAR(32)  NULL,
  external_ref       VARCHAR(190) NULL,
  credits_initial    INT          NOT NULL,
  credits_remaining  INT          NOT NULL,
  walk_ins_allowed   TINYINT(1)   NOT NULL DEFAULT 0,
  expires_at         DATETIME     NULL,
  created_at         DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_wallet_ref (external_ref),
  KEY ix_wallet_user (user_id, expires_at),
  CONSTRAINT fk_wallet_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_wallet_tier FOREIGN KEY (tier_slug) REFERENCES tiers (slug)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT ck_wallet_nonneg CHECK (credits_remaining >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Visits. One row per visit, however many consecutive hours it covers.
--   seats_used     1, or 2 with a guest
--   is_unlimited   booked under Vita Radiate: no credits taken, counts
--                  toward the active-booking cap instead
--   source         client (portal), admin (manual booking), walk_in
-- ---------------------------------------------------------------------------
CREATE TABLE bookings (
  id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id              INT UNSIGNED NOT NULL,
  booking_date         DATE         NOT NULL,
  start_time           TIME         NOT NULL,
  duration_hours       TINYINT UNSIGNED NOT NULL,
  seats_used           TINYINT UNSIGNED NOT NULL DEFAULT 1,
  used_guest_pass      TINYINT(1)   NOT NULL DEFAULT 0,
  guest_name           VARCHAR(160) NULL,
  credits_deducted     INT          NOT NULL DEFAULT 0,
  is_unlimited         TINYINT(1)   NOT NULL DEFAULT 0,
  source               ENUM('client','admin','walk_in') NOT NULL DEFAULT 'client',
  status               ENUM('confirmed','cancelled','completed','no_show') NOT NULL DEFAULT 'confirmed',
  cancelled_at         DATETIME     NULL,
  cancel_refunded      TINYINT(1)   NULL,
  rescheduled_from_id  INT UNSIGNED NULL,
  reminder_24h_sent    TINYINT(1)   NOT NULL DEFAULT 0,
  reminder_2h_sent     TINYINT(1)   NOT NULL DEFAULT 0,
  admin_note           VARCHAR(255) NULL,
  created_by           INT UNSIGNED NULL,
  created_at           DATETIME     NOT NULL,
  updated_at           DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY ix_bookings_day (booking_date, status),
  KEY ix_bookings_user (user_id, status, booking_date),
  CONSTRAINT fk_booking_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_booking_from FOREIGN KEY (rescheduled_from_id) REFERENCES bookings (id) ON DELETE SET NULL,
  CONSTRAINT fk_booking_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Exactly which batches paid for a visit, so a refund goes back to the
-- same batches (and keeps their original expiry dates).
CREATE TABLE booking_wallet_usage (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  booking_id    INT UNSIGNED NOT NULL,
  wallet_id     INT UNSIGNED NOT NULL,
  credits_used  INT          NOT NULL,
  PRIMARY KEY (id),
  KEY ix_usage_booking (booking_id),
  KEY ix_usage_wallet (wallet_id),
  CONSTRAINT fk_usage_booking FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE CASCADE,
  CONSTRAINT fk_usage_wallet FOREIGN KEY (wallet_id) REFERENCES credit_wallets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- The ledger. Every credit or guest-pass change, positive or negative.
-- ---------------------------------------------------------------------------
CREATE TABLE credit_transactions (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id        INT UNSIGNED NOT NULL,
  wallet_id      INT UNSIGNED NULL,
  booking_id     INT UNSIGNED NULL,
  unit           ENUM('credit','guest_pass') NOT NULL DEFAULT 'credit',
  change_amount  INT          NOT NULL,
  reason         ENUM('purchase','renewal','upgrade','booking','refund','forfeiture',
                      'expiration','admin_adjustment','walk_in','guest_reset') NOT NULL,
  notes          VARCHAR(255) NULL,
  actor_user_id  INT UNSIGNED NULL,
  created_at     DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY ix_tx_user (user_id, created_at),
  KEY ix_tx_wallet (wallet_id),
  KEY ix_tx_booking (booking_id),
  CONSTRAINT fk_tx_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_tx_wallet FOREIGN KEY (wallet_id) REFERENCES credit_wallets (id) ON DELETE SET NULL,
  CONSTRAINT fk_tx_booking FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE SET NULL,
  CONSTRAINT fk_tx_actor FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Closed days and hours. start_time NULL = the whole day.
-- ---------------------------------------------------------------------------
CREATE TABLE blackout_dates (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  blackout_date  DATE         NOT NULL,
  start_time     TIME         NULL,
  end_time       TIME         NULL,
  reason         VARCHAR(160) NOT NULL DEFAULT '',
  created_at     DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY ix_blackout_day (blackout_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE policy_pages (
  slug        VARCHAR(40)  NOT NULL,
  title       VARCHAR(120) NOT NULL,
  content     MEDIUMTEXT   NOT NULL,
  updated_at  DATETIME     NOT NULL,
  PRIMARY KEY (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every request that reaches the GHL webhook, accepted or not.
CREATE TABLE webhook_logs (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_type     VARCHAR(40)  NOT NULL DEFAULT '',
  external_ref   VARCHAR(190) NULL,
  payload        MEDIUMTEXT   NOT NULL,
  http_status    SMALLINT UNSIGNED NOT NULL,
  status         ENUM('ok','duplicate','rejected','error') NOT NULL,
  error_message  VARCHAR(500) NULL,
  ip             VARCHAR(45)  NULL,
  created_at     DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY ix_webhook_time (created_at),
  KEY ix_webhook_ref (external_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Messages waiting to go to GoHighLevel, which sends the actual emails and
-- texts. Written in the same transaction as the change they describe, then
-- delivered right away; anything GHL did not accept is retried by cron.
--   event    welcome, login_link, booking_confirmed, booking_cancelled,
--            booking_rescheduled, reminder_24h, reminder_2h, credits_refilled
-- ---------------------------------------------------------------------------
CREATE TABLE notification_outbox (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id          INT UNSIGNED NOT NULL,
  booking_id       INT UNSIGNED NULL,
  event            VARCHAR(40)  NOT NULL,
  payload          TEXT         NOT NULL,
  status           ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  attempts         TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_error       VARCHAR(500) NULL,
  next_attempt_at  DATETIME     NOT NULL,
  created_at       DATETIME     NOT NULL,
  sent_at          DATETIME     NULL,
  PRIMARY KEY (id),
  KEY ix_outbox_due (status, next_attempt_at),
  CONSTRAINT fk_outbox_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_outbox_booking FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Throttle for sign-in link requests (per email and per IP).
CREATE TABLE rate_limits (
  bucket        VARCHAR(190) NOT NULL,
  hits          INT UNSIGNED NOT NULL DEFAULT 0,
  window_start  DATETIME     NOT NULL,
  PRIMARY KEY (bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET foreign_key_checks = 1;

-- ============================================================================
-- Seed data
-- ============================================================================

-- Products. Names match the funnel and the GHL checkout pages.
INSERT INTO tiers (slug, name, kind, price_cents, credits_per_period, expires_days,
                   guest_passes_month, priority_level, walk_ins, ghl_aliases, sort_order) VALUES
('pass_1hr',     'One-Hour Experience', 'one_time',   10000,    1,   90, 0, 4, 0, 'hour-1,one-hour,one-hour-experience',  1),
('pass_3hr',     'Three-Hour Pack',     'one_time',   15700,    3,   90, 0, 4, 0, 'hour-3,pack-3,three-hour,three-hour-pack', 2),
('pass_10hr',    'Ten-Hour Pack',       'one_time',   37900,   10,   90, 0, 4, 1, 'hour-10,pack-10,ten-hour,ten-hour-pack', 3),
('mem_recharge', 'Vita Recharge',       'membership', 39700,   20, NULL, 0, 3, 0, 'vita-recharge,recharge', 4),
('mem_restore',  'Vita Restore',        'membership', 59700,   36, NULL, 1, 2, 0, 'vita-restore,restore',   5),
('mem_radiate',  'Vita Radiate',        'membership', 89700, NULL, NULL, 2, 1, 0, 'vita-radiate,radiate',   6);

-- Settings. Opening hours are Mimi's approved Lounge hours ("" = closed);
-- a visit may start on any hour that still ends by closing time.
INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES
('schema_version',            '1',                    '2026-11-27 00:00:00'),
('business_name',             'Radiant Wave Lounge',  '2026-11-27 00:00:00'),
('business_address',          '7110 Forest Road, Suite 103, Richmond, Virginia 23226', '2026-11-27 00:00:00'),
('contact_email',             'hello@radiantwave.com','2026-11-27 00:00:00'),
('timezone',                  'America/New_York',     '2026-11-27 00:00:00'),
('chair_capacity',            '8',                    '2026-11-27 00:00:00'),
('max_visit_hours',           '3',                    '2026-11-27 00:00:00'),
('cancel_window_hours',       '24',                   '2026-11-27 00:00:00'),
('unlimited_active_cap',      '5',                    '2026-11-27 00:00:00'),
('window_days_priority_1',    '60',                   '2026-11-27 00:00:00'),
('window_days_priority_2',    '30',                   '2026-11-27 00:00:00'),
('window_days_priority_3',    '14',                   '2026-11-27 00:00:00'),
('window_days_priority_4',    '7',                    '2026-11-27 00:00:00'),
('min_notice_minutes',        '60',                   '2026-11-27 00:00:00'),
('hours_mon',                 '09:00-17:00',          '2026-11-27 00:00:00'),
('hours_tue',                 '09:00-17:00',          '2026-11-27 00:00:00'),
('hours_wed',                 '09:00-19:00',          '2026-11-27 00:00:00'),
('hours_thu',                 '09:00-17:00',          '2026-11-27 00:00:00'),
('hours_fri',                 '09:00-17:00',          '2026-11-27 00:00:00'),
('hours_sat',                 '09:00-13:00',          '2026-11-27 00:00:00'),
('hours_sun',                 '',                     '2026-11-27 00:00:00'),
('login_link_minutes',        '20',                   '2026-11-27 00:00:00'),
('welcome_link_hours',        '2160',                 '2026-11-27 00:00:00'),
('session_days',              '30',                   '2026-11-27 00:00:00'),
-- Filled with a random value the first time the portal runs.
('ghl_webhook_secret',        '',                     '2026-11-27 00:00:00'),
-- Where the portal sends its events for GHL to turn into emails/texts:
-- a GHL workflow "Inbound Webhook" trigger URL. Empty = queue only.
('ghl_notify_url',            '',                     '2026-11-27 00:00:00');

-- First admin. Signs in with an email link like everyone else; add more
-- admins from the Clients page.
INSERT INTO users (full_name, email, role, created_at, updated_at) VALUES
('Radiant Wave Lounge', 'hello@radiantwave.com', 'admin', '2026-11-27 00:00:00', '2026-11-27 00:00:00');

-- Policy pages (editable under Admin > Policies).
INSERT INTO policy_pages (slug, title, content, updated_at) VALUES
('rules', 'Lounge Rules & Etiquette',
'<p>The Lounge is a quiet room shared by everyone in it. These few rules keep it that way.</p>
<h2>Arriving</h2>
<ul>
<li>Please arrive 10 minutes before your visit so we can welcome you and help you settle in.</li>
<li>Your visit ends at its booked time.</li>
<li>Every person in the room must be registered at booking. A guest coming with a member is named on the member''s booking.</li>
</ul>
<h2>In the room</h2>
<ul>
<li>The Lounge is a quiet room. Please silence your phone and other devices before you enter.</li>
<li>Complimentary beverage and a snack, if you would like one.</li>
<li>A warm blanket and eye mask are provided.</li>
</ul>
<h2>Please note</h2>
<ul>
<li>Lounge visits are for relaxation and personal well-being. They are not medical treatment and are not a substitute for care from a licensed health professional.</li>
</ul>', '2026-11-27 00:00:00'),

('refund-policy', 'Refund & Cancellation Policy',
'<h2>Cancelling or rescheduling a visit</h2>
<ul>
<li>Cancel or reschedule at least 24 hours before your visit starts and the hours (and any guest pass) used for it are returned to your account automatically.</li>
<li>Cancellations made less than 24 hours before the visit, and missed visits, forfeit the hours and any guest pass used.</li>
</ul>
<h2>One-time passes</h2>
<ul>
<li>The One-Hour Experience, Three-Hour Pack and Ten-Hour Pack are one-time purchases and are non-refundable.</li>
<li>Hours must be used within 90 days of purchase. Unused hours expire after that date.</li>
</ul>
<h2>Memberships</h2>
<ul>
<li>Memberships have a six-month minimum term and renew monthly.</li>
<li>Monthly membership charges are non-refundable once billed.</li>
<li>When a membership is cancelled, any remaining membership hours and guest passes are forfeited immediately.</li>
</ul>
<h2>Questions</h2>
<p>Email <a href="mailto:hello@radiantwave.com">hello@radiantwave.com</a>.</p>', '2026-11-27 00:00:00'),

('terms', 'Terms of Use',
'<h2>Your account</h2>
<ul>
<li>Accounts, hours and guest passes belong to the person who purchased them and are not transferable.</li>
<li>You must be 18 or older to book.</li>
</ul>
<h2>Hours and credits</h2>
<ul>
<li>One credit equals one Lounge hour. A visit of two consecutive hours uses two credits.</li>
<li>One-time pass hours must be used within 90 days of purchase.</li>
<li>Vita Recharge and Vita Restore hours are added each month on your billing date. Unused membership hours roll over while your membership stays active.</li>
<li>Guest passes reset each month on your billing date and do not roll over.</li>
<li>Vita Radiate includes unlimited Lounge hours, with up to 5 upcoming visits booked at any one time.</li>
</ul>
<h2>Booking</h2>
<ul>
<li>How far ahead you can book depends on your plan: Vita Radiate 60 days, Vita Restore 30 days, Vita Recharge 14 days, and hour passes 7 days.</li>
<li>Visits are subject to availability. The Lounge seats a limited number of guests each hour.</li>
</ul>
<h2>Membership pricing</h2>
<ul>
<li>Your monthly rate stays fixed for as long as your membership remains active.</li>
</ul>
<h2>Liability</h2>
<p>To the fullest extent permitted by the laws of the Commonwealth of Virginia, Radiant Wave Lounge is not liable for indirect or consequential losses arising from use of the Lounge or this site. These terms are governed by the laws of the Commonwealth of Virginia.</p>', '2026-11-27 00:00:00'),

('privacy', 'Privacy Policy',
'<h2>What we collect</h2>
<p>Your name, email address, phone number and address, and the history of your purchases and Lounge visits.</p>
<h2>Payments</h2>
<p>Payments are processed through our checkout provider, GoHighLevel. Card numbers are never sent to or stored by this booking site.</p>
<h2>How we contact you</h2>
<p>We use your details to run your account: sign-in links, booking confirmations, reminders and changes to your visits.</p>
<h2>Security</h2>
<p>This site is served over an encrypted connection. Sign-in links are single-use and expire quickly.</p>
<h2>Your data</h2>
<p>To ask for a copy of your data or for it to be deleted, email <a href="mailto:hello@radiantwave.com">hello@radiantwave.com</a>.</p>', '2026-11-27 00:00:00');
