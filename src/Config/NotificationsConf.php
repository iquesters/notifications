<?php

namespace Iquesters\Notifications\Config;

use Iquesters\Foundation\Support\BaseConf;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Support\Alerts;

/** Notification settings (app-wide; each organisation's are in notification_channels). */
class NotificationsConf extends BaseConf
{
    protected ?string $identifier = Module::NOTIFICATIONS;

    /** Off: nothing is sent (each message is logged as skipped), e.g. on a test copy of the app. */
    protected bool $send_enabled;

    /**
     * Send through a queue (needs a queue worker; failed sends are retried).
     * Off (default): each message is sent right after the page has answered, with no worker.
     */
    protected bool $use_queue;

    /** The queue the messages go through (with use_queue). */
    protected string $queue;

    /** How many times a failed message is tried (with use_queue). */
    protected int $tries;

    /** The last line of every email: who built the platform (empty: no line). */
    protected string $footer_credit_text;

    /** Where that line links to (empty: plain text). */
    protected string $footer_credit_url;

    /**
     * The app's logo already shows its name (a wordmark): the app's own emails (e.g. a
     * sign-in code) show the logo alone instead of the logo and the name. Off: both, as
     * before. An organisation's emails always show its name.
     */
    protected bool $logo_shows_name;

    /**
     * WhatsApp too, from one platform number (Meta Cloud API), for the messages each
     * organisation switches on (its Notifications page; each one costs money). Needs the
     * number's id, the access token and one approved Utility template (see Support\WhatsApp).
     * Off: email only, as before.
     */
    protected bool $whatsapp_enabled;

    /** The WhatsApp number's id (Meta: WhatsApp Manager, API setup: Phone number ID). */
    protected string $whatsapp_phone_number_id;

    /** A permanent access token of the WhatsApp Business account (a system user's). Stored encrypted. */
    protected string $whatsapp_access_token;

    /** The one template every WhatsApp message uses: its name in WhatsApp Manager. */
    protected string $whatsapp_template;

    /** The template's language code, as approved (e.g. en, en_US). */
    protected string $whatsapp_language;

    /** The Graph API version, e.g. v23.0. */
    protected string $whatsapp_graph_version;

    /**
     * Who is emailed when something breaks (an error, a stopped queue worker, a paid
     * membership that wasn't created): addresses with commas between them. Empty: nobody.
     */
    protected string $alert_emails;

    /** The same problem is emailed again only after this many minutes. */
    protected int $alert_repeat_minutes;

    /** The queue worker counts as stopped (an alert) once a small job has waited this many minutes. */
    protected int $worker_late_minutes;

    /**
     * Sent messages are deleted after this many days (notifications:prune, daily). One still
     * waiting to be sent stays. 0: kept.
     */
    protected int $message_keep_days;

    protected function prepareDefault(BaseConf $default_values)
    {
        $default_values->send_enabled = true;
        $default_values->use_queue = false;
        $default_values->queue = 'default';
        $default_values->tries = 3;
        $default_values->footer_credit_text = 'Platform developed by Iquesters Solutions LLP';
        $default_values->footer_credit_url = 'https://iquesters.com';
        $default_values->logo_shows_name = false;
        // Off: email only, as before.
        $default_values->whatsapp_enabled = false;
        $default_values->whatsapp_phone_number_id = '';
        $default_values->whatsapp_access_token = '';
        $default_values->whatsapp_template = 'notification_update';
        $default_values->whatsapp_language = 'en';
        $default_values->whatsapp_graph_version = 'v23.0';
        $default_values->alert_emails = '';
        $default_values->alert_repeat_minutes = 60;
        $default_values->worker_late_minutes = 15;
        $default_values->message_keep_days = 180;
    }

    protected function rules(): array
    {
        return [
            'send_enabled' => 'boolean',
            'use_queue' => 'boolean',
            'queue' => 'string|max:64',
            'tries' => 'integer|between:1,10',
            'footer_credit_text' => 'nullable|string|max:200',
            'footer_credit_url' => 'nullable|url|max:255',
            'logo_shows_name' => 'boolean',
            'whatsapp_enabled' => 'boolean',
            'whatsapp_phone_number_id' => 'nullable|string|max:64',
            'whatsapp_access_token' => 'nullable|string|max:1000',
            'whatsapp_template' => 'nullable|string|max:512',
            'whatsapp_language' => 'string|max:16',
            'whatsapp_graph_version' => 'string|max:16',
            'alert_emails' => ['nullable', 'string', 'max:1000', Alerts::rule()],
            'alert_repeat_minutes' => 'integer|between:5,1440',
            'worker_late_minutes' => 'integer|between:5,1440',
            'message_keep_days' => 'integer|min:0|max:36500',
        ];
    }
}
