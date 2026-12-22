<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * An organisation's shared profile. Anyone who can browse sees it once it's approved; the people
 * running it also see its status and, if they're an owner, who runs it with them (invite, change
 * roles, remove). Changes are made in organisation-action.php and organisation-form.php.
 */
require_member_if_locked();
$viewer = current_user();
$viewerId = $viewer && is_approved($viewer) ? (int) $viewer['id'] : 0;
$orgId = (int) ($_GET['id'] ?? 0);
$org = find_organisation($orgId);
$membership = $org && $viewerId ? organisation_membership($orgId, $viewerId) : null;
$team = $viewerId && can_review_organisations($viewer);
$siteAdmin = $viewerId && is_admin($viewer);

if (!organisation_visible_to($org, $membership, (bool) $team)) {
    // An invitation still lets the invited member see what they're being asked to join.
    if (!$org || !$membership) {
        http_response_code(404);
        render_header('Organisation not found');
        echo '<div class="empty">' . site_cat('page', '{Cat} may have knocked it off the table.', ['peek']) . '<h1>Organisation not found</h1><p>It may have been removed, or it\'s still waiting for approval. <a href="organisations">See all organisations</a>.</p></div>';
        render_footer();
        exit;
    }
}

$role = organisation_role($membership);
$canEdit = organisation_can($membership, 'edit', (bool) $siteAdmin);
$canPeople = organisation_can($membership, 'people', (bool) $siteAdmin);
$invited = $membership && $membership['accepted_at'] === null;
$people = organisation_people($orgId);
// "View public profile": the people running it (and the team) can see it as other members do,
// with nothing to manage on it.
$canPreview = ($membership && $membership['accepted_at'] !== null) || $team;
$preview = $canPreview && isset($_GET['preview']);
if ($preview) {
    $role = '';
    $canEdit = $canPeople = $invited = $team = false;
}
// Its listings (shown once it's approved and has listed something) and, for the people running it, its inbox.
$accountId = $org['account_id'] !== null ? (int) $org['account_id'] : 0;
$running = $role !== ''; // drafts, the rest and the inbox: only for the people running it
$orgListings = $accountId && ($org['status'] === 'approved' || $running) ? organisation_listings($accountId, $running) : [];
if (!$running && $viewer) {
    // Muted words and categories still apply, as everywhere else.
    $orgListings = array_values(array_filter($orgListings, static fn (array $l): bool => !listing_is_muted($l, $viewer)));
}
$unreadForOrg = $running && $accountId ? organisation_unread_count($accountId) : 0;
if ($orgListings) {
    favourite_counts(array_column($orgListings, 'id'));
}
// Who's shown as running it: those who accepted and chose to be shown, minus anyone suspended or
// blocked either way. Only members see names (as with member profiles).
$shownPeople = !$viewerId ? [] : array_values(array_filter($people, static fn (array $p): bool => $p['accepted_at'] !== null
    && (int) $p['shown'] === 1 && !(int) $p['is_banned']
    && ((int) $p['user_id'] === $viewerId || !member_blocked_between($viewerId, (int) $p['user_id']))));

render_header($org['name']);
?>
<?php if ($preview): ?>
    <div class="flash flash-info" role="status">
        <strong>You're seeing this profile as other members see it.</strong>
        <a href="organisation?id=<?= $orgId ?>">Back to your view</a>
    </div>
<?php endif; ?>
<section class="member-profile organisation-profile<?= $org['cover'] !== null ? ' has-cover' : '' ?>">
    <?php if ($org['cover'] !== null): ?>
        <div class="organisation-cover">
            <img src="<?= e((string) photo_medium_url($org['cover'])) ?>" srcset="<?= e(photo_srcset($org['cover'])) ?>" sizes="(max-width: 1100px) 100vw, 1100px" alt="">
        </div>
    <?php endif; ?>
    <div class="member-profile-avatar">
        <?php if ($org['photo'] !== null): ?>
            <img class="organisation-picture" src="<?= e((string) photo_thumb_url($org['photo'])) ?>" alt="<?= e($org['name']) ?>'s picture">
        <?php else: ?>
            <span aria-hidden="true"><?= e(organisation_initial($org)) ?></span>
        <?php endif; ?>
    </div>
    <div class="member-profile-details">
        <p class="my-profile-kicker"><?= e(organisation_kind_name($org['kind'])) ?></p>
        <h1><?= e($org['name']) ?></h1>
        <?php if ($org['area'] !== ''): ?><p class="member-profile-location"><?= e($org['area']) ?></p><?php endif; ?>
        <?php if ($org['website'] !== ''): ?>
            <p><a href="<?= e($org['website']) ?>" rel="noopener noreferrer" target="_blank"><?= e(preg_replace('~^https?://~i', '', rtrim($org['website'], '/'))) ?><span class="sr-only"> (opens another site)</span></a></p>
        <?php endif; ?>
        <p class="meta">On <?= e(site_name()) ?> since <?= e(date('M Y', strtotime($org['created_at'] . ' UTC'))) ?></p>
    </div>
    <?php
    // The everyday things as buttons; the rest in one "Manage" menu, so the header stays tidy.
    $manageLinks = array_filter([
        'Edit profile' => $canEdit ? 'organisation-form?id=' . $orgId : null,
        'Activity' => !$preview && can_see_organisation_log($membership, (bool) $siteAdmin) ? 'organisation-log?id=' . $orgId : null,
        'Impact' => !$preview && ($running || $siteAdmin) && impact_page_enabled() ? 'impact?org=' . $orgId : null,
        'View public profile' => $canPreview && !$preview ? 'organisation?id=' . $orgId . '&preview=1' : null,
    ]);
    ?>
    <div class="member-profile-actions organisation-actions">
        <?php if ($canEdit && $org['status'] === 'approved'): ?><a class="button" href="listing-form?org=<?= $orgId ?>">+ Add listing</a><?php endif; ?>
        <?php if ($canEdit && $org['status'] === 'approved' && bookshelf_enabled()): // a book for the Booknook, on the book form ?>
            <a class="button ghost" href="listing-form?org=<?= $orgId ?>&amp;cat=<?= e(urlencode(BOOK_CATEGORY . '/other-books')) ?>">+ Add a book</a>
        <?php endif; ?>
        <?php if ($running): ?>
            <a class="button ghost" href="organisation-messages?id=<?= $orgId ?>">Messages<?php if ($unreadForOrg): ?> <span class="badge"><?= $unreadForOrg ?><span class="sr-only"> unread</span></span><?php endif; ?></a>
        <?php endif; ?>
        <?php if ($manageLinks): ?>
            <details class="drafts-menu organisation-manage">
                <summary class="button ghost">Manage</summary>
                <div class="drafts-menu-panel">
                    <ul>
                        <?php foreach ($manageLinks as $label => $href): ?>
                            <li><a href="<?= e($href) ?>"><span class="drafts-menu-title"><?= e($label) ?></span></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </details>
        <?php endif; ?>
    </div>
    <p class="member-profile-text"><?= nl2br(e($org['description'])) ?></p>
</section>

<?php if ($invited): ?>
    <section class="admin-panel wide-panel" aria-labelledby="org-invite">
        <h2 id="org-invite">You're invited to help run this profile</h2>
        <p>You've been asked to be <?= $membership['role'] === 'owner' ? 'an <strong>owner</strong>: you could edit the profile and choose who runs it' : 'a <strong>manager</strong>: you could edit the profile' ?>. Nothing changes on your own profile unless you accept.</p>
        <form method="post" action="organisation-action">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= $orgId ?>">
            <p class="hint"><?= (int) $membership['shown']
                ? 'If you accept, you\'ll be shown on the organisation\'s profile, and it on yours.'
                : 'If you accept, you won\'t be shown on the organisation\'s profile, or it on yours.' ?>
                Its owners choose this, and can change it later.</p>
            <button class="button" name="action" value="accept">Accept</button>
            <button class="button ghost" name="action" value="decline">Decline</button>
        </form>
    </section>
<?php endif; ?>

<?php if ($role || $team): ?>
    <?php if ($org['status'] !== 'approved' || $org['pending_name'] !== ''): ?>
        <div class="flash flash-<?= $org['status'] === 'rejected' || $org['status'] === 'hidden' ? 'error' : 'info' ?>" role="status">
            <strong><?= e(organisation_status_label($org)) ?>.</strong>
            <?php if ($org['status'] === 'pending'): ?>
                Only the people running it and the site team can see this profile until it's approved.
            <?php elseif ($org['status'] === 'rejected'): ?>
                <?= $org['review_note'] !== '' ? 'The team said: ' . e($org['review_note']) : 'The team didn\'t give a reason.' ?>
                <?php if ($canEdit): ?>You can change the profile and ask again.<?php endif; ?>
            <?php elseif ($org['status'] === 'hidden'): ?>
                Nobody else can see it. <?= $org['review_note'] !== '' ? 'The team said: ' . e($org['review_note']) : '' ?>
            <?php else: ?>
                It's still shown as "<?= e($org['name']) ?>" until the team approves "<?= e($org['pending_name']) ?>".
            <?php endif; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

<section class="organisation-listings" id="org-listings" aria-labelledby="org-listings-title">
    <h2 id="org-listings-title">Listings</h2>
    <?php if ($accountId && bookshelf_enabled() && array_filter($orgListings, static fn (array $l): bool => $l['category'] === BOOK_CATEGORY)): ?>
        <p class="meta"><a href="bookshelf?owner=<?= $accountId ?>">See its books in the Booknook</a>, where you can borrow them too.</p>
    <?php endif; ?>
    <?php if (!$orgListings): ?>
        <div class="empty"><p><?= $canEdit && $org['status'] === 'approved'
            ? 'Nothing listed yet. Items you add with <strong>Add listing</strong> show the organisation as the lister, and messages about them come to its shared inbox.'
            : 'Nothing listed right now.' ?></p></div>
    <?php else: ?>
        <div class="grid">
            <?php foreach ($orgListings as $listing): ?>
                <?php if ($running && $listing['status'] !== 'active'): // drafts and the rest: just for the people running it ?>
                    <div class="organisation-listing-other">
                        <?= listing_card($listing) ?>
                        <p class="meta"><span class="tag"><?= e(LISTING_STATUSES[$listing['status']] ?? $listing['status']) ?></span>
                            <a href="listing-form?id=<?= (int) $listing['id'] ?>"><?= $listing['status'] === 'draft' ? 'Finish draft' : 'Edit' ?></a></p>
                    </div>
                <?php else: ?>
                    <?= listing_card($listing) ?>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php if (dropoffs_enabled() && ($canEdit || $running) && $org['status'] === 'approved'): // drop-offs (dropoff_lib.php) ?>
    <?php $orgDropoffs = organisation_dropoffs($orgId); ?>
    <section class="admin-panel wide-panel" id="org-dropoffs" aria-labelledby="org-dropoffs-title">
        <h2 id="org-dropoffs-title">Drop-offs</h2>
        <p class="hint">For members who can't meet in person: one leaves an item with you, and the other collects it with a code. You'll get a notification when something is left.</p>
        <?php if (!empty($org['dropoff']) && ($orgHours = dropoff_hours_label(['days' => $org['dropoff_days'] ?? DROPOFF_EVERY_DAY, 'opens' => $org['dropoff_opens'] ?? null, 'closes' => $org['dropoff_closes'] ?? null])) !== ''): ?>
            <p class="meta"><?= e($orgHours) ?>. Members can only choose a day you're open.</p>
        <?php endif; ?>
        <?php if (!empty($org['dropoff']) && ($orgClosed = dropoff_closure_label(['closed_from' => $org['dropoff_closed_from'] ?? null, 'closed_until' => $org['dropoff_closed_until'] ?? null])) !== ''): ?>
            <p class="flash flash-info"><?= e($orgClosed) ?>. Members can't choose those days.</p>
        <?php endif; ?>
        <?php if ($orgDropoffs): ?>
            <div class="table-wrap">
                <table class="list-table">
                    <thead><tr><th>Item</th><th>Where it's got to</th><th>Code</th><th>Hand it over</th></tr></thead>
                    <tbody>
                        <?php foreach ($orgDropoffs as $d): ?>
                            <tr>
                                <td><?= e($d['title']) ?></td>
                                <td><?= $d['status'] === 'completed' ? 'Collected ' . e(nice_date((string) $d['recipient_completed_at']))
                                    : ($d['proposer_completed_at'] !== null ? 'Left ' . e(nice_date((string) $d['proposer_completed_at'])) . ', waiting to be collected'
                                    : 'On its way, by ' . e(dropoff_by_label((string) $d['starts_at']))) ?></td>
                                <td><?= $d['status'] === 'completed' ? '—' : '<strong>' . e(dropoff_code_display((string) $d['dropoff_code'])) . '</strong>' ?></td>
                                <td>
                                    <?php if ($d['status'] === 'accepted' && $d['proposer_completed_at'] !== null): ?>
                                        <form method="post" action="organisation-action" class="code-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="id" value="<?= $orgId ?>">
                                            <input type="hidden" name="proposal_id" value="<?= (int) $d['id'] ?>">
                                            <label class="sr-only" for="dropoff-code-<?= (int) $d['id'] ?>">The code they give you</label>
                                            <input id="dropoff-code-<?= (int) $d['id'] ?>" name="code" maxlength="10" autocomplete="off" placeholder="Their code" required>
                                            <button class="button small" name="action" value="dropoff_collected">Collected</button>
                                        </form>
                                    <?php else: ?>—<?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="hint">Ask for the code before handing anything over, and check it matches. The person collecting it can also mark it collected themselves.</p>
        <?php else: ?>
            <p class="meta"><?= !empty($org['dropoff']) ? 'Nothing on its way or waiting to be collected.' : 'Drop-offs are off.' ?></p>
        <?php endif; ?>
        <?php if ($canEdit): ?>
            <details>
                <summary><?= !empty($org['dropoff']) ? 'Change drop-off details' : 'Take drop-offs' ?></summary>
                <form method="post" action="organisation-action">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $orgId ?>">
                    <label class="check"><input type="checkbox" name="dropoff" value="1" <?= !empty($org['dropoff']) ? 'checked' : '' ?>> Members can leave items with us for someone to collect</label>
                    <label for="org-dropoff-address">Where to leave them <span class="hint">needed: a venue name and address, shown only to the two members</span></label>
                    <input id="org-dropoff-address" name="dropoff_address" maxlength="200" value="<?= e((string) ($org['dropoff_address'] ?? '')) ?>" placeholder="e.g. The Hub, 12 High Street, Gloucester">
                    <label for="org-dropoff-notes">How it works <span class="hint">optional: who to ask, where to go</span></label>
                    <input id="org-dropoff-notes" name="dropoff_notes" maxlength="500" value="<?= e((string) ($org['dropoff_notes'] ?? '')) ?>" placeholder="e.g. Ask at the front desk">
                    <?= dropoff_hours_fields('org-dropoff', (int) ($org['dropoff_days'] ?? DROPOFF_EVERY_DAY), $org['dropoff_opens'] ?? null, $org['dropoff_closes'] ?? null, $org['dropoff_closed_from'] ?? null, $org['dropoff_closed_until'] ?? null) ?>
                    <button class="button small" name="action" value="dropoff_settings">Save</button>
                </form>
            </details>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($shownPeople || $canPeople): ?>
    <section class="organisation-people" aria-labelledby="org-people">
        <h2 id="org-people"><?= $canPeople ? 'Who runs this profile' : 'Run by' ?></h2>
        <?php if (!$canPeople): ?>
            <ul class="organisation-people-list">
                <?php foreach ($shownPeople as $p): ?>
                    <li><a href="member?id=<?= (int) $p['user_id'] ?>"><?= e($p['display_name']) ?></a> <span class="meta"><?= e(ORGANISATION_ROLES[$p['role']]) ?></span></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <div class="table-wrap">
                <table class="list-table">
                    <thead><tr><th>Member</th><th>Role</th><th>Shown</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($people as $p): $pid = (int) $p['user_id']; ?>
                        <tr>
                            <td><a href="member?id=<?= $pid ?>"><?= e($p['display_name']) ?></a> <span class="meta">@<?= e($p['username']) ?></span>
                                <?php if ($p['accepted_at'] === null): ?><span class="tag">Invited</span><?php endif; ?></td>
                            <td><?= e(ORGANISATION_ROLES[$p['role']]) ?></td>
                            <td><?= (int) $p['shown'] ? 'Yes' : 'No' ?><?php if ($p['accepted_at'] === null): ?> <span class="meta">(once they join)</span><?php endif; ?></td>
                            <td class="actions">
                                <?php // owners choose who appears on the profile, from the invitation on ?>
                                    <form method="post" action="organisation-action" class="inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= $orgId ?>">
                                        <input type="hidden" name="user_id" value="<?= $pid ?>">
                                        <input type="hidden" name="shown" value="<?= (int) $p['shown'] ? '0' : '1' ?>">
                                        <button class="button small ghost" name="action" value="set_shown"
                                                aria-label="<?= e(((int) $p['shown'] ? 'Hide ' : 'Show ') . $p['display_name'] . ' on the profile') ?>"><?= (int) $p['shown'] ? 'Hide' : 'Show' ?></button>
                                    </form>
                                <?php if ($p['accepted_at'] !== null && $pid !== $viewerId): ?>
                                    <form method="post" action="organisation-action" class="inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= $orgId ?>">
                                        <input type="hidden" name="user_id" value="<?= $pid ?>">
                                        <input type="hidden" name="role" value="<?= $p['role'] === 'owner' ? 'manager' : 'owner' ?>">
                                        <button class="button small ghost" name="action" value="set_role"><?= $p['role'] === 'owner' ? 'Make manager' : 'Make owner' ?></button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($pid !== $viewerId): ?>
                                    <form method="post" action="organisation-action" class="inline"
                                          data-confirm="<?= e(($p['accepted_at'] === null ? 'Cancel the invitation for ' : 'Remove ') . $p['display_name'] . '?') ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= $orgId ?>">
                                        <input type="hidden" name="user_id" value="<?= $pid ?>">
                                        <button class="button small danger" name="action" value="remove"><?= $p['accepted_at'] === null ? 'Cancel invitation' : 'Remove' ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$people): ?><tr><td colspan="4" class="meta">Nobody runs this profile at the moment.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if (count($people) < ORGANISATION_MAX_PEOPLE): ?>
                <form method="post" action="organisation-action" class="admin-panel organisation-invite">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $orgId ?>">
                    <input type="hidden" name="action" value="invite">
                    <h3>Invite someone to help</h3>
                    <div class="charity-row">
                        <div>
                            <label for="invite-username">Their username</label>
                            <input id="invite-username" name="username" maxlength="40" autocomplete="off" placeholder="e.g. sam_swaps" required>
                        </div>
                        <div>
                            <label for="invite-role">As</label>
                            <select id="invite-role" name="role">
                                <option value="manager">Manager: can edit the profile</option>
                                <option value="owner">Owner: can also choose who runs it</option>
                            </select>
                        </div>
                    </div>
                    <label class="check"><input type="checkbox" name="shown" value="1">
                        <span>Show them on the profile once they join (and the organisation on theirs)</span></label>
                    <p class="hint">They're asked first, and only join once they accept. The invitation tells them whether they'll be shown, and you can change it any time.</p>
                    <button type="submit" class="button">Send invitation</button>
                </form>
            <?php else: ?>
                <p class="hint">Up to <?= ORGANISATION_MAX_PEOPLE ?> people can run one profile.</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($role): ?>
    <section class="admin-panel wide-panel" aria-labelledby="org-you">
        <h2 id="org-you">You and this profile</h2>
        <p>You're <?= $role === 'owner' ? 'an owner' : 'a manager' ?>.</p>
        <p class="hint"><?= (int) $membership['shown'] ? 'You\'re shown on its profile, and it\'s shown on yours.' : 'You aren\'t shown on its profile, and it isn\'t shown on yours.' ?>
            <?= $role === 'owner' ? 'Owners choose who is shown, in the table above.' : 'The owners choose who is shown.' ?></p>
        <form method="post" action="organisation-action" class="inline"
              data-confirm="<?= e('Leave ' . $org['name'] . '? You\'ll need inviting again to help run it.' . (count($people) === 1 ? ' Nobody else runs it, so it will be taken down.' : '')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= $orgId ?>">
            <button class="button small danger" name="action" value="leave">Leave</button>
        </form>
        <?php if ($role === 'owner' && $org['status'] === 'pending'): ?>
            <form method="post" action="organisation-action" class="inline" data-confirm="Withdraw your ask? The profile will be deleted.">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= $orgId ?>">
                <button class="button small ghost" name="action" value="withdraw">Withdraw the ask</button>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>

<p><a href="organisations">All organisations</a><?php if ($team): ?> · <a href="admin?tab=organisations">Admin: organisations</a><?php endif; ?></p>
<?php render_footer();
