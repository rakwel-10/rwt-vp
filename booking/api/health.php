<?php
declare(strict_types=1);
/*
 * Deploy check: can the portal reach its database? Says nothing about
 * where the database is or what is in it.
 */
define('NO_SESSION', true);
try {
    require __DIR__ . '/../app/bootstrap.php';
    $ok = (int) q_val('SELECT COUNT(*) FROM tiers') > 0;
    json_out(['ok' => $ok, 'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'schema' => (int) setting('schema_version', '0')]);
} catch (Throwable $e) {
    error_log('[booking] health: ' . $e->getMessage());
    $why = $e instanceof PDOException ? 'database' : (str_contains($e->getMessage(), 'env.php') ? 'config' : 'app');
    http_response_code(503);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'problem' => $why, 'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION]);
}
