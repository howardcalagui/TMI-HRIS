<?php
if (!is_file(__DIR__ . '/config.php')) {
    // New installation: updates do not include config.php (so yours is never replaced)
    http_response_code(503);
    exit('HRIS is not set up yet: copy includes/config.example.php to includes/config.php and enter the database settings.');
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/config_defaults.php';   // fills in settings missing from config.php; yours always win

// Make mysqli throw exceptions instead of failing silently
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/** One shared database connection. */
function db(): mysqli
{
    static $conn = null;
    if ($conn === null) {
        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
        $conn->set_charset('utf8mb4');
        $conn->query("SET time_zone = '+08:00'"); // Asia/Manila
    }
    return $conn;
}

/*
 * Parameterized query helpers — values are always sent separately from the SQL text (no SQL injection).
 *   db_rows('SELECT * FROM t WHERE a = ? AND b = ?', [$a, $b])   → all rows
 *   db_row(...)   → first row or null      db_value(...) → first column of the first row or null
 *   db_exec(...)  → affected rows (INSERT / UPDATE / DELETE)
 * Types are taken from the PHP values: int → i, float → d, null / string → s.
 * Never put request data into the SQL text itself; use ? and pass it in $params.
 */
function db_stmt(string $sql, array $params): mysqli_stmt
{
    $stmt = db()->prepare($sql);
    if ($params) {
        $types = '';
        $vals = [];
        foreach (array_values($params) as $p) {
            $types .= is_int($p) || is_bool($p) ? 'i' : (is_float($p) ? 'd' : 's');
            $vals[] = is_bool($p) ? (int) $p : $p;
        }
        $stmt->bind_param($types, ...$vals);
    }
    $stmt->execute();
    return $stmt;
}

function db_rows(string $sql, array $params = []): array
{
    $stmt = db_stmt($sql, $params);
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

function db_row(string $sql, array $params = []): ?array
{
    return db_rows($sql, $params)[0] ?? null;
}

function db_value(string $sql, array $params = [])
{
    $r = db_row($sql, $params);
    return $r ? reset($r) : null;
}

function db_exec(string $sql, array $params = []): int
{
    $stmt = db_stmt($sql, $params);
    $n = $stmt->affected_rows;
    $stmt->close();
    return $n;
}

/** "?,?,?" for an IN (...) list of $n values. */
function db_in(int $n): string
{
    return implode(',', array_fill(0, max(1, $n), '?'));
}
