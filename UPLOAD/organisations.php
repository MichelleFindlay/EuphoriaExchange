<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * The organisations directory: approved shared profiles, plus (for members) the ones they run,
 * their asks waiting for the team and invitations to help run one. See organisation_lib.php.
 */
require_member_if_locked();
$viewer = current_user();
$member = $viewer && is_approved($viewer) ? $viewer : null;
$q = input($_GET, 'q', 100);
$kind = input($_GET, 'kind', 20);
$kind = isset(ORGANISATION_KINDS[$kind]) ? $kind : '';

$organisations = approved_organisations($q, $kind);
$mine = $member ? member_organisations((int) $member['id']) : [];
$invites = array_values(array_filter($mine, static fn (array $o): bool => $o['accepted_at'] === null));
$running = array_values(array_filter($mine, static fn (array $o): bool => $o['accepted_at'] !== null));

render_header('Organisations');
?>
<div class="page-head">
    <h1>Organisations</h1>
    <?php if ($member): ?><a class="button" href="organisation-form">+ Ask for an organisation profile</a><?php endif; ?>
</div>
<p class="lede">Community groups, charities, collectives and small businesses with a shared profile on <?= e(site_name()) ?>. Each one is run by members, and every profile is checked by the team before it appears here.</p>

<?php if ($invites): ?>
    <section class="admin-panel wide-panel" aria-labelledby="org-invites">
        <h2 id="org-invites">Invitations</h2>
        <ul class="wanted-list compact">
            <?php foreach ($invites as $o): ?>
                <li>
                    <a href="organisation?id=<?= (int) $o['id'] ?>"><?= e($o['name']) ?></a>
                    <span class="meta"><?= $o['invited_by_name'] !== null ? e($o['invited_by_name']) . ' asked you to be ' : 'You\'re asked to be ' ?><?= $o['role'] === 'owner' ? 'an owner' : 'a manager' ?><?= (int) $o['shown'] ? ', shown on its profile' : ', not shown on its profile' ?></span>
                    <form method="post" action="organisation-action" class="inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $o['id'] ?>">
                        <input type="hidden" name="return" value="organisations">
                        <button class="button small" name="action" value="accept">Accept</button>
                        <button class="button small ghost" name="action" value="decline">Decline</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="hint">Nothing shows on your profile until you accept. Each invitation says whether you'd be shown on the organisation's profile (and it on yours); its owners choose that, and can change it later.</p>
    </section>
<?php endif; ?>

<?php if ($running): ?>
    <section class="admin-panel wide-panel" aria-labelledby="org-mine">
        <h2 id="org-mine">Organisations you run</h2>
        <ul class="wanted-list compact">
            <?php foreach ($running as $o): ?>
                <li><a href="organisation?id=<?= (int) $o['id'] ?>"><?= e($o['name']) ?></a>
                    <span class="tag"><?= e(ORGANISATION_ROLES[$o['role']] ?? 'Manager') ?></span>
                    <?php if ($o['account_id'] !== null && ($orgUnread = organisation_unread_count((int) $o['account_id']))): ?>
                        <a class="badge" href="organisation-messages?id=<?= (int) $o['id'] ?>"><?= $orgUnread ?> unread <?= $orgUnread === 1 ? 'message' : 'messages' ?></a>
                    <?php endif; ?>
                    <?php if ($o['status'] !== 'approved' || $o['pending_name'] !== ''): ?><span class="tag"><?= e(organisation_status_label($o)) ?></span><?php endif; ?>
                    <a class="button small ghost" href="organisation?id=<?= (int) $o['id'] ?>">View profile</a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<form class="filters" method="get" action="organisations">
    <label class="sr-only" for="q">Search</label>
    <input id="q" name="q" type="search" placeholder="Search organisations" value="<?= e($q) ?>">
    <label class="sr-only" for="kind">Kind</label>
    <select id="kind" name="kind">
        <option value="">All kinds</option>
        <?php foreach (ORGANISATION_KINDS as $value => $label): ?><option value="<?= e($value) ?>" <?= $kind === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
    </select>
    <button type="submit" class="button">Search</button>
</form>

<?php if (!$organisations): ?>
    <div class="empty"><p>No organisations<?= $q !== '' || $kind !== '' ? ' match' : ' yet' ?>.</p>
        <?php if ($member && $q === '' && $kind === ''): ?><p><a class="button" href="organisation-form">Ask for the first one</a></p><?php endif; ?></div>
<?php else: ?>
    <ul class="wanted-list organisation-list">
        <?php foreach ($organisations as $o): ?>
            <li>
                <a class="wanted-item" href="organisation?id=<?= (int) $o['id'] ?>">
                    <span class="wanted-title"><span class="organisation-initial" aria-hidden="true"><?= e(organisation_initial($o)) ?></span> <?= e($o['name']) ?></span>
                    <span class="meta"><?= e(organisation_kind_name($o['kind'])) ?><?= $o['area'] !== '' ? ' · ' . e($o['area']) : '' ?></span>
                    <span class="organisation-summary"><?= e(mb_strimwidth($o['description'], 0, 160, '…')) ?></span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php render_footer();
