<?php

namespace Iquesters\Notifications\Support;

use Iquesters\Notifications\Jobs\SendNotification;
use Iquesters\Notifications\Models\NotificationLog;

/**
 * "Send again" in Sent messages: a failed message, sent once more by an admin.
 * (A failed email was already tried a few times automatically, seconds apart.)
 */
class Resender
{
    /**
     * Why it can't be sent again, in words for the admin; null: it can.
     *
     * @param  array<string, string|null>  $off  the switches asked so far, for a list of messages
     */
    public static function refusal(NotificationLog $log, array &$off = []): ?string
    {
        if ($log->status !== NotificationLog::STATUS_FAILED) {
            return 'Only a message that failed can be sent again.';
        }
        if ($log->recipient === NotificationLog::NO_ADDRESS) {
            return 'This message can\'t be sent again: the person\'s account was deleted, so their address is no longer kept.';
        }
        $type = app(NotificationTypes::class)->get($log->type);
        if ($type === null) {
            return 'This message can\'t be sent again: the app no longer has this kind of message.';
        }
        // A sign-in code isn't kept; the person presses Resend on the page.
        if (($type['secret'] ?? []) !== []) {
            return 'This message can\'t be sent again: it held a one-time code. The person asks for a new code instead.';
        }
        $key = "{$log->type}|{$log->channel}|{$log->organisation_id}";
        if (! array_key_exists($key, $off)) {
            $off[$key] = SendingRules::stopped($log);
        }

        return $off[$key] === null ? null : "This message can't be sent again now. {$off[$key]} Switch it on first.";
    }

    /** Send it now (one try) and say whether it went out. */
    public static function resend(NotificationLog $log): bool
    {
        if (self::refusal($log) !== null) {
            return false;
        }
        $log->update(['status' => NotificationLog::STATUS_QUEUED, 'error' => null]);
        $job = new SendNotification($log->id);
        // One try only: the admin is waiting on the page.
        $job->tries = (int) $log->fresh()->attempts + 1;
        $job->handle();

        return $log->fresh()->status === NotificationLog::STATUS_SENT;
    }
}
