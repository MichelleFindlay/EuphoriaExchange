<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
if (!can_view_meetups()) {
    require_login('Events & places are only available to members. Please log in or join.');
}
require_member_if_locked();

$meetups = current_meetups();
$events = array_filter($meetups, fn ($m) => $m['kind'] === 'event');
$places = array_filter($meetups, fn ($m) => $m['kind'] === 'place');
$user = current_user();

/** One event/place card. */
$card = function (array $m) use ($user): void {
    $count = (int) $m['listing_count'];
    $next = $m['kind'] === 'event' ? meetup_next($m) : null;
    $eventDate = $next?->format('Y-m-d');
    $occurrence = $eventDate !== null ? meetup_occurrence($m, $eventDate) : null;
    $going = $occurrence && $user && is_approved($user)
        ? meetup_rsvp_is_going((int) $m['id'], $eventDate, (int) $user['id'])
        : false;
    $attendees = $occurrence && is_admin($user)
        ? meetup_rsvp_attendees((int) $m['id'], $eventDate)
        : [];
    ?>
    <article class="meetup" id="event-<?= (int) $m['id'] ?>">
        <?php if ($m['kind'] === 'event'): ?>
            <div class="meetup-date" aria-hidden="true">
                <?php if ($next): ?>
                    <span class="day"><?= e($next->format('j')) ?></span>
                    <span class="month"><?= e($next->format('M')) ?></span>
                <?php else: ?>
                    <span class="month">Date<br>TBC</span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="meetup-body">
            <h3><?= e($m['name']) ?></h3>
            <?php if ($m['kind'] === 'event'): ?>
                <p class="meetup-when"><?php if ($m['repeat_rule'] !== 'none'): ?><span class="tag">Repeats</span> <?php endif; ?><?= e(meetup_when($m)) ?></p>
            <?php endif; ?>
            <p class="meetup-where"><?= e($m['location']) ?></p>
            <?php if ($m['description'] !== ''): ?>
                <div class="meetup-desc"><?= nl2br(e($m['description'])) ?></div>
            <?php endif; ?>
            <div class="meetup-actions">
                <a href="./?meetup=<?= (int) $m['id'] ?>"><?= $count ?> <?= $count === 1 ? 'item' : 'items' ?> coming</a>
                <?php if ($user): ?>
                    · <a href="listing-form?meetup=<?= (int) $m['id'] ?>">Bring something</a>
                <?php endif; ?>
                · <a href="meetup-flyer?id=<?= (int) $m['id'] ?>">Print a flyer</a>
                <?php if ($occurrence): ?>
                    · <a href="meetup-calendar?id=<?= (int) $m['id'] ?>&amp;date=<?= e($eventDate) ?>">Add to calendar</a>
                    <?php if ($user && is_approved($user)): ?>
                        <form method="post" action="meetup-rsvp" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="meetup_id" value="<?= (int) $m['id'] ?>">
                            <input type="hidden" name="event_date" value="<?= e($eventDate) ?>">
                            <button class="button small <?= $going ? 'ghost' : '' ?>" name="action" value="<?= $going ? 'cancel' : 'going' ?>">
                                <?= $going ? 'Cancel RSVP' : "I'm going" ?>
                            </button>
                        </form>
                    <?php elseif (!$user): ?>
                        · <a href="login?next=meetups">Log in to RSVP</a>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if (is_admin($user) && $occurrence): ?>
                    <details class="meetup-rsvp-admin">
                        <summary><?= count($attendees) ?> going · view attendees</summary>
                        <?php if ($attendees): ?>
                            <ul><?php foreach ($attendees as $attendee): ?><li><?= e($attendee['display_name']) ?> (@<?= e($attendee['username']) ?>)</li><?php endforeach; ?></ul>
                        <?php else: ?>
                            <p class="meta">No RSVPs yet.</p>
                        <?php endif; ?>
                    </details>
                <?php endif; ?>
            </div>
        </div>
    </article>
    <?php
};

render_header('Events & places');
?>
<section class="prose wide">
    <h1>Events &amp; places</h1>
    <p class="lede">Swap events and regular spots where members meet to sell, swap and hand things over. When you list something, tick the ones you can bring it to.</p>

    <h2>Swap events</h2>
    <?php if (!$events): ?>
        <p class="empty">No events coming up right now. Check back soon.</p>
    <?php else: ?>
        <div class="meetup-list">
            <?php foreach ($events as $m) { $card($m); } ?>
        </div>
    <?php endif; ?>

    <?php if ($places): ?>
        <h2>Regular places</h2>
        <div class="meetup-list">
            <?php foreach ($places as $m) { $card($m); } ?>
        </div>
    <?php endif; ?>

    <p class="safety-note">Meeting somewhere else? That's fine too. Pick somewhere public and see the <a href="rules#safety">safety tips</a>.</p>
</section>
<?php render_footer();
