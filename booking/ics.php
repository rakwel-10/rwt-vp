<?php
declare(strict_types=1);
/*
 * One visit as a calendar file. Signed link (ics_url), so it works from an
 * email without signing in, and only for the visit it was made for.
 */
define('NO_SESSION', true);
require __DIR__ . '/app/bootstrap.php';

$id = (int) ($_GET['b'] ?? 0);
$sig = (string) ($_GET['s'] ?? '');
$b = $id > 0 && hash_equals(ics_sig($id), $sig) ? booking_by_id($id) : null;
if (!$b) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('This calendar link is not valid.');
}

/** RFC 5545 text escaping and 75-octet line folding. */
function ics_text(string $s): string
{
    return str_replace(["\\", ";", ",", "\r\n", "\n"], ["\\\\", "\\;", "\\,", "\\n", "\\n"], $s);
}
function ics_line(string $line): string
{
    $out = '';
    while (strlen($line) > 75) {
        $cut = 75;
        while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
            $cut--;   // never split a UTF-8 character
        }
        $out .= substr($line, 0, $cut) . "\r\n ";
        $line = substr($line, $cut);
    }
    return $out . $line . "\r\n";
}

$utc = new DateTimeZone('UTC');
$fmt = fn(DateTimeImmutable $d) => $d->setTimezone($utc)->format('Ymd\THis\Z');
$cancelled = $b['status'] === 'cancelled';
$guest = (int) $b['used_guest_pass'] ? ' with ' . $b['guest_name'] : '';
$desc = 'Your Radiant Wave Lounge visit' . $guest . '. Please arrive 10 minutes early.'
      . "\nChange or cancel: " . url('my-bookings.php');

$lines = [
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Radiant Wave Lounge//Booking//EN', 'CALSCALE:GREGORIAN',
    'METHOD:' . ($cancelled ? 'CANCEL' : 'PUBLISH'),
    'BEGIN:VEVENT',
    'UID:booking-' . $b['id'] . '@radiantwavelounge.com',
    'DTSTAMP:' . $fmt(now()),
    'DTSTART:' . $fmt(booking_start($b)),
    'DTEND:' . $fmt(booking_end($b)),
    'SUMMARY:' . ics_text('Radiant Wave Lounge' . ($cancelled ? ' (cancelled)' : '')),
    'LOCATION:' . ics_text((string) setting('business_address', '')),
    'DESCRIPTION:' . ics_text($desc),
    'STATUS:' . ($cancelled ? 'CANCELLED' : 'CONFIRMED'),
    'SEQUENCE:' . ($cancelled ? 1 : 0),
];
if (!$cancelled) {
    array_push($lines, 'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:' . ics_text('Radiant Wave Lounge in 2 hours'), 'TRIGGER:-PT2H', 'END:VALARM');
}
array_push($lines, 'END:VEVENT', 'END:VCALENDAR');

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="radiant-wave-lounge-' . $b['booking_date'] . '.ics"');
header('Cache-Control: private, max-age=0');
echo implode('', array_map('ics_line', $lines));
