<?php

namespace Iquesters\Notifications\Support;

use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Notifications\Channels\Channel;
use Iquesters\Notifications\Models\NotificationChannel;
use Iquesters\Notifications\Models\NotificationTemplate;

/**
 * What an organisation sends, and how (its Notifications page): a switch for each channel
 * (Support\Channels) and, for each message, one for each channel it goes by.
 *
 * Kept in what exists already. A channel as a whole: the organisation's row of notification_channels
 * (email: its setting "off"; the others: active). A message's switch: its row of
 * notification_templates for that channel (active); for a channel without a wording of its own the
 * row is only the switch. No row yet: the message's declaration says whether it is on.
 */
class OrganisationChannels
{
    use Loggable;

    /** Whether the organisation uses this channel at all. */
    public static function channelOn(Channel $channel, ?int $organisationId): bool
    {
        $row = $organisationId ? NotificationChannel::for($organisationId, $channel->key()) : null;

        return $channel->wording() === Channel::LONG ? $row?->setting('off') !== true : (bool) $row?->active;
    }

    /** Whether the organisation sends this message by this channel (its own switch only). */
    public static function messageOn(string $type, Channel $channel, ?int $organisationId): bool
    {
        if ($channel->wording() === Channel::LONG) {
            return Templates::effective($type, $channel->key(), $organisationId)['active'] ?? true;
        }
        $declared = app(NotificationTypes::class)->get($type);

        return $declared && Channels::carries($channel, $declared)
            && (NotificationTemplate::query()->where('organisation_id', $organisationId)->where('type', $type)->where('channel', $channel->key())->value('active')
                ?? Templates::startsOn($type, $channel->key()));
    }

    /** Whether this message goes out by this channel: set up, and both switches on. */
    public static function sends(string $type, Channel $channel, ?int $organisationId): bool
    {
        return $organisationId && $channel->ready() && self::channelOn($channel, $organisationId) && self::messageOn($type, $channel, $organisationId);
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
        $channels = Channels::switchable();
        $rows = self::rows($organisationId);
        $values = ['send_by' => array_keys(array_filter($channels, fn (Channel $channel) => self::channelOn($channel, $organisationId)))];
        foreach (self::types() as $key => $type) {
            $values[self::fieldId($key)] = SendingRules::waitsForQueue($type) ? [] : array_keys(array_filter($channels, fn (Channel $channel) => Channels::carries($channel, $type)
                && ($channel->wording() === Channel::LONG
                    ? $type['required'] || self::messageOn($key, $channel, $organisationId)
                    : $rows["{$key}|{$channel->key()}"] ?? Templates::startsOn($key, $channel->key()))));
        }

        return $values;
    }

    /** Save the page: the channel switches and each message's channels. */
    public static function save(int $organisationId, array $input, ?int $userId): void
    {
        Templates::ensureFor($organisationId);
        $sendBy = array_map('strval', (array) ($input['send_by'] ?? []));
        $before = self::switchesOn($organisationId);
        $channels = Channels::switchable();
        $first = null;
        foreach ($channels as $key => $channel) {
            $row = NotificationChannel::for($organisationId, $key) ?? new NotificationChannel(['organisation_id' => $organisationId, 'channel' => $key, 'active' => true, 'created_by' => $userId]);
            $on = in_array($key, $sendBy, true);
            $row->fill($channel->wording() === Channel::LONG
                ? ['settings' => ['off' => ! $on] + (array) $row->settings]
                // "types": where WhatsApp's messages were kept before 28 Dec 2026.
                : ['active' => $on, 'settings' => array_diff_key((array) $row->settings, ['types' => true])]);
            $row->fill(['updated_by' => $userId])->save();
            $first ??= $row;
        }

        $rows = self::rows($organisationId);
        foreach (self::types() as $type => $declared) {
            if (SendingRules::waitsForQueue($declared)) {
                continue;
            }
            $on = array_map('strval', (array) ($input[self::fieldId($type)] ?? []));
            foreach ($channels as $key => $channel) {
                if (! Channels::carries($channel, $declared)) {
                    continue;
                }
                $active = in_array($key, $on, true) || ($declared['required'] && $channel->wording() === Channel::LONG);
                if (isset($rows["{$type}|{$key}"])) {
                    NotificationTemplate::query()->where('organisation_id', $organisationId)->where('type', $type)->where('channel', $key)
                        ->update(['active' => $active, 'updated_by' => $userId]);
                } else {
                    NotificationTemplate::create(['organisation_id' => $organisationId, 'type' => $type, 'channel' => $key, 'body' => '', 'active' => $active, 'created_by' => $userId, 'updated_by' => $userId]);
                }
            }
        }

        // One entry for the page, with the names of the switches changed.
        $after = self::switchesOn($organisationId);
        if ($changed = [...array_diff($before, $after), ...array_diff($after, $before)]) {
            ActivityLog::record('notifications.channels_changed', $first, ['count' => count($changed), 'settings' => $changed], $organisationId, $userId);
            static::logInfo('Notification settings changed', ['organisation_id' => $organisationId, 'settings' => $changed, 'by' => $userId]);
        }
    }

    /** @return string[] the switches that are on now: "email", "whatsapp", "payment.rejected by email" */
    private static function switchesOn(int $organisationId): array
    {
        $channels = Channels::switchable();
        $rows = self::rows($organisationId);
        $on = array_keys(array_filter($channels, fn (Channel $channel) => self::channelOn($channel, $organisationId)));
        foreach ($channels as $key => $channel) {
            foreach (self::types() as $type => $declared) {
                if (Channels::carries($channel, $declared) && ($rows["{$type}|{$key}"] ?? Templates::startsOn($type, $key))) {
                    $on[] = "{$type} by {$key}";
                }
            }
        }

        return $on;
    }

    /** @return array<string, bool> the organisation's own switches: "payment.rejected|email" => on */
    private static function rows(int $organisationId): array
    {
        return NotificationTemplate::query()->where('organisation_id', $organisationId)->get(['type', 'channel', 'active'])
            ->mapWithKeys(fn (NotificationTemplate $row) => ["{$row->type}|{$row->channel}" => $row->active])->all();
    }
}
