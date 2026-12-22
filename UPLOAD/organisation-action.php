<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Changes to who runs an organisation's profile (see organisation_lib.php):
 * invite, set_role, remove (owners, and site admins); accept, decline (the invited member);
 * set_shown (owners and site admins choose who is shown); leave (anyone running it);
 * withdraw (an owner, while the ask is still waiting); dropoff_settings (anyone who can edit it) and
 * dropoff_collected (anyone running it, with the collector's code), for drop-offs (dropoff_lib.php).
 */
$user = require_login();
$uid = (int) $user['id'];
if (!is_post()) {
    redirect('organisations');
}
verify_csrf();

$orgId = (int) ($_POST['id'] ?? 0);
$action = input($_POST, 'action', 20);
$org = find_organisation($orgId);
$membership = $org ? organisation_membership($orgId, $uid) : null;
$back = input($_POST, 'return', 40) === 'organisations' ? 'organisations' : 'organisation?id=' . $orgId;
if (!$org || (!$membership && !is_admin($user))) {
    flash('error', 'That organisation isn\'t available.');
    redirect('organisations');
}
$canPeople = organisation_can($membership, 'people', is_admin($user));
// A site admin who doesn't own it acts as the team, and the activity log says so.
$asTeam = is_admin($user) && organisation_role($membership) !== 'owner';
$log = static fn (string $action, string $detail = '') => log_organisation($orgId, $uid, $action, $detail, $asTeam);
$name = (string) $org['name'];
$target = static function () use ($orgId): array {
    $stmt = db()->prepare('SELECT om.*, u.display_name, u.username FROM organisation_members om JOIN users u ON u.id = om.user_id
                           WHERE om.organisation_id = ? AND om.user_id = ?');
    $stmt->execute([$orgId, (int) ($_POST['user_id'] ?? 0)]);
    $row = $stmt->fetch();
    if (!$row) {
        flash('error', 'That person isn\'t part of this organisation any more.');
        redirect('organisation?id=' . $orgId);
    }
    return $row;
};
/** Nobody runs it any more: hide it (the team can delete it or give it to someone). */
$hideIfEmpty = static function () use ($orgId): void {
    $stmt = db()->prepare('SELECT COUNT(*) FROM organisation_members WHERE organisation_id = ? AND accepted_at IS NOT NULL');
    $stmt->execute([$orgId]);
    if ((int) $stmt->fetchColumn() === 0) {
        // An approved profile is hidden (it can be shown again); an ask still waiting is closed.
        db()->prepare("UPDATE organisations SET status = IF(status = 'approved', 'hidden', 'rejected'), review_note = 'Nobody runs this profile any more.'
                       WHERE id = ? AND status IN ('approved','pending')")
            ->execute([$orgId]);
        sync_organisation_account($orgId); // its listings are hidden too
        log_organisation($orgId, null, 'emptied');
    }
};

switch ($action) {
    case 'invite':
        if (!$canPeople) {
            break;
        }
        $role = input($_POST, 'role', 10) === 'owner' ? 'owner' : 'manager';
        $username = ltrim(input($_POST, 'username', 40), '@');
        $stmt = db()->prepare("SELECT * FROM users WHERE username = ? AND is_banned = 0 AND is_system = 0 AND approval = 'approved'");
        $stmt->execute([$username]);
        $invitee = $stmt->fetch();
        // Someone who has blocked the inviter (or been blocked) can't be found, as on the rest of the site.
        if (!$invitee || member_blocked_between($uid, (int) $invitee['id'])) {
            flash('error', 'No member called "' . $username . '" was found. Check the spelling of their username (it\'s on their profile, after the @).');
            redirect($back);
        }
        if (organisation_membership($orgId, (int) $invitee['id'])) {
            flash('info', $invitee['display_name'] . ' is already part of it, or already invited.');
            redirect($back);
        }
        if (count(organisation_people($orgId)) >= ORGANISATION_MAX_PEOPLE) {
            flash('error', 'Up to ' . ORGANISATION_MAX_PEOPLE . ' people can run one profile.');
            redirect($back);
        }
        // Whether they're shown on the profile is the inviter's choice, made now (and changeable later).
        $shown = !empty($_POST['shown']) ? 1 : 0;
        db()->prepare('INSERT INTO organisation_members (organisation_id, user_id, role, shown, invited_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$orgId, (int) $invitee['id'], $role, $shown, $uid]);
        $log('invited', $invitee['display_name'] . ' (@' . $invitee['username'] . ') as ' . ($role === 'owner' ? 'an owner' : 'a manager')
            . ($shown ? ', shown on the profile' : ', not shown on the profile'));
        try {
            create_notification((int) $invitee['id'], 'organisation_invite', 'Help run ' . $name . '?',
                $user['display_name'] . ' invited you to be ' . ($role === 'owner' ? 'an owner' : 'a manager') . ' of ' . $name . '\'s profile. Accept or decline on its page.',
                'organisation?id=' . $orgId);
        } catch (Throwable) {
            // the invitation still shows on the Organisations page
        }
        flash('success', 'Invitation sent to ' . $invitee['display_name'] . '. They\'ll join once they accept.');
        redirect($back);

    case 'set_role':
        if (!$canPeople) {
            break;
        }
        $person = $target();
        $role = input($_POST, 'role', 10) === 'owner' ? 'owner' : 'manager';
        if ($role === 'manager' && organisation_would_lose_last_owner(organisation_people($orgId), (int) $person['user_id'])) {
            flash('error', 'Every organisation needs an owner. Make someone else an owner first.');
            redirect($back);
        }
        db()->prepare('UPDATE organisation_members SET role = ? WHERE organisation_id = ? AND user_id = ?')
            ->execute([$role, $orgId, (int) $person['user_id']]);
        $log('role_changed', $person['display_name'] . ' is now ' . ($role === 'owner' ? 'an owner' : 'a manager'));
        if ($person['accepted_at'] !== null && (int) $person['user_id'] !== $uid) {
            try {
                create_notification((int) $person['user_id'], 'organisation_update', 'You\'re now ' . ($role === 'owner' ? 'an owner' : 'a manager') . ' of ' . $name,
                    $user['display_name'] . ' changed your role.', 'organisation?id=' . $orgId);
            } catch (Throwable) {
            }
        }
        flash('success', $person['display_name'] . ' is now ' . ($role === 'owner' ? 'an owner.' : 'a manager.'));
        redirect($back);

    case 'remove':
        if (!$canPeople) {
            break;
        }
        $person = $target();
        if (organisation_would_lose_last_owner(organisation_people($orgId), (int) $person['user_id'])) {
            flash('error', 'Every organisation needs an owner. Make someone else an owner first.');
            redirect($back);
        }
        db()->prepare('DELETE FROM organisation_members WHERE organisation_id = ? AND user_id = ?')->execute([$orgId, (int) $person['user_id']]);
        $log($person['accepted_at'] === null ? 'invite_cancelled' : 'removed', (string) $person['display_name']);
        if ($person['accepted_at'] !== null) {
            $hideIfEmpty();
        }
        flash('success', $person['accepted_at'] === null ? 'Invitation cancelled.' : $person['display_name'] . ' no longer runs this profile.');
        redirect($back);

    case 'accept':
    case 'decline':
        if (!$membership || $membership['accepted_at'] !== null) {
            redirect($back);
        }
        if ($action === 'decline') {
            db()->prepare('DELETE FROM organisation_members WHERE organisation_id = ? AND user_id = ? AND accepted_at IS NULL')->execute([$orgId, $uid]);
            $log('declined');
            flash('success', 'Invitation declined.');
            redirect('organisations');
        }
        // Shown or not, as the owner who invited them chose (the invitation says which).
        db()->prepare('UPDATE organisation_members SET accepted_at = UTC_TIMESTAMP() WHERE organisation_id = ? AND user_id = ?')
            ->execute([$orgId, $uid]);
        $log('joined', 'as ' . ($membership['role'] === 'owner' ? 'an owner' : 'a manager'));
        notify_organisation_people($orgId, $user['display_name'] . ' joined ' . $name, $user['display_name'] . ' accepted your invitation to help run the profile.', true, $uid);
        flash('success', 'You\'re now helping run ' . $name . '.');
        redirect('organisation?id=' . $orgId);

    case 'set_shown':
        // Who appears on the profile (and has it on their own) is the owners' choice, and site admins'.
        if (!$canPeople) {
            break;
        }
        $person = $target();
        $shown = ($_POST['shown'] ?? '') === '1' ? 1 : 0;
        db()->prepare('UPDATE organisation_members SET shown = ? WHERE organisation_id = ? AND user_id = ?')
            ->execute([$shown, $orgId, (int) $person['user_id']]);
        $log($shown ? 'person_shown' : 'person_hidden', (string) $person['display_name']);
        $isSelf = (int) $person['user_id'] === $uid;
        if (!$isSelf && $person['accepted_at'] !== null) {
            try {
                create_notification((int) $person['user_id'], 'organisation_update',
                    $shown ? 'You\'re now shown as part of ' . $name : 'You\'re no longer shown as part of ' . $name,
                    $user['display_name'] . ($shown ? ' added you to the people shown on its profile (and it shows on yours).' : ' took you off the people shown on its profile. You still help run it.'),
                    'organisation?id=' . $orgId);
            } catch (Throwable) {
            }
        }
        flash('success', ($isSelf ? 'You\'re ' : $person['display_name'] . ' is ') . ($shown ? 'shown' : 'no longer shown') . ' as part of ' . $name . '.');
        redirect($back);

    case 'leave':
        if (organisation_role($membership) === '') {
            break;
        }
        if (organisation_would_lose_last_owner(organisation_people($orgId), $uid)) {
            flash('error', 'You\'re the only owner. Make someone else an owner before you leave.');
            redirect($back);
        }
        db()->prepare('DELETE FROM organisation_members WHERE organisation_id = ? AND user_id = ?')->execute([$orgId, $uid]);
        $log('left');
        $hideIfEmpty();
        notify_organisation_people($orgId, $user['display_name'] . ' left ' . $name, $user['display_name'] . ' no longer helps run the profile.', true);
        flash('success', 'You\'ve left ' . $name . '.');
        redirect('organisations');

    case 'withdraw':
        if (organisation_role($membership) !== 'owner' || $org['status'] !== 'pending') {
            break;
        }
        db()->prepare("DELETE FROM organisations WHERE id = ? AND status = 'pending'")->execute([$orgId]);
        foreach ([$org['photo'], $org['cover']] as $orgImage) {
            if ($orgImage !== null) {
                delete_photo((string) $orgImage);
            }
        }
        flash('success', 'Your ask was withdrawn and the profile deleted.');
        redirect('organisations');

    case 'dropoff_settings':
        // Whether members can leave things here for someone to collect (dropoff_lib.php).
        if (!organisation_can($membership, 'edit', is_admin($user))) {
            break;
        }
        $takes = !empty($_POST['dropoff']) ? 1 : 0;
        $address = input($_POST, 'dropoff_address', 200);
        $notes = input($_POST, 'dropoff_notes', 500);
        if ($takes && $address === '') {
            flash('error', 'Add where items should be left, such as your venue\'s address, so people know where to go.');
            redirect('organisation?id=' . $orgId . '#org-dropoffs');
        }
        [$openDays, $opens, $closes, $hoursError, $closedFrom, $closedUntil] = dropoff_hours_from_input($_POST);
        if ($takes && $hoursError !== '') {
            flash('error', $hoursError);
            redirect('organisation?id=' . $orgId . '#org-dropoffs');
        }
        if (!$takes && $hoursError !== '') {
            [$openDays, $opens, $closes, $closedFrom, $closedUntil] = [(int) $org['dropoff_days'], $org['dropoff_opens'], $org['dropoff_closes'],
                $org['dropoff_closed_from'] ?? null, $org['dropoff_closed_until'] ?? null]; // keep what was there
        }
        db()->prepare('UPDATE organisations SET dropoff = ?, dropoff_address = ?, dropoff_notes = ?, dropoff_days = ?, dropoff_opens = ?, dropoff_closes = ?, dropoff_closed_from = ?, dropoff_closed_until = ? WHERE id = ?')
            ->execute([$takes, $address, $notes, $openDays, $opens, $closes, $closedFrom, $closedUntil, $orgId]);
        $log('edited', 'Changed: drop-offs ' . ($takes ? 'on' : 'off'));
        flash('success', $takes ? 'Members can now offer to leave things with you for someone to collect.' : 'Drop-offs are off. Any already agreed can still be collected.');
        redirect('organisation?id=' . $orgId . '#org-dropoffs');

    case 'dropoff_collected':
        // Someone running it hands over a drop-off: the collector gave the code.
        if (organisation_role($membership) === '' && !is_admin($user)) {
            break;
        }
        $proposalStmt = db()->prepare("SELECT p.*, l.title FROM meetup_proposals p JOIN listings l ON l.id = p.listing_id
                                       WHERE p.id = ? AND p.dropoff_org_id = ? AND p.handover = 'dropoff'");
        $proposalStmt->execute([(int) ($_POST['proposal_id'] ?? 0), $orgId]);
        $dropoffPlan = $proposalStmt->fetch();
        $typed = strtoupper(str_replace([' ', '-'], '', input($_POST, 'code', 20)));
        if (!$dropoffPlan || !hash_equals((string) $dropoffPlan['dropoff_code'], $typed)) {
            flash('error', 'That code doesn\'t match. Ask the person collecting it to check the code in their conversation.');
            redirect('organisation?id=' . $orgId . '#org-dropoffs');
        }
        if (!mark_dropoff_collected((int) $dropoffPlan['id'], $uid)) {
            flash('info', 'That one isn\'t waiting to be collected (it may not have been left yet, or it was already collected).');
            redirect('organisation?id=' . $orgId . '#org-dropoffs');
        }
        foreach ([(int) $dropoffPlan['proposer_id'] => (int) $dropoffPlan['recipient_id'], (int) $dropoffPlan['recipient_id'] => (int) $dropoffPlan['proposer_id']] as $told => $otherPerson) {
            try {
                create_notification($told, 'dropoff', 'Drop-off collected',
                    "“{$dropoffPlan['title']}” was collected from {$name}. The exchange is complete.",
                    'messages?listing=' . (int) $dropoffPlan['listing_id'] . '&with=' . $otherPerson . '#proposal-' . (int) $dropoffPlan['id']);
            } catch (Throwable) {
                // it's still marked collected
            }
        }
        flash('success', 'Marked as collected. Both members have been told.');
        redirect('organisation?id=' . $orgId . '#org-dropoffs');
}

flash('error', 'You can\'t make that change to this organisation.');
redirect($back);
