<?php
declare(strict_types=1);

/*
 * Scam and safety warnings in messages.
 *
 * Messages that push people off the site or ask for unsafe payment are flagged, and the
 * RECIPIENT sees a gentle warning under that message. Nothing is blocked for established
 * members: a false alarm only shows a warning. Brand-new accounts are limited for their
 * first few days (how many conversations and messages they can start, and no contact
 * details or links), which is when most scam accounts do their damage.
 */

const NEW_ACCOUNT_DAYS = 3;                // how long an account counts as brand new
const NEW_ACCOUNT_CONVERSATIONS_PER_DAY = 5; // new conversations a brand-new account can start per 24 hours
const NEW_ACCOUNT_MESSAGES_PER_DAY = 40;   // messages a brand-new account can send per 24 hours

/**
 * What each warning looks for, and how it's described to the recipient.
 * 'first_only' risks are only flagged in the first message of a conversation.
 */
function message_risk_rules(): array
{
    return [
        'gift_card' => [
            'label' => 'asks for gift cards or vouchers',
            'pattern' => '/\b(gift ?cards?|itunes|steam (card|wallet|gift)|google play (card|credit|gift)|amazon (voucher|gift|card)|apple (gift|card)|voucher codes?|paysafe ?card)\b/iu',
        ],
        'deposit' => [
            'label' => 'asks for money before you meet',
            'pattern' => '/\b(deposit|pay (up ?front|in advance|first|before (we|you|i) meet)|advance payment|send (the )?(money|payment|cash|funds) (first|before|now|today)|holding fee|reservation fee|to (hold|reserve) it for you)\b/iu',
        ],
        'courier' => [
            'label' => 'talks about couriers, delivery agents or shipping fees',
            'pattern' => '/\b(courier|delivery (agent|company|driver|fee)|shipping (agent|company|fee|insurance)|send (a|my) (driver|cousin|friend) to collect|tracking link|dpd link|evri link)\b/iu',
        ],
        'unsafe_payment' => [
            'label' => 'asks for a payment method with no buyer protection',
            'pattern' => '/\b(friends (and|&) family|f ?& ?f|paypal (ff|f ?& ?f|gift)|western union|moneygram|bitcoin|crypto|usdt|wire transfer|cash app|zelle)\b/iu',
        ],
        'off_site' => [
            'label' => 'asks to move the chat off this site',
            'pattern' => '/\b(whats ?app|telegram|signal app|wechat|viber|kik|snap ?chat|text me (on|at)|message me on|dm me on|call me on|add me on)\b/iu',
        ],
        'phone' => [
            'label' => 'shares a phone number straight away',
            'pattern' => '/(\+?44[\s-]?7\d{3}|\b07\d{3})[\s-]?\d{3}[\s-]?\d{3}\b|\b\d{11,13}\b/u',
            'first_only' => true,
            'contact' => true,
        ],
        'email' => [
            'label' => 'shares an email address straight away',
            'pattern' => '/[\w.+-]+@[\w-]+(\.[\w-]+)+/u',
            'first_only' => true,
            'contact' => true,
        ],
        'link' => [
            'label' => 'contains a link to another website',
            'pattern' => '/\bhttps?:\/\/|\bwww\.[a-z0-9-]+\.|\b[a-z0-9-]+\.(com|co\.uk|net|org|io|ly|me|app|link|xyz|top|shop)\/\S*/iu',
            'contact' => true,
        ],
    ];
}

/** Which warnings apply to a message. Links to this site itself don't count. */
function message_risks(string $body, bool $firstMessage): array
{
    $ownHost = strtolower((string) parse_url(site_url(), PHP_URL_HOST));
    $text = $ownHost !== '' ? preg_replace('~https?://' . preg_quote($ownHost, '~') . '\S*~i', '', $body) : $body;
    $found = [];
    foreach (message_risk_rules() as $code => $rule) {
        if (!empty($rule['first_only']) && !$firstMessage) {
            continue;
        }
        if (preg_match($rule['pattern'], (string) $text)) {
            $found[] = $code;
        }
    }
    return $found;
}

/** The warning the recipient sees under a flagged message (plain text), or ''. */
function message_risk_warning(string $flags): string
{
    $rules = message_risk_rules();
    $labels = [];
    foreach (array_filter(explode(',', $flags)) as $code) {
        if (isset($rules[$code])) {
            $labels[] = $rules[$code]['label'];
        }
    }
    if (!$labels) {
        return '';
    }
    $last = array_pop($labels);
    $what = $labels ? implode(', ', $labels) . ' and ' . $last : $last;
    return "Take care: this message {$what}. Genuine members are happy to keep chatting here and to be paid when you meet "
        . 'and see the item. Never pay in advance or with gift cards, and report anything that feels wrong.';
}

function account_is_new(array $user): bool
{
    return strtotime($user['created_at'] . ' UTC') > time() - site_limit('new_account_days') * 86400;
}

/**
 * Checks whether this member may send this message. Returns '' if fine, or a friendly
 * reason. Brand-new accounts are limited; admins and moderators never are.
 */
function message_send_problem(array $user, int $listingId, int $withId, string $body, bool $firstMessage): string
{
    if (is_admin($user) || is_moderator($user) || !account_is_new($user)) {
        return '';
    }
    $uid = (int) $user['id'];
    $days = site_limit('new_account_days');
    foreach (message_risks($body, $firstMessage) as $code) {
        if (!empty(message_risk_rules()[$code]['contact'])) {
            return "For everyone's safety, new accounts can't share phone numbers, email addresses or links for their first {$days} days. "
                . 'Please keep chatting here for now and arrange to meet at a public place or event.';
        }
    }
    $stmt = db()->prepare('SELECT COUNT(*) FROM messages WHERE sender_id = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY');
    $stmt->execute([$uid]);
    if ((int) $stmt->fetchColumn() >= site_limit('new_account_messages')) {
        return "New accounts can send up to " . site_limit('new_account_messages') . " messages a day for their first {$days} days. Please try again tomorrow.";
    }
    if ($firstMessage) {
        // Conversations this member started in the last day (their message was the first in that thread).
        $stmt = db()->prepare(
            'SELECT COUNT(*) FROM messages m
             WHERE m.sender_id = ? AND m.created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY
               AND NOT EXISTS (SELECT 1 FROM messages e WHERE e.listing_id = m.listing_id AND e.id < m.id
                   AND ((e.sender_id = m.sender_id AND e.recipient_id = m.recipient_id) OR (e.sender_id = m.recipient_id AND e.recipient_id = m.sender_id)))'
        );
        $stmt->execute([$uid]);
        if ((int) $stmt->fetchColumn() >= site_limit('new_account_conversations')) {
            return 'New accounts can start up to ' . site_limit('new_account_conversations') . " new conversations a day for their first {$days} days. "
                . 'You can keep replying in your existing conversations.';
        }
    }
    return '';
}
