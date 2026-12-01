<?php
declare(strict_types=1);

function record_admin_action(
    int $adminId,
    string $action,
    string $targetType,
    ?int $targetId,
    string $targetLabel,
    string $note = ''
): void {
    db()->prepare(
        'INSERT INTO admin_audit_log (admin_id, action, target_type, target_id, target_label, note)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$adminId, $action, $targetType, $targetId, mb_substr($targetLabel, 0, 200), mb_substr($note, 0, 500)]);
}
