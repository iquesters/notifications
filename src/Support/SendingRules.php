<?php

namespace Iquesters\Notifications\Support;

use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Models\NotificationLog;

/**
 * Whether a message may go out now, by the switches: the app's (send_enabled, whatsapp_enabled),
 * the organisation's channels and the message's own. Asked when a message is made, again just
 * before it is sent (a switch can change in between), and by "Send again" (Resender).
 */
final class SendingRules
{
    /** Why this message can't go by this channel now, as Sent messages says it; null: it can. */
    public static function off(string $type, string $channel, ?int $organisationId): ?string
    {
        $required = (bool) (app(NotificationTypes::class)->get($type)['required'] ?? false);
        // One row for a message, its email's: switched off there, it goes no other way either.
        $switchedOff = ! $required && (Templates::effective($type, 'email', $organisationId)['active'] ?? true) === false;
        $sending = (bool) ConfProvider::from(Module::NOTIFICATIONS)->send_enabled;

        if ($channel === 'whatsapp') {
            return match (true) {
                $switchedOff => 'This message is switched off.',
                ! $sending => 'Sending is turned off.',
                ! WhatsApp::ready() => 'WhatsApp is switched off or not set up on the platform.',
                ! OrganisationChannels::whatsAppOn($organisationId) => 'WhatsApp is switched off for this organisation.',
                ! WhatsApp::sends($type, $organisationId) => 'WhatsApp is switched off for this message.',
                default => null,
            };
        }

        return match (true) {
            // Nobody could sign in without it, for example.
            $required => null,
            $switchedOff => 'This message is switched off.',
            // The organisation switched emails off (its Notifications page).
            ! OrganisationChannels::emailOn($organisationId) => 'Emails are switched off for this organisation.',
            ! $sending => 'Sending is turned off.',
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
}
