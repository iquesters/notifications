<?php

namespace Iquesters\Notifications\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Notifications\Channels\Channel;

/** The module's form schemas (rebuilt by notifications:seed). */
class NotificationForms
{
    /** A template's wording ({uid} = the template). */
    public const TEMPLATE = 'notification-template';

    /** "Send me a test" ({uid} = the template). */
    public const TEST = 'notification-template-test';

    /** "Use the default wording again" ({uid} = the template). */
    public const RESET = 'notification-template-reset';

    /** An organisation's email settings: from name, reply-to ({uid} = the organisation). */
    public const EMAIL_SETTINGS = 'notification-email-settings';

    /** "Send me a test email" through the organisation's settings ({uid} = the organisation). */
    public const EMAIL_TEST = 'notification-email-test';

    /** "Send again" for a failed message ({uid} = the sent-message log). */
    public const RESEND = 'notification-log-resend';

    /** What an organisation sends, and how: Email / WhatsApp / Mobile per message ({uid} = the organisation). */
    public const CHANNELS = 'notification-channels';

    public static function syncAll(): void
    {
        self::upsert(self::TEMPLATE, 'Notification template', self::template());
        self::upsert(self::TEST, 'Send a test notification', self::button('/notifications/templates/{uid}/test', 'Send me a test', 'Sending'));
        self::upsert(self::RESET, 'Reset a notification template', self::button('/notifications/templates/{uid}/reset', 'Use the default wording again', 'Resetting'));
        self::upsert(self::EMAIL_SETTINGS, 'Email settings', self::emailSettings());
        self::upsert(self::RESEND, 'Send a failed message again', self::button('/notifications/logs/{uid}/resend', 'Send again', 'Sending'));
        self::upsert(self::EMAIL_TEST, 'Send a test email', self::button('/notifications/settings/{uid}/test', 'Send me a test email', 'Sending'));
        self::upsert(self::CHANNELS, 'What is sent, and how', self::channels());
    }

    /** The channels form again when the installed modules' messages changed (no seed needed). */
    public static function syncChannels(): void
    {
        $schema = json_encode(self::channels(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (Schema::hasTable('form_schemas') && DB::table('form_schemas')->where('slug', self::CHANNELS)->value('schema') !== $schema) {
            self::upsert(self::CHANNELS, 'What is sent, and how', self::channels());
        }
    }

    /**
     * An organisation's Notifications switches: the channels (Support\Channels), then every message
     * of the installed modules, grouped by module, each with its channels as switches. A channel
     * without the words for a message is greyed out; "Recommended" where its module recommends it.
     */
    public static function channels(): array
    {
        $channels = Channels::all();
        $fields = [
            ['id' => 'channels', 'type' => 'section', 'label' => 'How your messages go out', 'description' => 'Switch a channel off and none of your messages go by it. Email is free. WhatsApp is free for now; later each WhatsApp message will use notification credits. Mobile notifications are coming soon.'],
            ['id' => 'send_by', 'label' => 'Send by', 'type' => 'checkbox', 'size' => 12, 'layout' => 'row', 'inline' => true, 'switches' => true,
                'helperText' => 'Off: none of your messages go by that channel.', 'options' => array_values(array_map(fn (Channel $channel) => array_filter([
                    'value' => $channel->key(), 'label' => $channel->label(), 'hint' => $channel->hint(), 'disabled' => ! $channel->switchable(),
                ]), $channels))],
        ];
        $modules = ['event' => 'Events', 'payment' => 'Payments', 'community' => 'Membership', 'membership' => 'Membership', 'user' => 'Account'];
        $byModule = [];
        foreach (OrganisationChannels::types() as $key => $type) {
            $byModule[$type['module']][$key] = $type;
        }
        foreach ($byModule as $module => $types) {
            $fields[] = ['id' => 'module_'.preg_replace('/[^a-z0-9]+/', '_', $module), 'type' => 'section', 'label' => $modules[$module] ?? ucfirst($module),
                'description' => 'Which channels each message goes by. We mark the ones we recommend.'];
            foreach ($types as $key => $type) {
                $fields[] = [
                    'id' => OrganisationChannels::fieldId($key),
                    'label' => $type['label'],
                    'type' => 'checkbox',
                    'size' => 12,
                    'layout' => 'row',
                    'inline' => true,
                    'switches' => true,
                    'helperText' => $type['description'],
                    'options' => array_values(array_map(fn (Channel $channel) => self::messageSwitch($channel, $type), $channels)),
                ];
            }
        }

        return [
            'endpoint' => '/notifications/settings/{uid}/channels',
            'method' => 'PUT',
            'submitButtonLabel' => 'Save',
            'allowEdit' => true,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false], 'view' => ['allowDelete' => false]],
            'fields' => $fields,
        ];
    }

    /** One channel's switch of a message. */
    private static function messageSwitch(Channel $channel, array $type): array
    {
        $long = $channel->wording() === Channel::LONG;
        $carried = Channels::carries($channel, $type);
        // Why it can't be switched, beside it.
        $hint = match (true) {
            SendingRules::waitsForQueue($type) => 'Coming soon',
            ! $channel->switchable() => $channel->hint(),
            $long && $type['required'] => 'Always sent',
            ! $long && ! $carried => 'Email only',
            default => null,
        };

        return array_filter([
            'value' => $channel->key(),
            'label' => $channel->label(),
            'hint' => $hint,
            'disabled' => $hint !== null || ! $carried,
            'badge' => $hint === null && $carried && in_array($channel->key(), $type['recommended'], true) ? 'Recommended' : null,
        ]);
    }

    public static function template(): array
    {
        return [
            'endpoint' => '/notifications/templates/{uid}',
            'method' => 'PUT',
            'submitButtonLabel' => 'Save wording',
            'allowEdit' => true,
            'modes' => ['edit' => ['allowCancel' => true, 'allowDelete' => false], 'view' => ['allowDelete' => false]],
            'fields' => [
                ['id' => 'active', 'label' => 'Send this message', 'type' => 'checkbox', 'helperText' => 'Off: the email of this message isn\'t sent (it shows as skipped in Sent messages).', 'showWhen' => ['field' => 'switchable', 'equals' => '1']],
                // In its place for a message to everyone, until there is a queue: greyed out.
                ['id' => 'waits', 'label' => 'Send this message', 'type' => 'checkbox', 'options' => [['value' => 'soon', 'label' => 'Coming soon', 'disabled' => true]], 'showWhen' => ['field' => 'switchable', 'equals' => '0']],
                ['id' => 'subject', 'label' => 'Subject', 'type' => 'text', 'required' => true, 'maxLength' => 255, 'helperText' => 'Placeholders such as {{name}} are filled in for each person.'],
                ['id' => 'body', 'label' => 'Message', 'type' => 'textarea', 'required' => true, 'rows' => 12, 'helperText' => 'Plain text with placeholders ({{name}}). **bold**, lists (- item) and links ([Pay now]({{pay_url}})) work. The placeholders this message has are listed in the preview.'],
            ],
        ];
    }

    public static function button(string $endpoint, string $label, string $busy): array
    {
        return [
            'endpoint' => $endpoint,
            'method' => 'POST',
            'submitButtonLabel' => $label,
            'submittingLabel' => $busy,
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [],
        ];
    }

    public static function emailSettings(): array
    {
        return [
            'endpoint' => '/notifications/settings/{uid}',
            'method' => 'PUT',
            'submitButtonLabel' => 'Save email settings',
            'allowEdit' => true,
            'modes' => ['edit' => ['allowCancel' => true, 'allowDelete' => false], 'view' => ['allowDelete' => false]],
            'fields' => [
                ['id' => 'sender', 'type' => 'section', 'label' => 'Who the emails come from', 'description' => 'The name people see, and where their replies go.'],
                ['id' => 'from_name', 'label' => 'Sender name', 'type' => 'text', 'maxLength' => 100, 'placeholder' => 'The organisation\'s name', 'helperText' => 'Shown as the sender, e.g. "TTV Alumni Association". Empty: the organisation\'s name.'],
                ['id' => 'reply_to', 'label' => 'Replies go to', 'type' => 'email', 'maxLength' => 255, 'placeholder' => 'e.g. office@example.org', 'helperText' => 'The address people reach when they press Reply. Empty: the sending address.'],

                ['id' => 'account', 'type' => 'section', 'label' => 'Which email account sends them', 'description' => 'The app\'s own account works out of the box. With your own, emails come from your address (your domain needs SPF / DKIM for your mail server, or they may land in Spam).'],
                ['id' => 'send_via', 'label' => 'Send emails through', 'type' => 'radio', 'required' => true, 'default' => 'app', 'inline' => false, 'options' => [
                    ['value' => 'app', 'label' => 'The app\'s email account'],
                    ['value' => 'own', 'label' => 'Our own email account'],
                ]],
                ['id' => 'from_address', 'label' => 'From address', 'type' => 'email', 'required' => true, 'maxLength' => 255, 'placeholder' => 'e.g. office@example.org', 'helperText' => 'The address the emails come from (usually the account\'s own address).', 'showWhen' => ['field' => 'send_via', 'equals' => 'own']],
                ['id' => 'smtp_host', 'label' => 'Outgoing server (SMTP)', 'type' => 'text', 'required' => true, 'maxLength' => 255, 'placeholder' => 'e.g. smtp.gmail.com', 'showWhen' => ['field' => 'send_via', 'equals' => 'own']],
                ['id' => 'smtp_port', 'label' => 'Port', 'type' => 'number', 'required' => true, 'min' => 1, 'max' => 65535, 'default' => 587, 'placeholder' => 'e.g. 587', 'showWhen' => ['field' => 'send_via', 'equals' => 'own']],
                ['id' => 'smtp_encryption', 'label' => 'Security', 'type' => 'select', 'required' => true, 'default' => 'tls', 'options' => [
                    ['value' => 'tls', 'label' => 'TLS / STARTTLS (port 587)'],
                    ['value' => 'ssl', 'label' => 'SSL (port 465)'],
                    ['value' => 'none', 'label' => 'None'],
                ], 'showWhen' => ['field' => 'send_via', 'equals' => 'own']],
                ['id' => 'smtp_username', 'label' => 'Username', 'type' => 'text', 'required' => true, 'maxLength' => 255, 'placeholder' => 'e.g. office@example.org', 'showWhen' => ['field' => 'send_via', 'equals' => 'own']],
                ['id' => 'smtp_password', 'label' => 'Password', 'type' => 'password', 'maxLength' => 255, 'omitIfEmpty' => true, 'helperText' => 'Stored encrypted and never shown again. Leave empty to keep the saved one. Gmail and Google Workspace: an app password.', 'showWhen' => ['field' => 'send_via', 'equals' => 'own']],
            ],
        ];
    }

    private static function upsert(string $slug, string $name, array $schema): void
    {
        if (! Schema::hasTable('form_schemas')) {
            return;
        }

        $existing = DB::table('form_schemas')->where('slug', $slug)->first(['uid', 'created_at']);
        DB::table('form_schemas')->updateOrInsert(['slug' => $slug], [
            ...Author::system(),
            'uid' => $existing->uid ?? Uid::make(),
            'name' => $name,
            'description' => "Notifications module form ({$slug}); notifications:seed rebuilds it",
            'schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => 'active',
            'created_at' => $existing->created_at ?? now(),
            'updated_at' => now(),
        ]);
    }
}
