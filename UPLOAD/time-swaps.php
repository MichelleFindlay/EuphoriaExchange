<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Time-swap hours: a member's own balance of time given and received through skills listings,
 * and each session noted (see lib/community/timeswap_lib.php). Only they see this page.
 */
$user = require_login();
$me = (int) $user['id'];
if (!time_hours_enabled()) {
    http_response_code(404);
    render_header('Not available');
    echo '<div class="empty"><h1>Time-swap hours aren\'t available</h1><p>This part of the site is switched off. <a href="./">Back to browsing</a>.</p></div>';
    render_footer();
    exit;
}
$balance = time_balance($me);
$entries = member_time_hours($me);

render_header('Time-swap hours');
?>
<section class="prose wide time-swaps-page">
    <h1>Time-swap hours</h1>
    <p class="lede">A private note of the time you've shared and been given through skills listings. Only you see your balance, and only the two people in each session see it. Nobody is ranked.</p>
    <?php if (!$entries): ?>
        <div class="empty">
            <p>Nothing noted yet. After a lesson, a haircut or any other time-swap, either of you can note how long it took from your conversation, under <strong>Time shared</strong>.</p>
            <p><a class="button ghost" href="./?cat=skills">Browse skills and services</a></p>
        </div>
    <?php else: ?>
        <p class="time-balance" aria-label="Your balance"><span><strong><?= e(time_hours_label($balance['gave'])) ?></strong> given</span>
            <span><strong><?= e(time_hours_label($balance['received'])) ?></strong> received</span></p>
        <p class="hint">It doesn't need to balance. Giving more than you get, or the other way round, is fine.</p>
        <div class="table-wrap">
            <table class="list-table">
                <caption class="sr-only">Sessions noted</caption>
                <thead><tr><th>When</th><th>What</th><th>Who</th><th>Time</th><th><span class="sr-only">Remove</span></th></tr></thead>
                <tbody>
                    <?php foreach ($entries as $t): $gave = (int) $t['giver_id'] === $me; $otherId = $gave ? (int) $t['receiver_id'] : (int) $t['giver_id']; ?>
                        <tr>
                            <td><?= e((new DateTimeImmutable((string) $t['session_on']))->format('j M Y')) ?></td>
                            <td><a href="messages?listing=<?= (int) $t['listing_id'] ?>&amp;with=<?= $otherId ?>#time-hours"><?= e($t['title']) ?></a></td>
                            <td><?= $gave ? 'You helped ' . e($t['receiver_name']) : e($t['giver_name']) . ' helped you' ?></td>
                            <td><?= e(time_hours_label((int) $t['minutes'])) ?></td>
                            <td>
                                <form method="post" action="time-hours-action" class="inline" data-confirm="Remove this note? It stops counting for both of you.">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="entry_id" value="<?= (int) $t['id'] ?>">
                                    <input type="hidden" name="return" value="time-swaps">
                                    <button class="button small ghost" name="action" value="remove">Remove<span class="sr-only"> this note</span></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php render_footer();
