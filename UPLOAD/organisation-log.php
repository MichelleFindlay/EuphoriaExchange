<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * An organisation's activity: what was done to its profile, its people and its listings, and by
 * whom (see log_organisation() in organisation_lib.php). For its owners and site admins only.
 * The site team's decisions show as "The site team" to owners; site admins also see which of the
 * team it was. Messages aren't logged here: the shared inbox already shows who wrote each reply.
 */
$user = require_login();
$uid = (int) $user['id'];
$orgId = (int) ($_GET['id'] ?? 0);
$org = find_organisation($orgId);
$siteAdmin = is_admin($user);
if (!$org || !is_approved($user) || !can_see_organisation_log(organisation_membership($orgId, $uid), $siteAdmin)) {
    flash('error', $org ? 'Only the owners of ' . $org['name'] . ' can see its activity.' : 'That organisation isn\'t available.');
    redirect($org ? 'organisation?id=' . $orgId : 'organisations');
}

$perPage = 50;
$total = organisation_log_count($orgId);
$pages = max(1, (int) ceil($total / $perPage));
$page = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
$entries = organisation_log_entries($orgId, $perPage, ($page - 1) * $perPage);

/** Who did it, as the person looking can be told. */
$who = static function (array $entry) use ($siteAdmin): string {
    if ((int) $entry['by_team']) {
        return $siteAdmin && $entry['display_name'] !== null
            ? '<a href="member?id=' . (int) $entry['actor_id'] . '">' . e($entry['display_name']) . '</a> <span class="tag">Site team</span>'
            : 'The site team';
    }
    if ($entry['actor_id'] === null) {
        return $entry['action'] === 'emptied' ? 'Automatic' : '<span class="meta">A deleted account</span>';
    }
    return '<a href="member?id=' . (int) $entry['actor_id'] . '">' . e((string) $entry['display_name']) . '</a>';
};

render_header('Activity for ' . $org['name']);
?>
<div class="page-head">
    <h1>Activity for <?= e($org['name']) ?></h1>
    <a class="button ghost" href="organisation?id=<?= $orgId ?>">View profile</a>
</div>
<p class="lede">Changes to <?= e($org['name']) ?>'s profile, who runs it and its listings, newest first. Only its owners and the site's admins can see this page.</p>
<?php if (!$entries): ?>
    <div class="empty"><p>Nothing has been noted yet. Changes show here from now on.</p></div>
<?php else: ?>
    <div class="table-wrap">
        <table class="list-table organisation-log">
            <thead><tr><th>When</th><th>Who</th><th>What</th><th>Details</th></tr></thead>
            <tbody>
            <?php foreach ($entries as $entry): ?>
                <tr>
                    <td data-label="When"><time datetime="<?= e(gmdate('c', strtotime($entry['created_at'] . ' UTC'))) ?>"><?= e(nice_date((string) $entry['created_at'])) ?></time></td>
                    <td data-label="Who"><?= $who($entry) ?></td>
                    <td data-label="What"><?= e(ORGANISATION_LOG_ACTIONS[$entry['action']] ?? $entry['action']) ?></td>
                    <td data-label="Details"><?= $entry['detail'] !== '' ? e($entry['detail']) : '<span class="meta">–</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($pages > 1): ?>
        <nav class="pager" aria-label="Pages">
            <?php if ($page > 1): ?><a href="organisation-log?id=<?= $orgId ?>&amp;page=<?= $page - 1 ?>">← Newer</a><?php endif; ?>
            <span>Page <?= $page ?> of <?= $pages ?></span>
            <?php if ($page < $pages): ?><a href="organisation-log?id=<?= $orgId ?>&amp;page=<?= $page + 1 ?>">Older →</a><?php endif; ?>
        </nav>
    <?php endif; ?>
<?php endif; ?>
<?php render_footer();
