<?php

namespace Iquesters\Notifications\Support;

use Iquesters\Notifications\Channels\Channel;

/** The ways messages go out, in the order they are shown and sent (see Channels\Channel to add one). */
final class Channels
{
    /** @var array<string, Channel> by key */
    private array $channels = [];

    /** One with the same key replaces it. */
    public static function add(Channel $channel): void
    {
        app(self::class)->channels[$channel->key()] = $channel;
    }

    /** @return array<string, Channel> by key */
    public static function all(): array
    {
        return app(self::class)->channels;
    }

    public static function get(string $key): ?Channel
    {
        return self::all()[$key] ?? null;
    }

    /** @return array<string, Channel> those an organisation can switch on and off */
    public static function switchable(): array
    {
        return array_filter(self::all(), fn (Channel $channel) => $channel->switchable());
    }

    /** @return string[] the keys of those with a wording of their own, shown on the Templates page */
    public static function withTemplates(): array
    {
        return array_keys(array_filter(self::all(), fn (Channel $channel) => $channel->wording() === Channel::LONG));
    }

    /**
     * Whether a message has the words for a channel: a subject and a body, or its one line.
     *
     * @param  array<string, mixed>  $type  see NotificationTypes
     */
    public static function carries(Channel $channel, array $type): bool
    {
        return $channel->wording() === Channel::LONG
            ? isset($type['defaults'][$channel->key()])
            : trim((string) ($type['short']['text'] ?? '')) !== '';
    }

    /**
     * Whether this person gets it by this channel: by all, unless the module names some ("channels",
     * e.g. an organiser who sends a message by WhatsApp only).
     *
     * @param  array{channels?: string[]}  $person
     */
    public static function wants(array $person, Channel $channel): bool
    {
        return ! isset($person['channels']) || in_array($channel->key(), $person['channels'], true);
    }

    /** A channel's name on the screens, also of one that is gone. */
    public static function label(string $key): string
    {
        return self::get($key)?->label() ?? ucfirst($key);
    }
}
