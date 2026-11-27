<?php
declare(strict_types=1);

/*
 * system_settings, loaded once per request. Admin > Settings writes through
 * set_setting(), so changes apply on the next page load without any code edit.
 */
function settings_all(bool $reload = false): array
{
    static $cache = null;
    if ($cache === null || $reload) {
        $cache = [];
        foreach (q_all('SELECT setting_key, setting_value FROM system_settings') as $r) {
            $cache[$r['setting_key']] = $r['setting_value'];
        }
    }
    return $cache;
}

function setting(string $key, ?string $default = null): ?string
{
    return settings_all()[$key] ?? $default;
}

function setting_int(string $key, int $default = 0): int
{
    $v = setting($key);
    return ($v === null || $v === '') ? $default : (int) $v;
}

function set_setting(string $key, string $value): void
{
    q('INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)
       ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)',
      [$key, $value, ts()]);
    settings_all(true);
}

/* ---------------------------------------------------------------- tiers */

function tiers(): array
{
    static $tiers = null;
    if ($tiers === null) {
        $tiers = [];
        foreach (q_all('SELECT * FROM tiers ORDER BY sort_order') as $t) {
            $tiers[$t['slug']] = $t;
        }
    }
    return $tiers;
}

function tier(?string $slug): ?array
{
    return $slug === null ? null : (tiers()[$slug] ?? null);
}

/**
 * Find a tier from whatever GHL sends: the slug itself, a checkout page
 * slug (hour-3), or the product name ("Three-Hour Pack").
 */
function tier_lookup(string $given): ?array
{
    $norm = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $given), '-'));
    foreach (tiers() as $t) {
        $names = array_merge(
            [$t['slug'], strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $t['name']), '-'))],
            array_filter(array_map('trim', explode(',', $t['ghl_aliases'])))
        );
        if (in_array($given, $names, true) || in_array($norm, $names, true)) {
            return $t;
        }
    }
    return null;
}

function tier_is_unlimited(?array $t): bool
{
    return $t !== null && $t['kind'] === 'membership' && $t['credits_per_period'] === null;
}

/* ------------------------------------------------------ opening hours */

const WEEKDAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

/**
 * Opening hours for a date as [openHour, closeHour] (24h ints), or null when
 * closed. Settings hold "09:00-17:00"; bookings run on the hour.
 */
function opening_hours(DateTimeImmutable $day): ?array
{
    $key = 'hours_' . strtolower($day->format('D'));
    $v = trim((string) setting($key, ''));
    if (!preg_match('/^(\d{1,2}):00\s*-\s*(\d{1,2}):00$/', $v, $m)) {
        return null;
    }
    $open = (int) $m[1];
    $close = (int) $m[2];
    return $close > $open ? [$open, $close] : null;
}

/** How many days ahead someone at this priority level may book. */
function window_days(int $priority): int
{
    $defaults = [1 => 60, 2 => 30, 3 => 14, 4 => 7];
    return setting_int('window_days_priority_' . $priority, $defaults[$priority] ?? 7);
}
