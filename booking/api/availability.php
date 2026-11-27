<?php
declare(strict_types=1);
/*
 * Open start times for the signed-in guest, as JSON.
 *   ?date=YYYY-MM-DD&len=1..3&guest=0|1[&move=bookingId]   -> one day's start times
 *   ?month=YYYY-MM&len=..&guest=..                          -> each day's status
 */
require __DIR__ . '/../app/bootstrap.php';

$user = current_user();
if (!$user) {
    json_out(['ok' => false, 'error' => 'Sign in first'], 401);
}
$len = max(1, min(setting_int('max_visit_hours', 3), (int) ($_GET['len'] ?? 1)));
$moving = null;
if (($mid = (int) ($_GET['move'] ?? 0)) > 0) {
    $moving = booking_by_id($mid);
    if (!$moving || (int) $moving['user_id'] !== (int) $user['id'] || $moving['status'] !== 'confirmed') {
        json_out(['ok' => false, 'error' => 'Unknown visit'], 404);
    }
    $len = (int) $moving['duration_hours'];
}
$seats = $moving ? (int) $moving['seats_used'] : ((($_GET['guest'] ?? '') === '1' && can_bring_guest($user)) ? 2 : 1);
$cap = setting_int('chair_capacity', 8);

if (preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['month'] ?? ''))) {
    $m = month_days($user, $_GET['month'], $len, $seats, $moving);
    json_out(['ok' => true, 'month' => $_GET['month'], 'len' => $len, 'seats' => $seats,
              'days' => array_map(fn($d) => $d['status'], $m['days'])]);
}

$date = (string) ($_GET['date'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || dt($date)->format('Y-m-d') !== $date) {
    json_out(['ok' => false, 'error' => 'Send date=YYYY-MM-DD or month=YYYY-MM'], 400);
}
$status = month_days($user, substr($date, 0, 7), $len, $seats, $moving)['days'][$date]['status'];
$starts = [];
if ($status === 'open') {
    foreach (guest_starts($user, $date, $len, $seats, $moving) as $h => $free) {
        $starts[] = ['hour' => $h, 'time' => sprintf('%02d:00', $h), 'label' => fmt_time(sprintf('%02d:00:00', $h)),
                     'free_chairs' => $free, 'capacity' => $cap];
    }
}
json_out(['ok' => true, 'date' => $date, 'len' => $len, 'seats' => $seats, 'status' => $status, 'starts' => $starts]);
