<?php
/**
 * QuickMLS - sign-in throttle (added 2026-12-14, security lockdown).
 *
 * Counts failed sign-ins per connection AND per account+connection, and
 * refuses a throttled connection BEFORE the password is checked. Lockouts are
 * keyed on account+connection, so a stranger guessing at an account can never
 * lock its owner out from the owner's own connection. Every block expires on
 * its own after QM_THROTTLE_WINDOW seconds; nothing needs a reset.
 *
 * The client IP is REMOTE_ADDR only (nginx talks to PHP directly), never a
 * forwarded header a visitor could write.
 */

const QM_THROTTLE_WINDOW   = 900; // 15 minutes
const QM_THROTTLE_PAIR_MAX = 5;   // failures for one account from one connection
const QM_THROTTLE_IP_MAX   = 20;  // failures from one connection, any account

function qmClientIp(): string {
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function qmThrottleDb(): ?mysqli {
    try {
        $db = getDb();
        $db->query("CREATE TABLE IF NOT EXISTS login_failures (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ip VARCHAR(45) NOT NULL,
            username VARCHAR(100) NOT NULL,
            failed_at DATETIME NOT NULL,
            KEY ip_time (ip, failed_at),
            KEY user_ip_time (username, ip, failed_at)
        ) ENGINE=InnoDB");
        return $db;
    } catch (Throwable $e) {
        error_log('QuickMLS throttle unavailable: ' . $e->getMessage());
        return null; // fail open: never lock anyone out because the counter broke
    }
}

/** Seconds until this connection may try again, or 0 when it may try now. */
function qmThrottleWait(string $username): int {
    $db = qmThrottleDb();
    if (!$db) return 0;
    $ip   = qmClientIp();
    $user = strtolower($username);
    $win  = QM_THROTTLE_WINDOW;

    $checks = [
        ["SELECT COUNT(*), MIN(failed_at) FROM (SELECT failed_at FROM login_failures WHERE ip = ? AND failed_at > NOW() - INTERVAL ? SECOND ORDER BY failed_at DESC LIMIT " . QM_THROTTLE_IP_MAX . ") t", 'si', [$ip, $win], QM_THROTTLE_IP_MAX],
        ["SELECT COUNT(*), MIN(failed_at) FROM (SELECT failed_at FROM login_failures WHERE username = ? AND ip = ? AND failed_at > NOW() - INTERVAL ? SECOND ORDER BY failed_at DESC LIMIT " . QM_THROTTLE_PAIR_MAX . ") t", 'ssi', [$user, $ip, $win], QM_THROTTLE_PAIR_MAX],
    ];
    $wait = 0;
    foreach ($checks as [$sql, $types, $args, $max]) {
        $st = $db->prepare($sql);
        if (!$st) continue;
        $st->bind_param($types, ...$args);
        $st->execute();
        $st->bind_result($n, $oldest);
        $st->fetch();
        $st->close();
        if ((int)$n >= $max && $oldest) {
            // Blocked until the oldest of the last $max failures leaves the window.
            $left = strtotime($oldest) + $win - time();
            if ($left > $wait) $wait = $left;
        }
    }
    return max(0, $wait);
}

function qmThrottleFail(string $username): void {
    $db = qmThrottleDb();
    if (!$db) return;
    $ip   = qmClientIp();
    $user = substr(strtolower($username), 0, 100);
    $st = $db->prepare("INSERT INTO login_failures (ip, username, failed_at) VALUES (?, ?, NOW())");
    if ($st) { $st->bind_param('ss', $ip, $user); $st->execute(); $st->close(); }
    // Keep the table small: rows older than a day are no longer used by any check.
    if (random_int(1, 50) === 1) {
        $db->query("DELETE FROM login_failures WHERE failed_at < NOW() - INTERVAL 1 DAY");
    }
}

/** A good sign-in clears that account's failures from this connection. */
function qmThrottleClear(string $username): void {
    $db = qmThrottleDb();
    if (!$db) return;
    $ip   = qmClientIp();
    $user = strtolower($username);
    $st = $db->prepare("DELETE FROM login_failures WHERE username = ? AND ip = ?");
    if ($st) { $st->bind_param('ss', $user, $ip); $st->execute(); $st->close(); }
}
