<?php
/**
 * Limits on failed logins and reset emails. Counted in the database, because
 * a count kept in the session is lost as soon as someone clears their cookies.
 */
const LOGIN_LIMIT_MINUTES = 15;
const LOGIN_LIMIT_MESSAGE = 'Too many attempts. Please wait ' . LOGIN_LIMIT_MINUTES . ' minutes and try again.';

/**
 * What is counted, and how many are allowed. The account-wide limit is high,
 * so a stranger cannot easily lock the real owner out.
 */
function login_limits(string $area, string $account): array
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $account = mb_strtolower($account);
    return [
        "$area|account+ip|$account|$ip" => 5,
        "$area|account|$account"        => 50,
        "$area|ip|$ip"                  => 50,
    ];
}

function login_blocked(mysqli $conn, array $limits): bool
{
    $conn->query('CREATE TABLE IF NOT EXISTS login_attempts (
        id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        bucket     CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_bucket (bucket, created_at),
        INDEX idx_created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

    $stmt = $conn->prepare('SELECT COUNT(*) FROM login_attempts
        WHERE bucket = ? AND created_at > NOW() - INTERVAL ' . LOGIN_LIMIT_MINUTES . ' MINUTE');
    foreach ($limits as $name => $max) {
        $bucket = hash('sha256', $name);
        $stmt->bind_param('s', $bucket);
        $stmt->execute();
        if ($stmt->get_result()->fetch_row()[0] >= $max) {
            return true;
        }
    }
    return false;
}

function login_attempt_add(mysqli $conn, array $limits): void
{
    $conn->query('DELETE FROM login_attempts WHERE created_at < NOW() - INTERVAL 1 DAY');
    $stmt = $conn->prepare('INSERT INTO login_attempts (bucket) VALUES (?)');
    foreach (array_keys($limits) as $name) {
        $bucket = hash('sha256', $name);
        $stmt->bind_param('s', $bucket);
        $stmt->execute();
    }
}

/** After a correct password: forget this person's own typing mistakes. */
function login_attempts_clear(mysqli $conn, array $limits): void
{
    $bucket = hash('sha256', array_key_first($limits));
    $stmt = $conn->prepare('DELETE FROM login_attempts WHERE bucket = ?');
    $stmt->bind_param('s', $bucket);
    $stmt->execute();
}

/** New accounts from one internet connection, however often cookies are cleared. */
function new_account_limits(): array
{
    return ['new-account|ip|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown') => 5];
}
