<?php

namespace Iquesters\Notifications\Tests\Fixtures;

use Iquesters\Notifications\Channels\Channel;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Support\NotificationTypes;
use Iquesters\Notifications\Support\Renderer;

/** A channel another module could add: it only has this class and one line (Channels::add()). */
class PigeonChannel implements Channel
{
    /** @var array<int, array{0: string, 1: string}> address, text */
    public array $flown = [];

    public bool $ready = true;

    public function key(): string
    {
        return 'pigeon';
    }

    public function label(): string
    {
        return 'Pigeon';
    }

    public function wording(): string
    {
        return self::SHORT;
    }

    public function ready(): bool
    {
        return $this->ready;
    }

    public function switchable(): bool
    {
        return true;
    }

    public function hint(): ?string
    {
        return null;
    }

    public function address(array $person): ?string
    {
        return $person['roof'] ?? null;
    }

    public function noAddress(): string
    {
        return 'No roof.';
    }

    public function deliver(NotificationLog $log): void
    {
        $this->flown[] = [$log->recipient, Renderer::text(app(NotificationTypes::class)->get($log->type)['short']['text'], (array) $log->variables)];
    }
}
