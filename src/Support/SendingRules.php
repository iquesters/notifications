<?php

namespace Iquesters\Notifications\Support;

use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Notifications\Channels\Channel;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Models\NotificationLog;

/**
 * Whether a message may go out now, by the switches: the app's (send_enabled, whatsapp_enabled),
 * the organisation's channels and the message's own for this channel. Asked when a message is made,
 * again just before it is sent (a switch can change in between), and by "Send again" (Resender).
 */
final class SendingRules
{
    /** Why this message can't go by this channel now, as Sent messages says it; null: it can. */
    public static function off(string $type, string $channel, ?int $organisationId): ?string
    {
        $by = Channels::get($channel);
        if (! $by) {
            return 'No template.';
        }
        $long = $by->wording() === Channel::LONG;
        if ($long && (app(NotificationTypes::class)->get($type)['required'] ?? false)) {
            // Nobody could sign in without it, for example.
            return null;
        }
        $name = $by->label();

        return match (true) {
            ! OrganisationChannels::messageOn($type, $by, $organisationId) => $long ? 'This message is switched off.' : "{$name} is switched off for this message.",
            // The organisation switched the channel off (its Notifications page).
            ! OrganisationChannels::channelOn($by, $organisationId) => $long ? "{$name}s are switched off for this organisation." : "{$name} is switched off for this organisation.",
            ! ConfProvider::from(Module::NOTIFICATIONS)->send_enabled => 'Sending is turned off.',
            ! $by->ready() => "{$name} is switched off or not set up on the platform.",
            default => null,
        };
    }

    /** The same for a message that is logged already; also when its address is gone. */
    public static function stopped(NotificationLog $log): ?string
    {
        return $log->recipient === NotificationLog::NO_ADDRESS
            ? 'The address is no longer kept (the account was deleted).'
            : self::off($log->type, $log->channel, $log->organisation_id ? (int) $log->organisation_id : null);
    }

    /**
     * A message to everyone while there is no queue: nothing of it is saved or sent (else it would
     * go out weeks later, on the day the queue starts), and its switches can't be used.
     *
     * @param  array<string, mixed>|null  $type  see NotificationTypes
     */
    public static function waitsForQueue(?array $type): bool
    {
        return ($type['everyone'] ?? false) && ! ConfProvider::from(Module::NOTIFICATIONS)->use_queue;
    }
}
