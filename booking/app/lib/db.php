<?php
declare(strict_types=1);

/*
 * One PDO connection per request. Exceptions on every error, real prepared
 * statements, rows as associative arrays.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $env = env();
        $dsn = 'mysql:host=' . $env['db_host'] . ';dbname=' . $env['db_name'] . ';charset=utf8mb4';
        $pdo = new PDO($dsn, $env['db_user'], $env['db_pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
    }
    return $pdo;
}

/** Run a statement and return it. */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

/** First row or null. */
function q_row(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

/** First column of the first row, or null. */
function q_val(string $sql, array $params = [])
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

function q_all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

/**
 * Run $fn inside a transaction. Nested calls join the outer transaction,
 * so engine functions can be used on their own or inside a bigger change.
 */
function tx(callable $fn)
{
    $pdo = db();
    if ($pdo->inTransaction()) {
        return $fn();
    }
    $pdo->beginTransaction();
    try {
        $result = $fn();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * A server-wide named lock, so two people can never both take the last chair.
 * Held only while a booking is checked and written.
 */
function with_lock(string $name, callable $fn)
{
    $got = (int) q_val('SELECT GET_LOCK(?, 10)', [$name]);
    if ($got !== 1) {
        throw new UserError('The booking system is busy. Please try again in a moment.');
    }
    try {
        return $fn();
    } finally {
        q('SELECT RELEASE_LOCK(?)', [$name]);
    }
}
