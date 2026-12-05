<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * The demo: start it (log in as an example member on the real site, using separate example
 * data) or exit it. See lib/demo/demo_lib.php for how it stays separate from real data.
 */

// Leaving the demo: forget everything and return to the real site.
if (is_post() && input($_POST, 'action', 10) === 'exit') {
    verify_csrf();
    $_SESSION = [];
    session_regenerate_id(true);
    flash('info', 'You\'ve left the demo. Nothing you did there was saved.');
    redirect('./');
}

if (!demo_active() && setting('demo_enabled') !== '1') {
    flash('info', 'The demo is currently turned off.');
    redirect('./');
}

// Starting: switch this browser session into demo mode, then log in on the next page
// (this page's database connection is still the real one, so it isn't used for the demo).
if (is_post() && input($_POST, 'action', 10) === 'start') {
    verify_csrf();
    $_SESSION = ['demo' => true];
    session_regenerate_id(true);
    redirect('demo?go=1');
}

// Now in demo mode: log in as the example member and go to the home page.
if (demo_active() && isset($_GET['go'])) {
    $stmt = db()->prepare("SELECT id FROM users WHERE username = 'alex_demo'");
    $stmt->execute();
    $demoUser = (int) $stmt->fetchColumn();
    if ($demoUser) {
        $_SESSION['user_id'] = $demoUser;
        $_SESSION['user_is_demo'] = true; // see current_user(): never valid outside demo mode
        $_SESSION['session_version'] = 0;   // demo accounts are never signed out by version
        flash('success', 'Welcome to the demo! You\'re browsing as Alex, an example member. Look around anything you like.');
    }
    redirect('./');
}

render_header('Demo');
?>
<section class="auth-box demo-intro">
    <?php if (demo_active()): ?>
        <h1>You're in the demo</h1>
        <p>Everything you see is example data. Nothing you do here is saved, and no real members or listings appear.</p>
        <form method="post" action="demo">
            <?= csrf_field() ?>
            <button class="button" name="action" value="exit">Exit demo</button>
        </form>
    <?php else: ?>
        <h1>Try <?= e(site_name()) ?></h1>
        <p class="lede">Look around the whole site as an example member, Alex: browse listings in every category, see a profile, favourites, messages with an offer and a meet-up plan, wanted posts and account settings.</p>
        <ul>
            <li>Everything is made up. No real members, listings or messages appear.</li>
            <li>It's look-only: buttons that would change something just explain that it's a demo.</li>
            <li>When you exit, everything goes back to how it was.</li>
        </ul>
        <?php if (current_user()): ?>
            <p class="hint">Starting the demo logs you out of your own account. You can log back in afterwards.</p>
        <?php endif; ?>
        <form method="post" action="demo">
            <?= csrf_field() ?>
            <button class="button" name="action" value="start">Start the demo</button>
        </form>
    <?php endif; ?>
</section>
<?php render_footer();
