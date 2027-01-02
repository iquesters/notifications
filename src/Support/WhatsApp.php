<?php

namespace Iquesters\Notifications\Support;

use Illuminate\Support\Facades\Http;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Models\NotificationLog;

/**
 * WhatsApp, the second channel (Channels\WhatsAppChannel): one platform number (Meta Cloud API) and ONE approved
 * Utility template for every message, so a super-admin sets it up once. Each organisation
 * chooses on its Notifications page which messages go by WhatsApp too (OrganisationChannels;
 * all off until an admin turns them on, some marked Recommended); email goes as before. Free
 * for organisations for now; each message is counted so it can be charged later.
 *
 * The template, made once in Meta's WhatsApp Manager (category Utility, its name in the
 * setting whatsapp_template), has four values:
 *
 *     Hi {{1}}, you have an update on your event registration from {{2}}.
 *
 *     {{3}}
 *
 *     Your registration details are on this page: {{4}}
 *
 *     You get this service message because you registered through *the app's name*.
 *
 * {{1}} the person's name, {{2}} the organisation (or the type's "from", e.g. with the event's
 * name too), {{3}} the type's WhatsApp text (one line), {{4}} its link. A module gives a type its text and link when it registers it:
 *
 *     'whatsapp' => ['text' => 'You\'re registered for {{event}} ({{date}}).', 'link' => '{{event_url}}', 'recommended' => true],
 *
 * ("recommended": shown as Recommended on the organisations' page.) Every message is logged (channel whatsapp) with its organisation, so they can be counted per
 * organisation (sentCount(), e.g. to charge for them later).
 */
class WhatsApp
{
    /**
     * The template's text, as it is to be made in Meta's WhatsApp Manager, with the app's name (config app.name) for {{app}}.
     * Meta took it as Utility because it says what it is about; it refuses one with few words for its values, or that ends with one.
     */
    public const TEMPLATE_BODY = "Hi {{1}}, you have an update on your event registration from {{2}}.\n\n{{3}}\n\nYour registration details are on this page: {{4}}\n\nYou get this service message because you registered through *{{app}}*.";

    /** Set up: switched on, with the number's id, the access token and the template's name. */
    public static function ready(): bool
    {
        $conf = ConfProvider::from(Module::NOTIFICATIONS);

        return (bool) $conf->whatsapp_enabled
            && trim((string) $conf->whatsapp_phone_number_id) !== ''
            && trim((string) $conf->whatsapp_access_token) !== ''
            && trim((string) $conf->whatsapp_template) !== '';
    }

    /**
     * A number as WhatsApp takes it: digits with the country code (with iquesters/user-management,
     * a number typed without its code gets the app's default one). Empty when it isn't a number.
     */
    public static function number(?string $phone): string
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return '';
        }
        $service = 'Iquesters\UserManagement\Services\PhoneNumberService';
        if (class_exists($service)) {
            try {
                $phone = (string) app($service)->normalize($phone);
            } catch (\Throwable) {
                // As typed.
            }
        }
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : '';
    }

    /**
     * The template's four values for one message: name, who it is from, text, link. Never empty
     * (WhatsApp refuses an empty value) and on one line (it refuses new lines and tabs).
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    public static function parameters(string $type, array $values, ?string $name = null): array
    {
        $definition = app(NotificationTypes::class)->get($type)['short'] ?? [];
        // __ goes from the wording only: a value can be a link with it.
        $text = self::line(Renderer::text(str_replace('__', '', (string) ($definition['text'] ?? '')), $values));
        $link = self::line(Renderer::text((string) ($definition['link'] ?? ''), $values));

        return [
            self::line((string) ($values['name'] ?? $name ?? '')) ?: 'there',
            self::line(Renderer::text((string) ($definition['from'] ?? '{{organisation}}'), $values)) ?: (string) config('app.name'),
            mb_substr($text, 0, 900),
            $link !== '' ? $link : PublicSite::url(),
        ];
    }

    /** The message as people read it: the template with its four values (parameters()). */
    public static function filled(array $parameters): string
    {
        return strtr(self::TEMPLATE_BODY, array_combine(['{{1}}', '{{2}}', '{{3}}', '{{4}}'], $parameters) + ['{{app}}' => (string) config('app.name')]);
    }

    /**
     * Send one logged message (from SendNotification) and mark it sent; the log keeps the text
     * sent as its subject.
     *
     * @throws \RuntimeException when WhatsApp refuses it (SendNotification tries again)
     */
    public static function deliver(NotificationLog $log, array $values): void
    {
        $conf = ConfProvider::from(Module::NOTIFICATIONS);
        $parameters = self::parameters($log->type, $values, $log->recipient_name);
        $endpoint = sprintf('https://graph.facebook.com/%s/%s/messages', trim((string) $conf->whatsapp_graph_version) ?: 'v23.0', trim((string) $conf->whatsapp_phone_number_id));

        $response = Http::withToken(trim((string) $conf->whatsapp_access_token))
            ->acceptJson()->asJson()->timeout(20)
            ->post($endpoint, [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $log->recipient,
                'type' => 'template',
                'template' => [
                    'name' => trim((string) $conf->whatsapp_template),
                    'language' => ['code' => trim((string) $conf->whatsapp_language) ?: 'en'],
                    'components' => [[
                        'type' => 'body',
                        'parameters' => array_map(fn (string $text) => ['type' => 'text', 'text' => $text], $parameters),
                    ]],
                ],
            ]);
        if ($response->failed()) {
            throw new \RuntimeException('WhatsApp did not take it: '.mb_substr((string) ($response->json('error.message') ?? $response->body()), 0, 300));
        }

        $log->update(['status' => NotificationLog::STATUS_SENT, 'subject' => mb_substr($parameters[2], 0, 255), 'sent_at' => now(), 'error' => null]);
    }

    /** WhatsApp messages sent for an organisation (null: the app's own) in a period, e.g. to charge for them. Messages older than message_keep_days are deleted, so count before then. */
    public static function sentCount(?int $organisationId, \DateTimeInterface $from, \DateTimeInterface $to): int
    {
        return NotificationLog::query()
            ->where('channel', 'whatsapp')->where('status', NotificationLog::STATUS_SENT)
            ->when($organisationId, fn ($q) => $q->where('organisation_id', $organisationId), fn ($q) => $q->whereNull('organisation_id'))
            ->whereBetween('sent_at', [$from, $to])
            ->count();
    }

    /** One line, without **bold** marks; a [label](link) as "label: link". */
    private static function line(string $text): string
    {
        $text = preg_replace('/\[([^\]]+)\]\(([^)\s]+)\)/', '$1: $2', $text) ?? $text;
        $text = str_replace('**', '', $text);

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
