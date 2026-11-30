<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$user = current_user();
if ($user === null) {
    http_response_code(401);
    echo json_encode(['error' => 'Sign in to manage push notifications.']);
    exit;
}
if ($user['approval'] === 'rejected') {
    http_response_code(403);
    echo json_encode(['error' => 'This account cannot receive notifications.']);
    exit;
}
if (!is_post()) {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => 'Use POST for push subscription changes.']);
    exit;
}
$csrf = $_POST['csrf'] ?? '';
if (!is_string($csrf) || !hash_equals(csrf_token(), $csrf)) {
    http_response_code(400);
    echo json_encode(['error' => 'Your session expired. Refresh the page and try again.']);
    exit;
}

$action = input($_POST, 'action', 20);
try {
    if ($action === 'subscribe') {
        $raw = $_POST['subscription'] ?? '';
        $subscription = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($subscription)) {
            throw new InvalidArgumentException('The browser subscription could not be read.');
        }
        save_push_subscription((int) $user['id'], $subscription);
        echo json_encode(['ok' => true]);
        exit;
    }
    if ($action === 'unsubscribe') {
        $endpoint = input($_POST, 'endpoint', 4096);
        if ($endpoint === '' || !push_endpoint_allowed($endpoint)) {
            throw new InvalidArgumentException('The browser subscription is invalid.');
        }
        delete_push_subscription((int) $user['id'], $endpoint);
        echo json_encode(['ok' => true]);
        exit;
    }
    throw new InvalidArgumentException('Unknown push subscription action.');
} catch (InvalidArgumentException $ex) {
    http_response_code(400);
    echo json_encode(['error' => $ex->getMessage()], JSON_UNESCAPED_UNICODE);
}
