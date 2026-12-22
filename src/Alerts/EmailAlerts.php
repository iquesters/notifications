<?php

namespace Iquesters\Notifications\Alerts;

use Illuminate\Support\Facades\Mail;
use Iquesters\Notifications\Support\Alerts;

/** Every alert, to the addresses in the setting alert_emails, with the app's own mail account. */
final class EmailAlerts implements AlertChannel
{
    public function name(): string
    {
        return 'email';
    }

    public function isReady(): bool
    {
        return Alerts::recipients() !== [];
    }

    public function from(): AlertPriority
    {
        return AlertPriority::P2;
    }

    public function send(Alert $alert): void
    {
        Mail::raw($alert->text(), fn ($message) => $message->to(Alerts::recipients())->subject($alert->subject()));
    }
}
