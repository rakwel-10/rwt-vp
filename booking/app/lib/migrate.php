<?php
declare(strict_types=1);

/*
 * First run: the deploy only copies files, and GoDaddy's MySQL cannot be
 * reached from GitHub, so the portal creates its own tables the first time
 * it runs against an empty database. A marker file in app/storage skips the
 * check on every later request.
 */

const SCHEMA_VERSION = 4;

function ensure_schema(): void
{
    $marker = APP_DIR . '/storage/schema-v' . SCHEMA_VERSION . '.ok';
    if (is_file($marker)) {
        return;
    }
    $exists = q_val("SELECT COUNT(*) FROM information_schema.tables
                     WHERE table_schema = DATABASE() AND table_name = 'system_settings'");
    if (!(int) $exists) {
        $lock = (int) q_val("SELECT GET_LOCK('rwl_booking_migrate', 30)");
        try {
            $again = q_val("SELECT COUNT(*) FROM information_schema.tables
                            WHERE table_schema = DATABASE() AND table_name = 'system_settings'");
            if (!(int) $again) {
                run_sql_file(APP_DIR . '/sql/schema.sql');
            }
        } finally {
            if ($lock) {
                q("SELECT RELEASE_LOCK('rwl_booking_migrate')");
            }
        }
    }
    // v2: profile photos.
    if (!(int) q_val("SELECT COUNT(*) FROM information_schema.columns
                      WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'avatar_file'")) {
        q('ALTER TABLE users ADD COLUMN avatar_file VARCHAR(80) NULL AFTER address');
    }
    // v3: welcome links last 90 days (were 3). Only moves the old default.
    q("UPDATE system_settings SET setting_value = '2160', updated_at = ?
       WHERE setting_key = 'welcome_link_hours' AND setting_value = '72'", [date('Y-m-d H:i:s')]);
    // v4: Lounge rules wording (arrival, amenities on their own lines).
    // Only replaces the text if nobody has edited it under Admin > Policies.
    $rulesOld = <<<'HTML'
<p>The Lounge is a quiet room shared by everyone in it. These few rules keep it that way.</p>
<h2>Arriving</h2>
<ul>
<li>Please arrive about 10 minutes before your visit so we can welcome you and help you settle in. Your visit ends at its booked time.</li>
<li>Every person in the room must be registered at booking. A guest coming with a member is named on the member's booking.</li>
</ul>
<h2>In the room</h2>
<ul>
<li>The Lounge is a quiet space. Please silence your phone and other devices before you enter.</li>
<li>Complimentary beverages, a snack if you would like one, warm blankets and eye masks are provided.</li>
</ul>
<h2>Please note</h2>
<ul>
<li>Lounge visits are for relaxation and personal well-being. They are not medical treatment and are not a substitute for care from a licensed health professional.</li>
</ul>
HTML;
    $rulesNew = <<<'HTML'
<p>The Lounge is a quiet room shared by everyone in it. These few rules keep it that way.</p>
<h2>Arriving</h2>
<ul>
<li>Please arrive 10 minutes before your visit so we can welcome you and help you settle in.</li>
<li>Your visit ends at its booked time.</li>
<li>Every person in the room must be registered at booking. A guest coming with a member is named on the member's booking.</li>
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
</ul>
HTML;
    $rulesNow = q_val("SELECT content FROM policy_pages WHERE slug = 'rules'");
    if (is_string($rulesNow) && str_replace(["\r\n", "\r"], "\n", trim($rulesNow)) === $rulesOld) {
        q("UPDATE policy_pages SET content = ?, updated_at = ? WHERE slug = 'rules'", [$rulesNew, date('Y-m-d H:i:s')]);
    }
    // Secrets that must be unique to this installation.
    foreach (['ghl_webhook_secret' => 32, 'app_secret' => 32] as $key => $bytes) {
        if ((string) q_val('SELECT setting_value FROM system_settings WHERE setting_key = ?', [$key]) === '') {
            q('INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)
               ON DUPLICATE KEY UPDATE setting_value = IF(setting_value = "", VALUES(setting_value), setting_value)',
              [$key, bin2hex(random_bytes($bytes)), date('Y-m-d H:i:s')]);
        }
    }
    @file_put_contents($marker, date('c'));
}

/**
 * Run a .sql file statement by statement. Splits on semicolons that end a
 * line outside quotes; skips -- comments.
 */
function run_sql_file(string $file): void
{
    $sql = (string) file_get_contents($file);
    $stmts = [];
    $buf = '';
    $inQuote = false;
    $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];
        if (!$inQuote && $c === '-' && ($sql[$i + 1] ?? '') === '-') {
            $nl = strpos($sql, "\n", $i);
            $i = $nl === false ? $len : $nl;
            $buf .= "\n";
            continue;
        }
        if ($c === "'") {
            if ($inQuote && ($sql[$i + 1] ?? '') === "'") {
                $buf .= "''";
                $i++;
                continue;
            }
            $inQuote = !$inQuote;
        }
        if (!$inQuote && $c === ';') {
            $stmts[] = $buf;
            $buf = '';
            continue;
        }
        $buf .= $c;
    }
    $stmts[] = $buf;
    foreach ($stmts as $s) {
        if (trim($s) !== '') {
            db()->exec($s);
        }
    }
}
