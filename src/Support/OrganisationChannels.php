<?php

namespace Iquesters\Notifications\Support;

use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Notifications\Models\NotificationChannel;
use Iquesters\Notifications\Models\NotificationTemplate;

/**
 * What an organisation sends, and how (its Notifications page): a switch per channel (Email,
 * WhatsApp; Mobile notifications to come) and, for each message, which channels it goes by.
 *
 * Kept in what exists already: a message's email is its email template's "Send this message"
 * (also on the Templates page); emails as a whole are the email channel's setting "off"; WhatsApp
 * is the organisation's whatsapp channel (active: on, setting "types": the messages that go by
 * WhatsApp). New organisations: email on for every message, WhatsApp off for every message.
 */
class OrganisationChannels
{
    use Loggable;

    /** The channels shown, in order; mobile is not built yet. */
    public const CHANNELS = ['email', 'whatsapp', 'mobile'];

    /** Emails go out for this organisation (its switch; on unless switched off). */
    public static function emailOn(?int $organisationId): bool
    {
        return ! $organisationId || NotificationChannel::for($organisationId, 'email')?->setting('off') !== true;
    }

    /** WhatsApp is switched on for this organisation (off until an admin turns it on). */
    public static function whatsAppOn(?int $organisationId): bool
    {
        return $organisationId && (bool) NotificationChannel::for($organisationId, 'whatsapp')?->active;
    }

    /** @return string[] the messages this organisation sends by WhatsApp too */
    public static function whatsAppTypes(?int $organisationId): array
    {
        return $organisationId ? array_values((array) NotificationChannel::for($organisationId, 'whatsapp')?->setting('types', [])) : [];
    }

    /** The page's sections first (the rest after them, by name). */
    public const MODULE_ORDER = ['event', 'payment', 'community', 'membership'];

    /**
     * The messages an organisation's page lists: all but the app's own (e.g. a sign-in code),
     * by module (events, payments, membership, then the others), each module's in the order it
     * declared them (e.g. a booking's steps).
     */
    public static function types(): array
    {
        $types = array_filter(app(NotificationTypes::class)->declared(), fn (array $type) => ! $type['platform']);
        $rank = fn (string $module) => [array_search($module, self::MODULE_ORDER, true) === false ? 1 : 0, (int) array_search($module, self::MODULE_ORDER, true), $module];
        $position = array_flip(array_keys($types));
        uksort($types, fn ($a, $b) => [$rank($types[$a]['module']), $position[$a]] <=> [$rank($types[$b]['module']), $position[$b]]);

        return $types;
    }

    /** A message's field on the page (its type with dots: not a field id). */
    public static function fieldId(string $type): string
    {
        return 'm_'.preg_replace('/[^a-z0-9]+/', '_', $type);
    }

    /** The page's values: send_by (the channels on) and, for each message, its channels on. */
    public static function values(int $organisationId): array
    {
        Templates::ensureFor($organisationId);
        $whatsApp = self::whatsAppTypes($organisationId);
        $values = ['send_by' => array_values(array_filter([
            self::emailOn($organisationId) ? 'email' : null,
            self::whatsAppOn($organisationId) ? 'whatsapp' : null,
        ]))];
        foreach (self::types() as $key => $type) {
            $email = Templates::effective($key, 'email', $organisationId);
            $values[self::fieldId($key)] = array_values(array_filter([
                ($email['active'] ?? false) || $type['required'] ? 'email' : null,
                WhatsApp::available($key) && in_array($key, $whatsApp, true) ? 'whatsapp' : null,
            ]));
        }

        return $values;
    }

    /** Save the page: the channel switches and each message's channels. */
    public static function save(int $organisationId, array $input, ?int $userId): void
    {
        Templates::ensureFor($organisationId);
        $sendBy = array_map('strval', (array) ($input['send_by'] ?? []));
        $before = self::switchesOn($organisationId);

        $email = NotificationChannel::for($organisationId, 'email') ?? new NotificationChannel(['organisation_id' => $organisationId, 'channel' => 'email', 'active' => true, 'created_by' => $userId]);
        $email->fill(['settings' => ['off' => ! in_array('email', $sendBy, true)] + (array) $email->settings, 'updated_by' => $userId])->save();

        $whatsAppTypes = [];
        foreach (self::types() as $key => $type) {
            $on = array_map('strval', (array) ($input[self::fieldId($key)] ?? []));
            NotificationTemplate::query()->where('organisation_id', $organisationId)->where('type', $key)->where('channel', 'email')
                ->update(['active' => $type['required'] || in_array('email', $on, true), 'updated_by' => $userId]);
            if (WhatsApp::available($key) && in_array('whatsapp', $on, true)) {
                $whatsAppTypes[] = $key;
            }
        }
        $whatsApp = NotificationChannel::for($organisationId, 'whatsapp') ?? new NotificationChannel(['organisation_id' => $organisationId, 'channel' => 'whatsapp', 'created_by' => $userId]);
        $whatsApp->fill([
            'active' => in_array('whatsapp', $sendBy, true),
            'settings' => ['types' => $whatsAppTypes] + (array) $whatsApp->settings,
            'updated_by' => $userId,
        ])->save();

        // One entry for the page, with the names of the switches changed.
        $after = self::switchesOn($organisationId);
        if ($changed = [...array_diff($before, $after), ...array_diff($after, $before)]) {
            ActivityLog::record('notifications.channels_changed', $email, ['count' => count($changed), 'settings' => $changed], $organisationId, $userId);
            static::logInfo('Notification settings changed', ['organisation_id' => $organisationId, 'settings' => $changed, 'by' => $userId]);
        }
    }

    /** @return string[] the switches that are on now: "email", "whatsapp", "payment.rejected by email" */
    private static function switchesOn(int $organisationId): array
    {
        $emails = NotificationTemplate::query()->where('organisation_id', $organisationId)->where('channel', 'email')
            ->where('active', true)->whereIn('type', array_keys(self::types()))->pluck('type')->all();

        return [
            ...(self::emailOn($organisationId) ? ['email'] : []),
            ...(self::whatsAppOn($organisationId) ? ['whatsapp'] : []),
            ...array_map(fn (string $type) => "{$type} by email", $emails),
            ...array_map(fn (string $type) => "{$type} by whatsapp", self::whatsAppTypes($organisationId)),
        ];
    }
}
