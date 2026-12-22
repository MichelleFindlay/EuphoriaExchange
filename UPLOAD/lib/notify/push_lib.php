<?php
declare(strict_types=1);

function push_base64url_encode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function push_base64url_decode(string $value): ?string
{
    if ($value === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
        return null;
    }
    $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
    return $decoded === false ? null : $decoded;
}

function push_endpoint_allowed(string $endpoint): bool
{
    $parts = parse_url($endpoint);
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
        return false;
    }
    $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
    return $host === 'fcm.googleapis.com'
        || $host === 'push.services.mozilla.com'
        || str_ends_with($host, '.push.services.mozilla.com')
        || str_ends_with($host, '.notify.windows.com')
        || str_ends_with($host, '.push.apple.com');
}

function push_delivery_ready(): bool
{
    return (bool) filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN);
}

/** Returns the site's VAPID key pair, generating it once on first use. */
function push_vapid_keys(): array
{
    $private = setting('push_vapid_private_key') ?? '';
    $public = setting('push_vapid_public_key') ?? '';
    if ($private !== '' || $public !== '') {
        if ($private === '' || $public === '' || !function_exists('openssl_pkey_get_private')) {
            throw new RuntimeException('The browser push signing keys are incomplete. Contact the site administrator.');
        }
        $key = openssl_pkey_get_private($private);
        $details = $key ? openssl_pkey_get_details($key) : false;
        if (!$details || !isset($details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('The browser push signing key is invalid. Contact the site administrator.');
        }
        $expected = push_base64url_encode(push_point_from_details($details));
        if (!hash_equals($expected, $public)) {
            throw new RuntimeException('The browser push signing keys do not match. Contact the site administrator.');
        }
        return ['private' => $private, 'public' => $public];
    }

    if (!function_exists('openssl_pkey_new')) {
        throw new RuntimeException('Browser push needs PHP OpenSSL enabled. Contact the site administrator.');
    }
    if ((int) db()->query("SELECT GET_LOCK('euphoria-push-vapid-init', 5)")->fetchColumn() !== 1) {
        throw new RuntimeException('Browser push is being set up. Please try again shortly.');
    }
    try {
        setting('');
        $private = setting('push_vapid_private_key') ?? '';
        $public = setting('push_vapid_public_key') ?? '';
        if ($private !== '' || $public !== '') {
            return push_vapid_keys();
        }
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        if (!$key || !openssl_pkey_export($key, $private)) {
            throw new RuntimeException('The browser push signing keys could not be created.');
        }
        $details = openssl_pkey_get_details($key);
        if (!$details || !isset($details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('The browser push signing keys could not be read.');
        }
        $public = push_base64url_encode(push_point_from_details($details));
        set_setting('push_vapid_private_key', $private);
        set_setting('push_vapid_public_key', $public);
        return ['private' => $private, 'public' => $public];
    } finally {
        db()->query("SELECT RELEASE_LOCK('euphoria-push-vapid-init')");
    }
}

function push_vapid_public_key(): string
{
    return push_vapid_keys()['public'];
}

/** Save a browser's subscription without ever exposing its endpoint to other members. */
function save_push_subscription(int $userId, array $subscription): void
{
    $endpoint = $subscription['endpoint'] ?? null;
    $keys = $subscription['keys'] ?? null;
    if (!is_string($endpoint) || strlen($endpoint) > 4096 || !push_endpoint_allowed($endpoint)
        || !is_array($keys) || !is_string($keys['p256dh'] ?? null) || !is_string($keys['auth'] ?? null)) {
        throw new InvalidArgumentException('This browser returned an invalid push subscription.');
    }
    $publicKey = push_base64url_decode($keys['p256dh']);
    $authSecret = push_base64url_decode($keys['auth']);
    if ($publicKey === null || strlen($publicKey) !== 65 || $publicKey[0] !== "\x04"
        || $authSecret === null || strlen($authSecret) !== 16) {
        throw new InvalidArgumentException('This browser returned invalid push encryption keys.');
    }
    $hash = hash('sha256', $endpoint);
    $count = db()->prepare('SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ? AND subscription_hash <> ?');
    $count->execute([$userId, $hash]);
    if ((int) $count->fetchColumn() >= 10) {
        throw new InvalidArgumentException('You can enable push on up to 10 devices. Turn it off on another device first.');
    }
    db()->prepare(
        'INSERT INTO push_subscriptions (subscription_hash, user_id, endpoint, p256dh, auth_secret)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), endpoint = VALUES(endpoint),
             p256dh = VALUES(p256dh), auth_secret = VALUES(auth_secret), updated_at = UTC_TIMESTAMP()'
    )->execute([$hash, $userId, $endpoint, $keys['p256dh'], $keys['auth']]);
}

function delete_push_subscription(int $userId, string $endpoint): void
{
    db()->prepare('DELETE FROM push_subscriptions WHERE subscription_hash = ? AND user_id = ?')
        ->execute([hash('sha256', $endpoint), $userId]);
}

function push_user_has_subscriptions(int $userId): bool
{
    $stmt = db()->prepare('SELECT 1 FROM push_subscriptions WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    return (bool) $stmt->fetchColumn();
}

/** Kinds of push alert a member can turn off (Account → Browser and mobile notifications). */
const PUSH_CATEGORIES = [
    'messages'      => 'New messages',
    'checkins'      => '“How did your meet-up go?” check-ins',
    'reminders'     => 'Reminders a couple of hours before my meet-ups',
    'listings'      => 'Updates about my listings (submitted, approved, availability reminders)',
    'wanted'        => 'Offers and matches for my wanted posts',
    'searches'      => 'New matches for saved searches I asked to hear about straight away',
    'favourites'    => 'Price drops on my favourites',
    'digest'        => 'My weekly saved-search and favourites update',
    'announcements' => 'Announcements from the site team',
];

/**
 * The category of a push alert, from its tag. Account and safety notices (approval,
 * warnings, report updates) have no category, so they're always sent.
 */
function push_category_for_tag(string $tag): ?string
{
    foreach ([
        'message-' => 'messages', 'checkin-' => 'checkins', 'reminder-' => 'reminders', 'listing-' => 'listings', 'wanted-' => 'wanted',
        'weekly-listing-digest' => 'digest', 'announcement-' => 'announcements', 'search-' => 'searches', 'favourite-' => 'favourites',
    ] as $prefix => $category) {
        if (str_starts_with($tag, $prefix)) {
            return $category;
        }
    }
    return null;
}

/** The push categories a member has turned off. */
function push_muted_categories(?string $stored): array
{
    return array_values(array_intersect(array_keys(PUSH_CATEGORIES), explode(',', (string) $stored)));
}

/** Sends a short, privacy-conscious notification to every active browser/device for a member. */
function send_push_to_user(int $userId, string $title, string $body, string $url, string $tag): bool
{
    // Quiet hours: held back and counted, then summed up in one alert afterwards (quiet_lib.php).
    if (function_exists('quiet_hold_push') && quiet_hold_push($userId, $tag)) {
        return false;
    }
    // Discreet mode: neutral wording on the lock screen (and in Discord).
    if (function_exists('prepare_push')) {
        [$title, $body] = prepare_push($userId, $title, $body);
    }
    $category = push_category_for_tag($tag);
    // Verified members linked with Discord also get it as a Discord direct message. They choose
    // which kinds separately from push (Account → Notifications → Discord direct messages).
    if (function_exists('send_discord_dm')) {
        try {
            send_discord_dm($userId, $title, $body, $url, $category);
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: Discord direct message failed: ' . $ex->getMessage());
        }
    }
    // The member may have turned this kind of push alert off.
    if ($category !== null) {
        try {
            $stmt = db()->prepare('SELECT push_muted FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            if (in_array($category, push_muted_categories((string) $stmt->fetchColumn()), true)) {
                return false;
            }
        } catch (PDOException) {
            // Before the database upgrade: send as before.
        }
    }
    // While cron is running, push alerts go to the outbox and are sent in the background.
    if (function_exists('should_queue') && should_queue()) {
        if (!push_user_has_subscriptions($userId)) {
            return false;
        }
        return queue_job('push', ['user_id' => $userId, 'title' => $title, 'body' => $body, 'url' => $url, 'tag' => $tag]);
    }
    return deliver_push_now($userId, $title, $body, $url, $tag);
}

/** Sends a push alert to all of a member's devices immediately. True if any device accepted it. */
function deliver_push_now(int $userId, string $title, string $body, string $url, string $tag): bool
{
    try {
        $stmt = db()->prepare('SELECT subscription_hash, endpoint, p256dh, auth_secret FROM push_subscriptions WHERE user_id = ?');
        $stmt->execute([$userId]);
        $subscriptions = $stmt->fetchAll();
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: push subscriptions could not be loaded for user ' . $userId . ': ' . $ex->getMessage());
        return false;
    }
    $delivered = false;
    $payload = json_encode([
        'title' => mb_substr($title, 0, 100),
        'body' => mb_substr($body, 0, 240),
        'url' => $url,
        'tag' => mb_substr($tag, 0, 100),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        error_log('Euphoria Exchange: push notification could not be encoded for user ' . $userId);
        return false;
    }
    foreach ($subscriptions as $subscription) {
        try {
            [$status, $reason] = push_send_webpush($subscription, $payload);
            if ($status >= 200 && $status < 300) {
                $delivered = true;
            } elseif ($status === 404 || $status === 410) {
                db()->prepare('DELETE FROM push_subscriptions WHERE subscription_hash = ? AND user_id = ?')
                    ->execute([$subscription['subscription_hash'], $userId]);
            } else {
                error_log('Euphoria Exchange: push delivery failed for user ' . $userId
                    . ' with HTTP status ' . $status . ($reason !== '' ? ': ' . $reason : ''));
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: push delivery failed for user ' . $userId . ': ' . $ex->getMessage());
        }
    }
    return $delivered;
}

function push_send_webpush(array $subscription, string $payload): array
{
    if (!push_endpoint_allowed($subscription['endpoint'])) {
        return [0, 'Unsupported push service endpoint'];
    }
    if (!push_delivery_ready()) {
        throw new RuntimeException('PHP URL streams are disabled; outbound push delivery is unavailable.');
    }
    $keys = push_vapid_keys();
    $parts = parse_url($subscription['endpoint']);
    $audience = 'https://' . strtolower($parts['host']);
    $contact = setting('contact_email') ?: (smtp_settings()['from_email'] ?? '');
    if (!filter_var($contact, FILTER_VALIDATE_EMAIL)) {
        $host = parse_url((string) (setting('site_url') ?: site_url()), PHP_URL_HOST) ?: 'localhost';
        $contact = 'webmaster@' . $host;
    }
    $claims = json_encode([
        'aud' => $audience,
        'exp' => time() + 43200,
        'sub' => 'mailto:' . $contact,
    ], JSON_UNESCAPED_SLASHES);
    if ($claims === false) {
        throw new RuntimeException('Could not create push authorization.');
    }
    $unsigned = push_base64url_encode('{"typ":"JWT","alg":"ES256"}') . '.' . push_base64url_encode($claims);
    $privateKey = openssl_pkey_get_private($keys['private']);
    if (!$privateKey || !openssl_sign($unsigned, $derSignature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Could not sign push authorization.');
    }
    $token = $unsigned . '.' . push_base64url_encode(push_ecdsa_der_to_raw($derSignature));
    $encrypted = push_encrypt_payload(
        $payload,
        push_base64url_decode($subscription['p256dh']) ?? '',
        push_base64url_decode($subscription['auth_secret']) ?? ''
    );
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", [
                'Authorization: vapid t=' . $token . ', k=' . $keys['public'],
                'TTL: 86400',
                'Content-Type: application/octet-stream',
                'Content-Encoding: aes128gcm',
                'Content-Length: ' . strlen($encrypted),
                'Connection: close',
            ]),
            'content' => $encrypted,
            'ignore_errors' => true,
            'timeout' => 10,
            'max_redirects' => 0,
            'protocol_version' => 1.1,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $response = @file_get_contents($subscription['endpoint'], false, $context, 0, 1024);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) {
            $status = (int) $match[1];
        }
    }
    return [$status, $response === false ? 'No response from push service' : ''];
}

function push_encrypt_payload(string $payload, string $userPublicPoint, string $authSecret): string
{
    if (!function_exists('openssl_pkey_derive') || !function_exists('openssl_encrypt')) {
        throw new RuntimeException('Browser push needs PHP OpenSSL enabled.');
    }
    $userPublic = push_public_key_from_point($userPublicPoint);
    $serverPrivate = openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name' => 'prime256v1',
    ]);
    if (!$serverPrivate) {
        throw new RuntimeException('Could not create temporary push encryption keys.');
    }
    $serverDetails = openssl_pkey_get_details($serverPrivate);
    if (!$serverDetails || !isset($serverDetails['ec']['x'], $serverDetails['ec']['y'])) {
        throw new RuntimeException('Could not read temporary push encryption keys.');
    }
    $serverPublicPoint = push_point_from_details($serverDetails);
    $sharedSecret = openssl_pkey_derive($userPublic, $serverPrivate, 32);
    if ($sharedSecret === false) {
        throw new RuntimeException('Could not derive push encryption key.');
    }
    $keyInfo = "WebPush: info\x00" . $userPublicPoint . $serverPublicPoint;
    $inputKey = push_hkdf_expand(hash_hmac('sha256', $sharedSecret, $authSecret, true), $keyInfo, 32);
    $salt = random_bytes(16);
    $prk = hash_hmac('sha256', $inputKey, $salt, true);
    $contentKey = push_hkdf_expand($prk, "Content-Encoding: aes128gcm\x00", 16);
    $nonce = push_hkdf_expand($prk, "Content-Encoding: nonce\x00", 12);
    $tag = '';
    $ciphertext = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $contentKey, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($ciphertext === false) {
        throw new RuntimeException('Could not encrypt push notification.');
    }
    $record = $ciphertext . $tag;
    return $salt . pack('N', 4096) . chr(strlen($serverPublicPoint)) . $serverPublicPoint . $record;
}

function push_point_from_details(array $details): string
{
    $x = $details['ec']['x'] ?? null;
    $y = $details['ec']['y'] ?? null;
    if (!is_string($x) || !is_string($y) || strlen($x) > 32 || strlen($y) > 32) {
        throw new RuntimeException('The browser push encryption key is invalid.');
    }
    return "\x04" . str_pad($x, 32, "\0", STR_PAD_LEFT) . str_pad($y, 32, "\0", STR_PAD_LEFT);
}

function push_hkdf_expand(string $prk, string $info, int $length): string
{
    $output = '';
    $previous = '';
    for ($counter = 1; strlen($output) < $length; $counter++) {
        $previous = hash_hmac('sha256', $previous . $info . chr($counter), $prk, true);
        $output .= $previous;
    }
    return substr($output, 0, $length);
}

function push_public_key_from_point(string $point): OpenSSLAsymmetricKey
{
    if (strlen($point) !== 65 || $point[0] !== "\x04") {
        throw new RuntimeException('The browser push encryption key is invalid.');
    }
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    $key = openssl_pkey_get_public($pem);
    if (!$key) {
        throw new RuntimeException('The browser push encryption key could not be read.');
    }
    return $key;
}

function push_ecdsa_der_to_raw(string $signature): string
{
    if (strlen($signature) < 8 || $signature[0] !== "\x30") {
        throw new RuntimeException('The push authorization signature is invalid.');
    }
    $offset = 2;
    $parts = [];
    for ($i = 0; $i < 2; $i++) {
        if (($signature[$offset] ?? '') !== "\x02") {
            throw new RuntimeException('The push authorization signature is invalid.');
        }
        $length = ord($signature[$offset + 1] ?? "\0");
        $offset += 2;
        $integer = substr($signature, $offset, $length);
        $offset += $length;
        $integer = ltrim($integer, "\0");
        if ($integer === '' || strlen($integer) > 32) {
            throw new RuntimeException('The push authorization signature is invalid.');
        }
        $parts[] = str_pad($integer, 32, "\0", STR_PAD_LEFT);
    }
    return implode('', $parts);
}
