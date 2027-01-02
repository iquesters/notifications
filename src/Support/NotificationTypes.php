<?php

namespace Iquesters\Notifications\Support;

use InvalidArgumentException;
use Iquesters\Foundation\Support\Messages;

/**
 * The messages the installed modules can send, each declared by its module
 * (in its service provider, only when this module is installed):
 *
 *     app(NotificationTypes::class)->register('payment.rejected', [
 *         'label' => 'Payment rejected',
 *         'description' => 'The payer can send the details again.',
 *         'module' => 'payment',
 *         'variables' => ['name' => 'Payer name', 'reason' => 'Why it was rejected'],
 *         'sample' => ['name' => 'Rahul Sen', 'reason' => 'Not in the bank statement yet'],
 *         'defaults' => ['email' => ['subject' => '…', 'body' => '…']],
 *         // Optional: may also go by WhatsApp (one line and a link; see Support\WhatsApp).
 *         'whatsapp' => ['text' => 'Payment for {{reference}} not accepted: {{reason}}', 'link' => '{{pay_url}}'],
 *     ]);
 *
 * The defaults become the platform's templates (notifications:seed); an
 * organisation may override them.
 *
 * Messages declared with foundation's Support\Messages are here too, in the same form: those are
 * sent by themselves when their hook fires (HookMessages).
 */
class NotificationTypes
{
    /** Those with a wording of their own ("defaults"); the others use the one line ("short"). */
    public const CHANNELS = ['email'];

    /** @var array<string, array> */
    private array $types = [];

    public function register(string $key, array $definition): void
    {
        if (! preg_match('/^[a-z][a-z0-9_-]*(\.[a-z0-9_-]+)+$/', $key)) {
            throw new InvalidArgumentException("Notification type \"{$key}\" must look like \"payment.rejected\".");
        }

        $this->types[$key] = self::normalised($key, $definition);
    }

    /** A message declared with foundation's Support\Messages, in the form used here. */
    private static function fromMessage(array $message): array
    {
        return self::normalised($message['key'], $message + ['defaults' => array_filter(['email' => $message['email']])]);
    }

    private static function normalised(string $key, array $definition): array
    {
        return [
            'key' => $key,
            'label' => (string) ($definition['label'] ?? $key),
            'description' => (string) ($definition['description'] ?? ''),
            'module' => (string) ($definition['module'] ?? strtok($key, '.')),
            'variables' => (array) ($definition['variables'] ?? []),
            'sample' => (array) ($definition['sample'] ?? []),
            'defaults' => array_intersect_key((array) ($definition['defaults'] ?? []), array_flip(self::CHANNELS)),
            // Can't be switched off (e.g. a sign-in code: nobody could sign in without it).
            'required' => (bool) ($definition['required'] ?? false),
            // The app's own message, not an organisation's (e.g. a sign-in code): only the
            // platform's wording (super-admins), never an organisation's copy.
            'platform' => (bool) ($definition['platform'] ?? false),
            // Values never kept in the log (e.g. the code itself); shown there as ••••.
            'secret' => array_values((array) ($definition['secret'] ?? [])),
            // Its one line and link ({{name}} placeholders) for WhatsApp and every other channel without
            // a wording of its own. Without a text it goes by email only. "from": who WhatsApp says it is
            // from, instead of only the organisation.
            'short' => array_intersect_key((array) ($definition['short'] ?? $definition['whatsapp'] ?? []), array_flip(['text', 'link', 'from'])),
            // The channels marked Recommended on the organisations' page.
            'recommended' => array_values((array) ($definition['recommended'] ?? (($definition['whatsapp']['recommended'] ?? false) ? ['whatsapp'] : []))),
            // The channels it goes by until an organisation changes them.
            'default' => array_values((array) ($definition['default'] ?? ['email'])),
            // To hundreds of people: only through a queue (SendingRules::waitsForQueue()).
            'everyone' => (bool) ($definition['everyone'] ?? false),
        ];
    }

    public function has(string $key): bool
    {
        return isset($this->types[$key]) || Messages::get($key) !== null;
    }

    /** @return array<string, array> by key, in the order their modules declared them (e.g. a booking's steps) */
    public function declared(): array
    {
        return array_replace($this->types, array_map(self::fromMessage(...), Messages::all()));
    }

    public function get(string $key): ?array
    {
        return ($message = Messages::get($key)) ? self::fromMessage($message) : $this->types[$key] ?? null;
    }

    /** @return array<string, array> by key, sorted by module then label */
    public function all(): array
    {
        $types = $this->declared();
        uasort($types, fn ($a, $b) => [$a['module'], $a['label']] <=> [$b['module'], $b['label']]);

        return $types;
    }
}
