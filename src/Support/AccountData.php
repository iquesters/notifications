<?php

namespace Iquesters\Notifications\Support;

use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Models\NotificationLogMeta;

/**
 * This module's part when someone deletes their account or merges two (foundation
 * AccountLifecycle, run by user-management):
 *   - eraser: the messages sent to them stay in Sent messages (which message, when) without
 *     anything of theirs: the address, name, values, the subject as sent (it is filled in with
 *     them) and a mail server's error (it often names the address);
 *   - mover:  their messages move to the kept account.
 */
final class AccountData
{
    public static function register(): void
    {
        if (! class_exists(AccountLifecycle::class)) {
            return;
        }
        AccountLifecycle::eraser('notifications', function (int $userId) {
            $logs = NotificationLog::query()->where('user_id', $userId);
            // Their variables (name, links…): rows of notification_log_metas.
            NotificationLogMeta::query()->whereIn('ref_parent', (clone $logs)->select('id'))->delete();
            $logs->update([
                'recipient' => NotificationLog::NO_ADDRESS,
                'recipient_name' => null,
                'subject' => null,
                'error' => null,
            ]);
        });
        AccountLifecycle::mover('notifications', function (int $from, int $to) {
            NotificationLog::query()->where('user_id', $from)->update(['user_id' => $to]);

            return [];
        });
    }
}
