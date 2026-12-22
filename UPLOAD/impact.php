<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_member_if_locked();

/*
 * The community impact page (lib/community/impact_lib.php). ?org=<id> shows one organisation's own
 * figures, to the people running it and site admins. ?format=csv downloads the same figures.
 */
if (!impact_page_enabled()) {
    http_response_code(404);
    render_header('Not available');
    echo '<div class="empty"><h1>The impact page isn\'t available</h1><p>This part of the site is switched off. <a href="./">Back to browsing</a>.</p></div>';
    render_footer();
    exit;
}
$viewer = current_user();
if (members_only() && !$viewer) {
    require_login('Please log in to see the community\'s impact.');
}

$org = null;
$orgId = (int) ($_GET['org'] ?? 0);
if ($orgId) {
    $org = find_organisation($orgId);
    $viewerId = $viewer && is_approved($viewer) ? (int) $viewer['id'] : 0;
    $runsIt = $org && $viewerId && organisation_role(organisation_membership($orgId, $viewerId)) !== '';
    if (!$org || !($runsIt || ($viewer && is_admin($viewer)))) {
        http_response_code(404);
        render_header('Not found');
        echo '<div class="empty"><h1>Not found</h1><p>An organisation\'s impact figures are only for the people running it. <a href="impact">See the whole community\'s impact</a>.</p></div>';
        render_footer();
        exit;
    }
}
$forOrg = $org !== null;
$exact = $forOrg; // an organisation's own figures are exact; the public ones hide small numbers
$recentSince = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-' . IMPACT_RECENT_MONTHS . ' months')->format('Y-m-d H:i:s');
$allTime = impact_totals(null, $org);
$recent = impact_totals($recentSince, $org);
$measures = impact_measures($forOrg);
if (!bookshelf_enabled() && !$allTime['books']) {
    unset($measures['books']);
}
if (!$allTime['dropoffs'] && !dropoffs_enabled()) {
    unset($measures['dropoffs']);
}
if (!$allTime['hours'] && !time_hours_enabled()) {
    unset($measures['hours']);
}
if (!$allTime['donations']) {
    unset($measures['donated']);
}
$name = $forOrg ? (string) $org['name'] : site_name();

if (($_GET['format'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="impact-' . ($forOrg ? 'organisation-' . $orgId . '-' : '') . gmdate('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    echo impact_csv($allTime, $recent, $forOrg, $exact);
    exit;
}

render_header($forOrg ? 'Impact: ' . $name : 'Our impact');
?>
<section class="prose wide impact-page">
    <?php if ($forOrg): ?><p class="breadcrumbs"><a href="organisation?id=<?= $orgId ?>"><?= e($name) ?></a> › Impact</p><?php endif; ?>
    <h1><?= $forOrg ? e($name) . '\'s impact' : 'Our impact' ?></h1>
    <p class="lede"><?= $forOrg
        ? 'What ' . e($name) . ' has done through ' . e(site_name()) . '. Only the people running it and the site team see this page; use it in reports to funders and partners.'
        : 'What members of ' . e($name) . ' have done together: things kept out of landfill, given to someone who needed them, and skills shared.' ?></p>

    <h2>Since the start</h2>
    <?php
    // Tiles only for what has happened; the table below lists every measure, zeros too.
    $impactIcons = ['rehomed' => '♻️', 'free' => '🎁', 'swapped' => '🔄', 'exchanges' => '🤝', 'dropoffs' => '📦',
        'hours' => '⏳', 'books' => '📚', 'found' => '🔍', 'donated' => '💜', 'members' => '👋'];
    $tiles = array_filter($measures, static fn (string $key): bool => (int) ($allTime[$key] ?? 0) > 0, ARRAY_FILTER_USE_KEY);
    ?>
    <?php if ($tiles): ?>
        <dl class="impact-tiles">
            <?php $tone = 0; foreach ($tiles as $key => [$label, $help]):
                $figure = impact_value($key, $allTime, $exact);
                $vague = str_starts_with($figure, 'Fewer than');
                if ($vague) {
                    $help = match ($key) {
                        'donated' => 'From fewer than ' . IMPACT_SMALL_NUMBER . ' donations so far, so the amount stays private.',
                        'hours' => 'From fewer than ' . IMPACT_SMALL_NUMBER . ' sessions so far, so the hours stay private.',
                        default => $help . ' Small numbers aren\'t shown exactly, so nobody can be picked out.',
                    };
                } ?>
                <div class="impact-tile impact-tone-<?= $tone++ % 3 ?>">
                    <dt><span class="impact-icon" aria-hidden="true"><?= $impactIcons[$key] ?? '✨' ?></span> <?= e($label) ?></dt>
                    <dd class="impact-figure<?= $vague ? ' is-vague' : '' ?>"><?= $vague ? 'Under ' . IMPACT_SMALL_NUMBER : e($figure) ?></dd>
                    <dd class="impact-note"><?= e($help) ?></dd>
                </div>
            <?php endforeach; ?>
        </dl>
    <?php else: ?>
        <p class="empty">Nothing to count yet. Every item rehomed and every swap will show here.</p>
    <?php endif; ?>

    <h2>In the last <?= IMPACT_RECENT_MONTHS ?> months</h2>
    <div class="table-wrap">
        <table class="list-table impact-table">
            <caption class="sr-only">Totals in the last <?= IMPACT_RECENT_MONTHS ?> months and since the start</caption>
            <thead><tr><th scope="col">Measure</th><th scope="col">Last <?= IMPACT_RECENT_MONTHS ?> months</th><th scope="col">Since the start</th><th scope="col">What it counts</th></tr></thead>
            <tbody>
                <?php foreach ($measures as $key => [$label, $help]): ?>
                    <tr><th scope="row"><?= e($label) ?></th><td><?= e(impact_value($key, $recent, $exact)) ?></td><td><?= e(impact_value($key, $allTime, $exact)) ?></td><td class="meta"><?= e($help) ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="hint">
        <?= $forOrg
            ? 'Counted from your organisation\'s own listings, loans and drop-offs.'
            : 'Counted from what the site already records; nothing extra is collected. Small numbers show as “fewer than ' . IMPACT_SMALL_NUMBER . '”, so no one can be picked out.' ?>
        Hours are rounded to the nearest hour.
    </p>
    <p class="impact-actions">
        <a class="button small ghost" href="impact?<?= $forOrg ? 'org=' . $orgId . '&amp;' : '' ?>format=csv">Download as a spreadsheet (CSV)</a>
        <button type="button" class="button small ghost" id="print-flyer" hidden>Print or save as PDF</button>
        <span class="hint">To save it as a PDF, use your browser's Print and choose “Save as PDF”.</span>
    </p>
    <?php if ($forOrg): ?>
        <p><a href="impact">See the whole community's impact</a></p>
    <?php elseif ($viewer && is_admin($viewer)): ?>
        <p class="hint">For month-by-month figures, see <a href="admin?tab=stats">Admin → Stats</a>.</p>
    <?php endif; ?>
</section>
<?php render_footer();
