<?php
/**
 * QuickMLS — Login API
 * POST: username, password → session
 */

header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/throttle.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}

$username = trim($_POST['username'] ?? '');
$password = $_POST['password'] ?? '';

if (!$username || !$password) {
    echo json_encode(['success' => false, 'error' => 'Username and password required']);
    exit;
}

// Throttle (2026-12-14): a connection with too many recent failures is
// refused BEFORE the password is checked. It clears itself in minutes.
$wait = qmThrottleWait($username);
if ($wait > 0) {
    http_response_code(429);
    header('Retry-After: ' . $wait);
    $mins = max(1, (int)ceil($wait / 60));
    echo json_encode(['success' => false, 'error' => "Too many tries from this connection. Please wait about $mins minute" . ($mins === 1 ? '' : 's') . " and try again."]);
    exit;
}

$db   = getDb();
$stmt = $db->prepare("SELECT id, username, password_hash, role FROM users WHERE username = ?");
$stmt->bind_param('s', $username);
$stmt->execute();
$result = $stmt->get_result();
$user   = $result->fetch_assoc();
$stmt->close();

if (!$user || !password_verify($password, $user['password_hash'])) {
    qmThrottleFail($username);
    echo json_encode(['success' => false, 'error' => 'Invalid username or password']);
    exit;
}

// Prevent session fixation: issue a fresh session ID now that the user is authenticated.
session_regenerate_id(true);
qmThrottleClear($username);

$_SESSION['user_id']  = $user['id'];
$_SESSION['username'] = $user['username'];
$_SESSION['role']     = $user['role'];

echo json_encode([
    'success'  => true,
    'username' => $user['username'],
    'role'     => $user['role'],
]);
