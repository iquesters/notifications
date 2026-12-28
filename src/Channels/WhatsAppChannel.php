<?php

namespace Iquesters\Notifications\Channels;

use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Support\WhatsApp;

/** WhatsApp: from the platform's one number, with its one template (Support\WhatsApp). */
final class WhatsAppChannel implements Channel
{
    public function key(): string
    {
        return 'whatsapp';
    }

    public function label(): string
    {
        return 'WhatsApp';
    }

    public function wording(): string
    {
        return self::SHORT;
    }

    public function ready(): bool
    {
        return WhatsApp::ready();
    }

    public function switchable(): bool
    {
        return true;
    }

    public function hint(): ?string
    {
        return $this->ready() ? 'Free for now, charged later' : 'Free for now, charged later. Starts once set up on the platform';
    }

    public function address(array $person): ?string
    {
        return WhatsApp::number($person['phone'] ?? null) ?: null;
    }

    public function noAddress(): string
    {
        return 'No WhatsApp number.';
    }

    public function deliver(NotificationLog $log): void
    {
        WhatsApp::deliver($log, (array) $log->variables);
    }
}
