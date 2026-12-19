<?php
declare(strict_types=1);

/*
 * Organisations: a shared profile for a community group, charity, collective or small business,
 * run by several members together.
 *
 * - A member asks for a profile (organisation-form.php). It stays hidden from everyone else
 *   until an admin, or a moderator allowed to ("Approve organisation profiles"), approves it in
 *   Admin → Review. The member who asked becomes its first owner.
 * - Owners invite other members by username, choose who's an owner or a manager, and remove
 *   people. Managers can edit the profile. Nobody is part of an organisation until they accept
 *   the invitation. Owners choose who is shown on it, when inviting someone and any time after.
 * - Renaming an approved profile needs approving too (the new name waits in pending_name), so
 *   an approved profile can't be turned into someone else.
 * - Admins can hide or delete any organisation (Admin → Organisations).
 */

const ORGANISATION_KINDS = [
    'group'      => 'Community group',
    'charity'    => 'Charity',
    'support'    => 'Support service',
    'collective' => 'Collective or co-op',
    'business'   => 'Small business',
    'club'       => 'Event, club or night',
    'other'      => 'Something else',
];
const ORGANISATION_ROLES = [
    'owner'   => 'Owner',
    'manager' => 'Manager',
];
/** How many asks one member can have waiting for the team at once. */
const ORGANISATION_MAX_PENDING = 3;
/** How many people (including invitations) can run one organisation. */
const ORGANISATION_MAX_PEOPLE = 20;

function organisation_kind_name(string $kind): string
{
    return ORGANISATION_KINDS[$kind] ?? ORGANISATION_KINDS['other'];
}

/**
 * Validates the ask / edit form. $new adds the note for the team ("how are you connected to it?").
 * Returns [array $data, array $errors].
 */
function validate_organisation(array $in, bool $new): array
{
    $errors = [];
    $data = [
        'name'        => preg_replace('/\s+/u', ' ', input($in, 'name', 120)) ?? '',
        'kind'        => input($in, 'kind', 20),
        'area'        => input($in, 'area', 100),
        'website'     => input($in, 'website', 255),
        'description' => input($in, 'description', 3000),
    ];
    if (mb_strlen($data['name']) < 2) {
        $errors['name'] = 'Enter the organisation\'s name.';
    }
    if (!isset(ORGANISATION_KINDS[$data['kind']])) {
        $errors['kind'] = 'Choose what kind of organisation it is.';
    }
    if (mb_strlen($data['description']) < 10) {
        $errors['description'] = 'Say a little about what the organisation does (at least 10 characters).';
    }
    if ($data['website'] !== '') {
        if (!preg_match('~^https?://~i', $data['website'])) {
            $data['website'] = 'https://' . $data['website'];
        }
        if (!filter_var($data['website'], FILTER_VALIDATE_URL) || !preg_match('~^https?://[^/]+\.[^/]+~i', $data['website'])) {
            $errors['website'] = 'That doesn\'t look like a web address.';
        }
    }
    if ($new) {
        $data['request_note'] = input($in, 'request_note', 1000);
        if (mb_strlen($data['request_note']) < 5) {
            $errors['request_note'] = 'Tell the team how you\'re connected to the organisation, so they can approve it.';
        }
    }
    foreach (['name', 'description'] as $field) {
        if (!isset($errors[$field]) && ($found = find_banned_terms($data[$field]))) {
            $errors[$field] = 'This breaks the house rules (it mentions: ' . implode(', ', $found) . ').';
        }
    }
    return [$data, $errors];
}

function find_organisation(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM organisations WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** A member's place in an organisation (accepted or only invited), or null. */
function organisation_membership(int $orgId, int $userId): ?array
{
    $stmt = db()->prepare('SELECT * FROM organisation_members WHERE organisation_id = ? AND user_id = ?');
    $stmt->execute([$orgId, $userId]);
    return $stmt->fetch() ?: null;
}

/** 'owner', 'manager', or '' (not part of it, or only invited so far). */
function organisation_role(?array $membership): string
{
    return $membership && $membership['accepted_at'] !== null && isset(ORGANISATION_ROLES[$membership['role']])
        ? (string) $membership['role'] : '';
}

/**
 * What someone may do with an organisation: 'edit' (the profile) or 'people' (invite, remove,
 * change roles). Owners can do both and managers only edit. Site admins ($siteAdmin) can do both
 * for any organisation, so one left without owners can still be looked after.
 */
function organisation_can(?array $membership, string $what, bool $siteAdmin = false): bool
{
    if ($siteAdmin) {
        return in_array($what, ['edit', 'people'], true);
    }
    $role = organisation_role($membership);
    return match ($what) {
        'edit'   => $role !== '',
        'people' => $role === 'owner',
        default  => false,
    };
}

/** Whether the team member can approve, hide and look at organisations that aren't approved yet. */
function can_review_organisations(?array $user): bool
{
    return moderator_can($user, 'organisations');
}

/**
 * Who can see an organisation's page: anyone once it's approved; before that (and once hidden or
 * not approved) only the people running it and the team.
 */
function organisation_visible_to(?array $org, ?array $membership, bool $team): bool
{
    if (!$org) {
        return false;
    }
    return $org['status'] === 'approved' || $team || organisation_role($membership) !== '';
}

/** Everyone running or invited to run an organisation, owners first. */
function organisation_people(int $orgId): array
{
    $stmt = db()->prepare(
        "SELECT om.*, u.username, u.display_name, u.profile_photo, u.is_banned
         FROM organisation_members om JOIN users u ON u.id = om.user_id
         WHERE om.organisation_id = ?
         ORDER BY om.accepted_at IS NULL, om.role = 'manager', u.display_name"
    );
    $stmt->execute([$orgId]);
    return $stmt->fetchAll();
}

/** Owners who have accepted (an organisation always keeps at least one while it has people). */
function organisation_owner_count(int $orgId): int
{
    $stmt = db()->prepare("SELECT COUNT(*) FROM organisation_members WHERE organisation_id = ? AND role = 'owner' AND accepted_at IS NOT NULL");
    $stmt->execute([$orgId]);
    return (int) $stmt->fetchColumn();
}

/**
 * Whether taking this person out (or making them a manager) would leave the organisation with
 * no owner while other people still run it. Pure, for the tests: $people as organisation_people().
 */
function organisation_would_lose_last_owner(array $people, int $userId): bool
{
    $owners = array_filter($people, static fn (array $p): bool => $p['role'] === 'owner' && $p['accepted_at'] !== null);
    $others = array_filter($people, static fn (array $p): bool => (int) $p['user_id'] !== $userId && $p['accepted_at'] !== null);
    $isOwner = (bool) array_filter($owners, static fn (array $p): bool => (int) $p['user_id'] === $userId);
    return $isOwner && count($owners) === 1 && $others !== [];
}

/** The organisations a member runs or is invited to, with their role, for their own lists. */
function member_organisations(int $userId): array
{
    $stmt = db()->prepare(
        'SELECT o.*, om.role, om.shown, om.accepted_at, om.invited_by, inviter.display_name AS invited_by_name
         FROM organisation_members om JOIN organisations o ON o.id = om.organisation_id
         LEFT JOIN users inviter ON inviter.id = om.invited_by
         WHERE om.user_id = ?
         ORDER BY om.accepted_at IS NOT NULL, o.name'
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

/**
 * The approved organisations a member can list things for (they help run them), for "Add a book
 * for…" choices. listing-form.php checks again when it's used.
 */
function member_listing_organisations(int $userId): array
{
    return array_values(array_filter(member_organisations($userId), static fn (array $o): bool =>
        $o['status'] === 'approved' && $o['account_id'] !== null && organisation_can($o, 'edit')));
}

/** The approved organisations shown on a member's profile (the ones its owners show them on). */
function member_shown_organisations(int $userId): array
{
    $stmt = db()->prepare(
        "SELECT o.id, o.name, o.kind, om.role FROM organisation_members om JOIN organisations o ON o.id = om.organisation_id
         WHERE om.user_id = ? AND om.accepted_at IS NOT NULL AND om.shown = 1 AND o.status = 'approved'
         ORDER BY o.name"
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

/** Approved organisations for the directory, optionally matching a search. */
function approved_organisations(string $q = '', string $kind = ''): array
{
    $where = ["o.status = 'approved'"];
    $params = [];
    if ($q !== '') {
        $like = '%' . like_escape($q) . '%';
        $where[] = '(o.name LIKE ? OR o.description LIKE ? OR o.area LIKE ?)';
        array_push($params, $like, $like, $like);
    }
    if (isset(ORGANISATION_KINDS[$kind])) {
        $where[] = 'o.kind = ?';
        $params[] = $kind;
    }
    $stmt = db()->prepare('SELECT o.* FROM organisations o WHERE ' . implode(' AND ', $where) . ' ORDER BY o.name LIMIT 200');
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Asks and new names waiting for the team, oldest first. */
function pending_organisations(): array
{
    return db()->query(
        "SELECT o.*, u.username AS requested_username, u.display_name AS requested_name, u.created_at AS requester_since
         FROM organisations o LEFT JOIN users u ON u.id = o.requested_by
         WHERE o.status = 'pending' OR (o.status = 'approved' AND o.pending_name <> '')
         ORDER BY o.updated_at"
    )->fetchAll();
}

function pending_organisation_count(): int
{
    try {
        return (int) db()->query("SELECT COUNT(*) FROM organisations WHERE status = 'pending' OR (status = 'approved' AND pending_name <> '')")->fetchColumn();
    } catch (PDOException) {
        return 0; // before the database upgrade
    }
}

/** Every organisation, for Admin → Organisations, with how many people run each. */
function all_organisations(string $q = ''): array
{
    $params = [];
    $where = '';
    if ($q !== '') {
        $where = 'WHERE o.name LIKE ?';
        $params[] = '%' . like_escape($q) . '%';
    }
    $stmt = db()->prepare(
        "SELECT o.*, (SELECT COUNT(*) FROM organisation_members om WHERE om.organisation_id = o.id AND om.accepted_at IS NOT NULL) AS people_count
         FROM organisations o {$where}
         ORDER BY FIELD(o.status, 'pending', 'approved', 'hidden', 'rejected'), o.name LIMIT 500"
    );
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** How many asks a member has waiting for the team. */
function member_pending_organisation_count(int $userId): int
{
    $stmt = db()->prepare("SELECT COUNT(*) FROM organisations WHERE requested_by = ? AND status = 'pending'");
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}

/** A notification to everyone who has accepted a place running the organisation (owners only if $ownersOnly). */
function notify_organisation_people(int $orgId, string $title, string $body, bool $ownersOnly = false, int $except = 0): void
{
    $stmt = db()->prepare('SELECT user_id FROM organisation_members WHERE organisation_id = ? AND accepted_at IS NOT NULL'
        . ($ownersOnly ? " AND role = 'owner'" : ''));
    $stmt->execute([$orgId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $userId) {
        if ((int) $userId === $except) {
            continue;
        }
        try {
            create_notification((int) $userId, 'organisation_update', $title, $body, 'organisation?id=' . $orgId);
        } catch (Throwable) {
            // the change itself still stands
        }
    }
}

/** "Waiting for approval" and so on, for the people running it and the team. */
function organisation_status_label(array $org): string
{
    return match ($org['status']) {
        'pending'  => 'Waiting for approval',
        'rejected' => 'Not approved',
        'hidden'   => 'Hidden by the team',
        default    => $org['pending_name'] !== '' ? 'New name waiting for approval' : 'Approved',
    };
}

/** The first letter of the name, for the round picture where a logo would be. */
function organisation_initial(array $org): string
{
    return mb_strtoupper(mb_substr((string) $org['name'], 0, 1));
}

/* ---------- An organisation's own account: its listings and shared inbox ---------- */

/**
 * users.is_system for an organisation's account. (1 is the site's own account: see
 * site_account_lib.php.) Like the site account it can't sign in, isn't listed with members and
 * has no member profile; its listings link to the organisation's page instead. The people running
 * the organisation act for it: they list items for it, and read and answer its messages from the
 * organisation's shared inbox (organisation-messages.php).
 */
const ORGANISATION_ACCOUNT_SYSTEM = 2;

/** True for an organisation's account (a users row). */
function is_organisation_account(?array $user): bool
{
    return $user !== null && (int) ($user['is_system'] ?? 0) === ORGANISATION_ACCOUNT_SYSTEM;
}

/**
 * The organisation's account id, made the first time it's needed (only for an approved
 * organisation). Its name, picture and whether its listings show follow the organisation.
 */
function organisation_account_id(array $org): int
{
    if ($org['account_id'] !== null) {
        return (int) $org['account_id'];
    }
    if ($org['status'] !== 'approved') {
        return 0;
    }
    // "~" can't be in usernames people register, so nobody can take this name (as with "~site").
    db()->prepare(
        "INSERT INTO users (username, email, password_hash, display_name, area, approval, email_verified_at, is_system, profile_photo,
            show_last_seen, email_notify_new_message, email_notify_account_approved, email_notify_listing_submitted,
            email_notify_listing_approved, email_notify_search_digest, email_notify_listing_availability, email_notify_wanted, discord_dm)
         VALUES (?, ?, '!', ?, ?, 'approved', UTC_TIMESTAMP(), ?, ?, 0, 0, 0, 0, 0, 0, 0, 0, 0)"
    )->execute(['~org' . (int) $org['id'], 'organisation-' . (int) $org['id'] . '@site.invalid', mb_substr((string) $org['name'], 0, 50),
        mb_substr((string) $org['area'], 0, 100), ORGANISATION_ACCOUNT_SYSTEM, $org['photo']]);
    $accountId = (int) db()->lastInsertId();
    db()->prepare('UPDATE organisations SET account_id = ? WHERE id = ?')->execute([$accountId, (int) $org['id']]);
    return $accountId;
}

/**
 * Brings the organisation's account in line with it: name and picture, and its listings hidden
 * (like a member taking a break) whenever the organisation isn't approved.
 */
function sync_organisation_account(int $orgId): void
{
    $org = find_organisation($orgId);
    if (!$org || $org['account_id'] === null) {
        return;
    }
    db()->prepare('UPDATE users SET display_name = ?, area = ?, profile_photo = ?,
                       listings_paused_at = IF(?, NULL, COALESCE(listings_paused_at, UTC_TIMESTAMP()))
                   WHERE id = ? AND is_system = ?')
        ->execute([mb_substr((string) $org['name'], 0, 50), mb_substr((string) $org['area'], 0, 100), $org['photo'],
            $org['status'] === 'approved' ? 1 : 0, (int) $org['account_id'], ORGANISATION_ACCOUNT_SYSTEM]);
}

/** The organisation an account belongs to, or null for anyone else. */
function organisation_for_account(int $accountId): ?array
{
    static $cache = [];
    if (!array_key_exists($accountId, $cache)) {
        $stmt = db()->prepare('SELECT * FROM organisations WHERE account_id = ?');
        $stmt->execute([$accountId]);
        $cache[$accountId] = $stmt->fetch() ?: null;
    }
    return $cache[$accountId];
}

/**
 * The accounts a member acts for: their own, and those of the organisations they help run
 * (accepted). Used wherever "is this theirs?" is asked of a listing or message.
 */
function member_account_ids(int $userId): array
{
    static $cache = [];
    if (isset($cache[$userId])) {
        return $cache[$userId];
    }
    $ids = [$userId];
    if (function_exists('db') && $userId > 0) {
        try {
            $stmt = db()->prepare('SELECT o.account_id FROM organisation_members om JOIN organisations o ON o.id = om.organisation_id
                                   WHERE om.user_id = ? AND om.accepted_at IS NOT NULL AND o.account_id IS NOT NULL');
            $stmt->execute([$userId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $accountId) {
                $ids[] = (int) $accountId;
            }
        } catch (PDOException) {
            // before the database upgrade
        }
    }
    return $cache[$userId] = $ids;
}

/** Whether the member is, or acts for, this account. */
function acts_for(?array $viewer, int $accountId): bool
{
    return $viewer !== null && $accountId > 0 && in_array($accountId, member_account_ids((int) $viewer['id']), true);
}

/** The organisation's listings for its page: live ones for everyone; drafts and the rest too for the people running it. */
function organisation_listings(int $accountId, bool $running): array
{
    $statuses = $running ? "'active','pending','rejected','stale','draft','done'" : "'active'";
    $stmt = db()->prepare("SELECT l.* FROM listings l WHERE l.user_id = ? AND l.status IN ({$statuses})
                           ORDER BY l.status = 'active' DESC, l.created_at DESC, l.id DESC LIMIT 100");
    $stmt->execute([$accountId]);
    return $stmt->fetchAll();
}

/**
 * The organisation's conversations, newest first: [listing_id, other_id, title, display_name,
 * last_at, last_body, unread]. Every conversation is about one of its listings.
 */
function organisation_conversations(int $accountId): array
{
    $stmt = db()->prepare(
        'SELECT t.listing_id, t.other_id, l.title, u.display_name, u.is_system AS other_system, t.last_at, t.unread,
                (SELECT x.body FROM messages x WHERE x.listing_id = t.listing_id AND x.deleted_at IS NULL
                    AND ((x.sender_id = ? AND x.recipient_id = t.other_id) OR (x.sender_id = t.other_id AND x.recipient_id = ?))
                 ORDER BY x.id DESC LIMIT 1) AS last_body
         FROM (SELECT m.listing_id, IF(m.sender_id = ?, m.recipient_id, m.sender_id) AS other_id, MAX(m.created_at) AS last_at,
                      SUM(m.recipient_id = ? AND m.read_at IS NULL AND m.deleted_at IS NULL) AS unread
               FROM messages m WHERE m.sender_id = ? OR m.recipient_id = ?
               GROUP BY m.listing_id, other_id) t
         JOIN listings l ON l.id = t.listing_id JOIN users u ON u.id = t.other_id
         ORDER BY t.last_at DESC LIMIT 200'
    );
    $stmt->execute([$accountId, $accountId, $accountId, $accountId, $accountId, $accountId]);
    return $stmt->fetchAll();
}

/** Unread messages waiting in the organisation's inbox. */
function organisation_unread_count(int $accountId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL AND deleted_at IS NULL');
    $stmt->execute([$accountId]);
    return (int) $stmt->fetchColumn();
}

/**
 * A new message to an organisation goes to everyone running it (in-site notification and push;
 * email for those who get emails about new messages). Called from send_message_notification().
 */
function notify_organisation_inbox(array $account, array $sender, array $listing): bool
{
    $org = organisation_for_account((int) $account['id']);
    if (!$org) {
        return false;
    }
    $link = 'organisation-messages?id=' . (int) $org['id'] . '&listing=' . (int) $listing['id'] . '&with=' . (int) $sender['id'];
    $stmt = db()->prepare('SELECT u.* FROM organisation_members om JOIN users u ON u.id = om.user_id
                           WHERE om.organisation_id = ? AND om.accepted_at IS NOT NULL AND u.is_banned = 0');
    $stmt->execute([(int) $org['id']]);
    $site = site_name();
    foreach ($stmt->fetchAll() as $person) {
        if ((int) $person['id'] === (int) $sender['id']) {
            continue;
        }
        try {
            create_notification((int) $person['id'], 'new_message', 'New message for ' . $org['name'],
                'Someone sent ' . $org['name'] . ' a message. Sign in to read it.', $link);
            send_push_to_user((int) $person['id'], 'New message for ' . $org['name'], 'Sign in to read it.', site_url($link),
                'message-org-' . (int) $listing['id'] . '-' . (int) $sender['id']);
            if (email_notification_enabled('new_message', $person)) {
                send_email($person['email'], 'New message for ' . $org['name'] . ' on ' . $site,
                    "Hi {$person['display_name']},\n\n{$sender['display_name']} sent {$org['name']} a message about \"{$listing['title']}\" on {$site}.\n\n"
                    . "Sign in to read and reply:\n" . site_url($link) . "\n\n{$site}\n");
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: organisation message notification failed: ' . $ex->getMessage());
        }
    }
    return true;
}

/**
 * For an organisation's account: its name and the members running it (accepted, not suspended),
 * so notifications meant for it reach them. Null for any other account.
 */
function organisation_account_people(int $userId): ?array
{
    static $cache = [];
    if (!array_key_exists($userId, $cache)) {
        $cache[$userId] = null;
        try {
            $org = organisation_for_account($userId);
            if ($org) {
                $stmt = db()->prepare('SELECT om.user_id FROM organisation_members om JOIN users u ON u.id = om.user_id
                                       WHERE om.organisation_id = ? AND om.accepted_at IS NOT NULL AND u.is_banned = 0');
                $stmt->execute([(int) $org['id']]);
                $cache[$userId] = ['name' => (string) $org['name'], 'people' => array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))];
            }
        } catch (PDOException) {
            // before the database upgrade
        }
    }
    return $cache[$userId];
}

/**
 * Makes an uploaded organisation picture fit the round avatar: logos often sit on a large empty
 * (transparent, or one flat colour) canvas, which left them small and off to one side in the
 * circle. Trims that margin, then centres what's left on a square with a little room around it.
 * Works on the stored file in place, before its smaller copies are made; anything it can't
 * handle (animated images, no GD) is left as uploaded.
 */
function fit_organisation_picture(string $name): void
{
    if (!function_exists('imagecropauto') || !photo_can_rotate($name)) {
        return;
    }
    $path = config('upload_dir') . '/' . $name;
    $info = @getimagesize($path);
    $image = $info ? @imagecreatefromstring((string) file_get_contents($path)) : false;
    if (!$image) {
        return;
    }
    $alpha = $info[2] !== IMAGETYPE_JPEG;
    if ($alpha) {
        imagealphablending($image, false);
        imagesavealpha($image, true);
    }
    // The colour around the logo (its top-left corner), to fill the square with.
    $corner = imagecolorsforindex($image, imagecolorat($image, 0, 0));
    // Transparent edges first; otherwise edges of one flat colour (a logo on white, say).
    // (Some GD versions hand back an uncropped copy rather than false when there's nothing to trim.)
    $trimmed = $alpha && $corner['alpha'] > 0 ? @imagecropauto($image, IMG_CROP_TRANSPARENT) : false;
    if (!$trimmed || (imagesx($trimmed) === imagesx($image) && imagesy($trimmed) === imagesy($image))) {
        $trimmed = @imagecropauto($image, IMG_CROP_SIDES);
    }
    if (!$trimmed || (imagesx($trimmed) === imagesx($image) && imagesy($trimmed) === imagesy($image))) {
        // No empty margin (a photo, say): left as it is, and the circle shows its middle.
        if ($trimmed) {
            imagedestroy($trimmed);
        }
        imagedestroy($image);
        return;
    }
    imagedestroy($image);
    $image = $trimmed;
    $width = imagesx($image);
    $height = imagesy($image);
    $edge = (int) ceil(max($width, $height) * 1.06); // a little room, so nothing touches the circle
    $square = imagecreatetruecolor($edge, $edge);
    if ($alpha) {
        imagealphablending($square, false);
        imagesavealpha($square, true);
        $fill = imagecolorallocatealpha($square, $corner['red'], $corner['green'], $corner['blue'], $corner['alpha']);
    } else {
        $fill = imagecolorallocate($square, $corner['red'], $corner['green'], $corner['blue']);
    }
    imagefill($square, 0, 0, $fill);
    imagecopy($square, $image, intdiv($edge - $width, 2), intdiv($edge - $height, 2), 0, 0, $width, $height);
    imagedestroy($image);
    $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $saved = match ($info[2]) {
        IMAGETYPE_JPEG => imagejpeg($square, $temp, 82),
        IMAGETYPE_PNG => imagepng($square, $temp, 9),
        IMAGETYPE_WEBP => imagewebp($square, $temp, 82),
        default => false,
    };
    imagedestroy($square);
    if (!$saved || !@rename($temp, $path)) {
        @unlink($temp);
    }
}

/* ---------- Activity log (organisation-log.php) ---------- */

/** What each logged action is called on the activity page. */
const ORGANISATION_LOG_ACTIONS = [
    'asked' => 'Asked for the profile',
    'edited' => 'Edited the profile',
    'rename_asked' => 'Asked for a new name',
    'picture' => 'Changed the picture',
    'cover' => 'Changed the cover image',
    'approved' => 'Approved the profile',
    'rejected' => 'Didn\'t approve the profile',
    'name_approved' => 'Approved the new name',
    'name_rejected' => 'Didn\'t approve the new name',
    'hidden' => 'Hid the profile',
    'shown_again' => 'Showed the profile again',
    'emptied' => 'Taken down: nobody runs it any more',
    'invited' => 'Invited someone',
    'invite_cancelled' => 'Cancelled an invitation',
    'joined' => 'Joined',
    'declined' => 'Declined an invitation',
    'role_changed' => 'Changed someone\'s role',
    'removed' => 'Removed someone',
    'left' => 'Left',
    'person_shown' => 'Showed someone on the profile',
    'person_hidden' => 'Hid someone from the profile',
    'listing_added' => 'Added a listing',
    'listing_edited' => 'Edited a listing',
    'listing_changed' => 'Changed a listing',
];

/**
 * Notes something done to an organisation's profile, for its owners' activity page. Never stops
 * the change itself: a site part-way through an upgrade (no table yet) just doesn't log it.
 */
function log_organisation(int $orgId, ?int $actorId, string $action, string $detail = '', bool $byTeam = false): void
{
    if (!function_exists('db') || $orgId <= 0) {
        return;
    }
    try {
        db()->prepare('INSERT INTO organisation_log (organisation_id, actor_id, by_team, action, detail) VALUES (?, ?, ?, ?, ?)')
            ->execute([$orgId, $actorId ?: null, $byTeam ? 1 : 0, $action, mb_substr($detail, 0, 500)]);
    } catch (Throwable) {
    }
}

/** A page of an organisation's activity, newest first, with whoever did each thing. */
function organisation_log_entries(int $orgId, int $limit, int $offset = 0): array
{
    $stmt = db()->prepare('SELECT ol.*, u.display_name, u.username FROM organisation_log ol LEFT JOIN users u ON u.id = ol.actor_id
                           WHERE ol.organisation_id = ? ORDER BY ol.id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset));
    $stmt->execute([$orgId]);
    return $stmt->fetchAll();
}

function organisation_log_count(int $orgId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM organisation_log WHERE organisation_id = ?');
    $stmt->execute([$orgId]);
    return (int) $stmt->fetchColumn();
}

/** Who can see the activity: its owners, and site admins. */
function can_see_organisation_log(?array $membership, bool $siteAdmin): bool
{
    return $siteAdmin || organisation_role($membership) === 'owner';
}

/** The organisation behind a listing's owner account, if it's one, for logging listing changes. */
function organisation_id_for_account(int $accountId): int
{
    if (!function_exists('db')) {
        return 0;
    }
    $org = organisation_for_account($accountId);
    return $org ? (int) $org['id'] : 0;
}
