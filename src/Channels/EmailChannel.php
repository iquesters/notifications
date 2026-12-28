<?php

namespace Iquesters\Notifications\Channels;

use Iquesters\Notifications\Jobs\SendNotification;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Support\Templates;

/** Email: through the app's mail account, or the organisation's own (Support\OrganisationMailer). */
final class EmailChannel implements Channel
{
    public function key(): string
    {
        return 'email';
    }

    public function label(): string
    {
        return 'Email';
    }

    public function wording(): string
    {
        return self::LONG;
    }

    public function ready(): bool
    {
        return true;
    }

    public function switchable(): bool
    {
        return true;
    }

    public function hint(): ?string
    {
        return 'Free';
    }

    public function address(array $person): ?string
    {
        return mb_strtolower(trim((string) ($person['email'] ?? ''))) ?: null;
    }

    public function noAddress(): string
    {
        return 'No email address.';
    }

    public function deliver(NotificationLog $log): void
    {
        SendNotification::deliverEmail($log, (array) Templates::effective($log->type, $this->key(), $log->organisation_id), (array) $log->variables);
    }
}
