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

/** What an admin_audit_log action means, in words ("Warned member"). */
function admin_action_label(string $action): string
{
    return match ($action) {
        'resolve_report' => 'Reviewed report',
        'dismiss_report' => 'Dismissed report',
        'approve_member' => 'Approved member',
        'discord_approve_member' => 'Approved member (has the Discord role)',
        'discord_unapprove_member' => 'Sent back for approval (Discord)',
        'discord_link_refused' => 'Refused a Discord link',
        'save_discord_settings' => 'Changed Discord verification settings',
        'save_wallet_settings' => 'Changed wallet pass settings',
        'reject_member' => 'Rejected member',
        'approve_listing' => 'Approved listing',
        'reject_listing' => 'Rejected listing',
        'site_reply' => 'Replied as the site',
        'give_badge' => 'Gave a badge',
        'take_badge' => 'Took away a badge',
        'remove_listing' => 'Removed listing',
        'approve_bundle' => 'Approved bundle',
        'approve_org' => 'Approved organisation',
        'reject_org' => 'Rejected organisation',
        'approve_org_name' => 'Approved organisation\'s new name',
        'reject_org_name' => 'Rejected organisation\'s new name',
        'hide_org' => 'Hid organisation',
        'show_org' => 'Showed organisation again',
        'delete_org' => 'Deleted organisation',
        'reject_bundle' => 'Rejected bundle',
        'remove_bundle' => 'Removed bundle',
        'post_announcement' => 'Posted announcement',
        'warn_member' => 'Warned member',
        'save_word_lists' => 'Changed the word lists',
        'save_report_notes' => 'Changed the quick notes for reports',
        'save_trusted_links' => 'Changed the trusted websites',
        'make_admin_member' => 'Made member admin',
        'remove_admin_member' => 'Removed admin rights',
        'make_moderator_member' => 'Made member moderator',
        'remove_moderator_member' => 'Removed moderator rights',
        'ban_member' => 'Suspended member',
        'unban_member' => 'Unsuspended member',
        'delete_member' => 'Deleted member',
        'reset_2fa' => 'Turned off two-factor sign-in',
        'mark_verified' => 'Marked email confirmed',
        'save_settings' => 'Changed site settings',
        'save_email_settings' => 'Changed email settings',
        'new_cron_key' => 'Made a new cron secret',
        'auto_updates_on' => 'Turned on automatic updates',
        'auto_updates_off' => 'Turned off automatic updates',
        'install_update' => 'Installed update',
        'download_backup' => 'Downloaded database backup',
        'restrict_member' => 'Restricted member (or lifted it)',
        'hide_message' => 'Hid a message',
        'unhide_message' => 'Showed a message again',
        'hide_photo' => 'Hid a photo',
        'unhide_photo' => 'Showed a photo again',
        default => ucfirst(str_replace('_', ' ', $action)),
    };
}
