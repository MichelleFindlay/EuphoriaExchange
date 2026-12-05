<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

// Members waiting for approval may turn push on (account-status.php offers it), so they
// hear when they're approved; refused accounts may not.
$user = current_user();
if ($user === null) {
    json_response(['error' => 'Sign in to manage push notifications.'], 401);
}
if ($user['approval'] === 'rejected') {
    json_response(['error' => 'This account cannot receive notifications.'], 403);
}
if (!is_post()) {
    header('Allow: POST');
    json_response(['error' => 'Use POST for push subscription changes.'], 405);
}
verify_csrf_json();

$action = input($_POST, 'action', 20);
try {
    if ($action === 'subscribe') {
        $raw = $_POST['subscription'] ?? '';
        $subscription = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($subscription)) {
            throw new InvalidArgumentException('The browser subscription could not be read.');
        }
        save_push_subscription((int) $user['id'], $subscription);
        json_response(['ok' => true]);
    }
    if ($action === 'unsubscribe') {
        $endpoint = input($_POST, 'endpoint', 4096);
        if ($endpoint === '' || !push_endpoint_allowed($endpoint)) {
            throw new InvalidArgumentException('The browser subscription is invalid.');
        }
        delete_push_subscription((int) $user['id'], $endpoint);
        json_response(['ok' => true]);
    }
    throw new InvalidArgumentException('Unknown push subscription action.');
} catch (InvalidArgumentException $ex) {
    json_response(['error' => $ex->getMessage()], 400);
}
