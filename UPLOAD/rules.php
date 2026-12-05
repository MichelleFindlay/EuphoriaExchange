<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

// Reading the house rules and safety tips ticks off that step of the first-visit checklist.
if (($reader = current_user()) && is_approved($reader)) {
    checklist_mark((int) $reader['id'], 'safety');
}
render_header('House rules');
?>
<section class="prose">
    <h1>House rules</h1>
    <p class="lede"><?= e(site_name()) ?> is for selling, swapping and giving away things in person, and for trading time and skills. These rules keep everyone safe.</p>
    <p class="hint">Prefer short, simple sentences? Read the <a href="easy-read">Easy Read guide</a>.</p>
    <ol class="rules-list">
        <?php foreach (house_rules() as $rule): ?>
            <li><?= e($rule) ?></li>
        <?php endforeach; ?>
        <li>Be honest about condition and sizing, and be kind. Everyone here is welcome.</li>
    </ol>
    <p>Listings that mention hormones, medication, needles or sharps are blocked automatically. If you need help getting care, please talk to your GP, a gender clinic or a trusted local support group.</p>

    <h2 id="safety">Meeting in person safely</h2>
    <ul>
        <?php foreach (safety_tips() as $tip): ?>
            <li><?= e($tip) ?></li>
        <?php endforeach; ?>
    </ul>

    <h2>What you can list</h2>
    <div class="cat-overview">
        <?php foreach (enabled_categories() as $slug => $c): ?>
            <div>
                <h3><a href="./?cat=<?= e(urlencode($slug)) ?>"><?= e($c['name']) ?></a></h3>
                <ul>
                    <?php foreach ($c['subs'] as $s): ?><li><?= e($s['name']) ?></li><?php endforeach; ?>
                </ul>
            </div>
        <?php endforeach; ?>
    </div>
</section>
<?php render_footer();
