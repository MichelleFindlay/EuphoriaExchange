<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * "You're leaving the site": every link to another website comes here first (see
 * route_external_links() in lib/core/layout.php). Nobody should need to leave to buy, swap,
 * pay or chat, and being asked to is a common scam, so this says so. Nothing redirects by
 * itself: the member has to choose to go on, so this can't be used to bounce people elsewhere
 * (only websites on the admins' trusted list go straight through).
 */
header('X-Robots-Tag: noindex, nofollow');

$raw = is_string($_GET['to'] ?? null) ? trim($_GET['to']) : '';
$parts = $raw !== '' && strlen($raw) <= 2000 && !preg_match('/[\x00-\x1F\x7F\s]/', $raw) ? parse_url($raw) : false;
$valid = is_array($parts) && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
    && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
if ($valid && !is_external_url($raw)) {
    // A link back into this site: no warning needed.
    redirect(ltrim((string) ($parts['path'] ?? ''), '/') . (isset($parts['query']) ? '?' . $parts['query'] : '') ?: './');
}
if ($valid && url_is_trusted($raw)) {
    // A website the admins trust (Admin → Settings → Trusted websites): straight there.
    header('Location: ' . $raw, true, 302);
    exit;
}
$host = $valid ? strtolower((string) $parts['host']) : '';
$host = preg_replace('/^www\./', '', $host) ?? $host;

render_header($valid ? 'Leaving ' . site_name() : 'Link not available');
?>
<section class="form-page leaving-page">
    <?php if (!$valid): ?>
        <h1>That link can't be opened</h1>
        <p>It isn't a complete web address, so we can't check where it goes.</p>
        <p><a class="button" href="./">Back to <?= e(site_name()) ?></a></p>
    <?php else: ?>
        <div class="admin-panel warning-panel leaving-panel">
            <svg class="leaving-icon" aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="40" height="40"><path d="M12 3 2 20h20L12 3zM12 10v4M12 17.5v.01"/></svg>
            <h1>You're leaving <?= e(site_name()) ?></h1>
            <p class="leaving-host">This link goes to <strong><?= e($host) ?></strong>, a website we don't run or check.</p>
            <p class="leaving-url"><?= e($raw) ?></p>
            <ul class="leaving-tips">
                <li><strong>Everything happens here.</strong> You never need another site or app to message, arrange a meet-up, swap or pay.</li>
                <li><strong>If someone asked you to go there</strong>, to pay a deposit, “verify” your account, or carry on chatting somewhere else, that's a common scam. Please don't, and <a href="help#staying-safe">tell us about it</a>.</li>
                <li>Never enter your <?= e(site_name()) ?> password on another website.</li>
            </ul>
            <div class="leaving-actions">
                <a class="button" href="./" data-leaving-back>Stay on <?= e(site_name()) ?></a>
                <a class="button ghost" href="<?= e($raw) ?>" rel="noopener noreferrer nofollow" data-direct>Continue to <?= e($host) ?></a>
            </div>
        </div>
    <?php endif; ?>
</section>
<?php
render_footer();
