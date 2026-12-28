<?php

namespace Iquesters\Notifications\Channels;

use Iquesters\Notifications\Models\NotificationLog;

/** Mobile notifications: not built yet, only shown as coming. */
final class MobileChannel implements Channel
{
    public function key(): string
    {
        return 'mobile';
    }

    public function label(): string
    {
        return 'Mobile';
    }

    public function wording(): string
    {
        return self::SHORT;
    }

    public function ready(): bool
    {
        return false;
    }

    public function switchable(): bool
    {
        return false;
    }

    public function hint(): ?string
    {
        return 'Coming soon';
    }

    public function address(array $person): ?string
    {
        return null;
    }

    public function noAddress(): string
    {
        return 'Coming soon';
    }

    public function deliver(NotificationLog $log): void
    {
        throw new \LogicException('Mobile notifications are not built yet.');
    }
}
