<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Bundle actions: the seller marks it sold (every item still available is marked sold too)
 * or removes it (the items stay listed); admins can remove any bundle.
 */
$user = require_login();
if (!is_post()) {
    redirect('my-listings');
}
verify_csrf();

$bundle = find_bundle((int) ($_POST['id'] ?? 0));
$action = input($_POST, 'action', 20);
$isOwner = $bundle && (int) $bundle['owner_id'] === (int) $user['id'];
// admin_remove is for admins only, even on your own bundle: it's recorded in the admin log.
$allowed = $action === 'admin_remove' ? is_admin($user) : $isOwner;
if (!$bundle || $bundle['status'] === 'removed' || !$allowed) {
    flash('error', 'Bundle not found.');
    redirect('my-listings');
}
$bundleId = (int) $bundle['id'];

switch ($action) {
    case 'done':
        if ($bundle['status'] !== 'active') {
            redirect('bundle?id=' . $bundleId);
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE listings l JOIN bundle_listings bl ON bl.listing_id = l.id
                           SET l.status = 'done', l.reserved = 0, l.updated_at = CURRENT_TIMESTAMP
                           WHERE bl.bundle_id = ? AND l.user_id = ? AND l.status = 'active'")
                ->execute([$bundleId, (int) $user['id']]);
            $pdo->prepare("UPDATE bundles SET status = 'done', updated_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ?")
                ->execute([$bundleId, (int) $user['id']]);
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
        flash('success', 'Marked as sold, along with every item in it. Congratulations!');
        redirect('bundle?id=' . $bundleId);

    case 'remove':
    case 'admin_remove':
        db()->prepare("UPDATE bundles SET status = 'removed', updated_at = UTC_TIMESTAMP() WHERE id = ?")->execute([$bundleId]);
        if ($action === 'admin_remove') {
            record_admin_action((int) $user['id'], 'remove_bundle', 'bundle', $bundleId, $bundle['title']);
            flash('success', 'Bundle removed. The items are still listed.');
            redirect('member?id=' . (int) $bundle['owner_id']);
        }
        flash('success', 'Bundle removed. Your items are still listed on their own.');
        redirect('my-listings');

    default:
        redirect('bundle?id=' . $bundleId);
}
